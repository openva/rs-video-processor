<?php

namespace RichmondSunlight\VideoProcessor\Tests\Maintenance;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Maintenance\SliqCopyFinder;
use RichmondSunlight\VideoProcessor\Scraper\House\HouseVideoSiteScraper;
use RichmondSunlight\VideoProcessor\Scraper\Http\HttpClientInterface;
use RichmondSunlight\VideoProcessor\Sync\VideoSourceRegistry;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;

/**
 * House videos that were never downloaded from Sliq, matched to the House's
 * YouTube copies. The listing is the site's list for 2026-02-10, as saved in
 * December 2026.
 */
class SliqCopyFinderTest extends TestCase
{
    private PDO $pdo;
    private SliqCopyFinder $finder;

    protected function setUp(): void
    {
        $this->pdo = TestDatabaseFactory::create();
        TestDatabaseFactory::addPipelineTables($this->pdo);
        $site = new class implements HttpClientInterface {
            public function get(string $url): string
            {
                if (str_ends_with($url, '/videos/search_tags?date=2026-02-10')) {
                    return file_get_contents(__DIR__ . '/../fixtures/house-site-day.html');
                }
                throw new \RuntimeException('404 Not Found: ' . $url);
            }
        };
        $this->finder = new SliqCopyFinder($this->pdo, new HouseVideoSiteScraper($site));
    }

    /**
     * A House video as imported from Sliq. Its file name ends with its length in
     * seconds, the meeting's content ID and a room number.
     */
    private function sliqVideo(string $title, int $seconds, array $extra = [], array $cacheExtra = []): int
    {
        $url = 'https://sg001-harmony01.sliq.net/00304archives/2026/02/10/'
            . rawurlencode($title) . '_2026-02-10-07.17.58_' . $seconds . '_21360_12.mp4';
        $cache = $cacheExtra + ['source' => 'house', 'chamber' => 'house', 'content_id' => 21360, 'title' => $title, 'video_url' => $url];
        $row = $extra + [
            'chamber' => 'house',
            'date' => '2026-02-10',
            'title' => 'House ' . $title,
            'path' => $url,
            'html' => null,
            'length' => gmdate('H:i:s', $seconds),
            'video_index_cache' => json_encode($cache, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        ];
        $stmt = $this->pdo->prepare('INSERT INTO files (chamber, date, title, path, html, length, video_index_cache)
            VALUES (:chamber, :date, :title, :path, :html, :length, :video_index_cache)');
        $stmt->execute(array_combine(array_map(static fn($k) => ':' . $k, array_keys($row)), array_values($row)));

        return (int) $this->pdo->lastInsertId();
    }

    /** @return array<int,array<string,mixed>> each video's finding, by file ID */
    private function findings(): array
    {
        $byId = [];
        foreach ($this->finder->find() as $finding) {
            $byId[$finding['file_id']] = $finding;
        }
        return $byId;
    }

    public function testTheMeetingOfTheSameLengthIsItsCopy(): void
    {
        $id = $this->sliqVideo('Health Professions Subcommittee', 4165);

        $finding = $this->findings()[$id];

        $this->assertSame('matched', $finding['status']);
        $this->assertSame('6-GbVdk1rZY', $finding['youtube_id']);
        $this->assertSame('Health Professions Subcommittee', $finding['youtube_title']);
    }

    /** The site lists whole minutes: 8,511 seconds is 141.85 minutes, listed as 142. */
    public function testLengthsAreComparedToTheMinute(): void
    {
        $id = $this->sliqVideo('Finance Subcommittee #2', 8511);

        $this->assertSame('atqQdoPJGxA', $this->findings()[$id]['youtube_id']);
    }

    /**
     * Titles differ between the sites (the new one lists "CCT Subcommittee #1"),
     * so a meeting alone at its length that day is matched whatever its title.
     */
    public function testATitleThatDiffersDoesNotPreventAMatch(): void
    {
        $id = $this->sliqVideo('Transportation Subcommittee on DMV', 63 * 60);

        $finding = $this->findings()[$id];
        $this->assertSame('matched', $finding['status']);
        $this->assertSame('aWx5En5gABk', $finding['youtube_id']);
    }

    /** Two meetings of about the same length that day: the title has to settle it. */
    public function testTheTitleSettlesMeetingsOfTheSameLength(): void
    {
        // Labor and Commerce (59 min) and Health and Human Services (67 min) are
        // both within two minutes of nothing else; K-12 (156) and Innovations (117)
        // are not near each other either. These two are 115 and 117 minutes.
        $innovations = $this->sliqVideo('Innovations Subcommittee', 116 * 60);
        $labor = $this->sliqVideo('Labor and Commerce Subcommittee #1', 116 * 60);

        $findings = $this->findings();
        $this->assertSame('9MgpKkPCuS0', $findings[$innovations]['youtube_id']);
        $this->assertSame('KdNzG0a6aGI', $findings[$labor]['youtube_id']);
    }

    public function testMeetingsOfTheSameLengthAndUnlikeTitlesAreLeftForAPerson(): void
    {
        $id = $this->sliqVideo('Some Other Meeting', 116 * 60);

        $finding = $this->findings()[$id];
        $this->assertSame('ambiguous', $finding['status']);
        $this->assertNull($finding['youtube_id']);
        $this->assertStringContainsString('9MgpKkPCuS0', $finding['reason']);
        $this->assertStringContainsString('KdNzG0a6aGI', $finding['reason']);
    }

    public function testAMeetingWithNoCopyOfItsLengthIsUnmatched(): void
    {
        $id = $this->sliqVideo('Health Professions Subcommittee', 4165 + 600);

        $this->assertSame('none', $this->findings()[$id]['status']);
    }

    public function testADayTheSiteCannotListIsUnmatched(): void
    {
        $id = $this->sliqVideo('Appropriations', 3600, ['date' => '2026-03-10']);

        $finding = $this->findings()[$id];
        $this->assertSame('none', $finding['status']);
        $this->assertStringContainsString('404', $finding['reason']);
    }

    /** Videos already copied, or not from Sliq, are not looked at. */
    public function testOnlyUndownloadedSliqVideosAreLookedAt(): void
    {
        $this->sliqVideo('Health Professions Subcommittee', 4165, ['path' => 'https://video.richmondsunlight.com/house/committee/x/20260210-1.mp4']);
        $this->sliqVideo('Health Professions Subcommittee', 4165, ['chamber' => 'senate']);
        $this->sliqVideo('Health Professions Subcommittee', 4165, ['html' => '<iframe></iframe>']);

        $this->assertSame([], $this->finder->find());
    }

    /** One copy can't be two meetings: both are left for a person. */
    public function testTwoVideosClaimingOneCopyAreBothAmbiguous(): void
    {
        $first = $this->sliqVideo('Health Professions Subcommittee', 4165);
        $second = $this->sliqVideo('Health Professions Subcommittee', 4170);

        $findings = $this->findings();
        $this->assertSame('ambiguous', $findings[$first]['status']);
        $this->assertSame('ambiguous', $findings[$second]['status']);
    }

    /**
     * Applying a match points the video at its YouTube copy, so that the upload
     * manifest lists it and the download stage leaves it alone, and remembers
     * the YouTube ID, so that the House scraper doesn't import it again.
     */
    public function testApplyingAMatchPointsTheVideoAtItsCopy(): void
    {
        $id = $this->sliqVideo('Health Professions Subcommittee', 4165);
        $finding = $this->findings()[$id];

        $this->finder->apply($finding);

        $row = $this->pdo->query("SELECT path, video_index_cache FROM files WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('https://www.youtube.com/watch?v=6-GbVdk1rZY', $row['path']);
        $cache = json_decode($row['video_index_cache'], true);
        $this->assertSame('6-GbVdk1rZY', $cache['youtube_id']);
        $this->assertSame('https://www.youtube.com/watch?v=6-GbVdk1rZY', $cache['video_url']);
        $this->assertSame('https://www.youtube.com/watch?v=6-GbVdk1rZY', $cache['youtube_url']);
        $this->assertSame('https://video.house.virginia.gov/videos/6-GbVdk1rZY', $cache['detail_url']);
        $this->assertStringContainsString('sliq.net', $cache['sliq_video_url']);
        // Everything else is kept: the Sliq speakers and their times, for one.
        $this->assertSame(21360, $cache['content_id']);
        // Stored as VideoImporter stores it, so LIKE patterns match.
        $this->assertStringContainsString('"youtube_id": "6-GbVdk1rZY"', $row['video_index_cache']);
        $this->assertSame($id, (new VideoSourceRegistry($this->pdo))->findFileId('house-youtube', '6-GbVdk1rZY'));
        $this->assertSame([], $this->finder->find(), 'a matched video is no longer looked at');
    }

    public function testOnlyAMatchCanBeApplied(): void
    {
        $id = $this->sliqVideo('Some Other Meeting', 116 * 60);

        $this->expectException(\InvalidArgumentException::class);
        $this->finder->apply($this->findings()[$id]);
    }

    // --- videos whose copy is another meeting's (find_mismatched_copies.php) ---

    /**
     * A video downloaded from Sliq before October 2026 whose archived copy is another
     * meeting's. files.length is the wrong copy's; the Sliq listing's length is the meeting's.
     */
    private function wrongCopy(string $title, int $seconds, int $copySeconds): int
    {
        return $this->sliqVideo(
            $title,
            $seconds,
            [
                'path' => 'https://archive.org/download/rs-house-20260210-house-session/ia_video_x.mp4',
                'length' => gmdate('H:i:s', $copySeconds),
            ],
            ['duration_seconds' => $seconds]
        );
    }

    /** @return array<int,array<string,mixed>> */
    private function findingsWith(array $wrongCopies): array
    {
        $byId = [];
        foreach ($this->finder->find($wrongCopies) as $finding) {
            $byId[$finding['file_id']] = $finding;
        }
        return $byId;
    }

    public function testAWrongCopyIsMatchedByTheSourcesLength(): void
    {
        $id = $this->wrongCopy('Health Professions Subcommittee', 4165, 8511);

        $finding = $this->findingsWith([$id])[$id];

        $this->assertSame('matched', $finding['status']);
        $this->assertSame('6-GbVdk1rZY', $finding['youtube_id']);
        $this->assertTrue($finding['wrong_copy']);
    }

    public function testAWrongCopyIsLookedAtOnlyWhenNamed(): void
    {
        $this->wrongCopy('Health Professions Subcommittee', 4165, 8511);

        $this->assertSame([], $this->finder->find());
    }

    /** Without the listing's length there is only the wrong copy's, which would find the wrong meeting. */
    public function testAWrongCopyWithoutTheSourcesLengthIsUnmatched(): void
    {
        $id = $this->sliqVideo('Health Professions Subcommittee', 4165, [
            'path' => 'https://archive.org/download/rs-house-20260210-house-session/ia_video_x.mp4',
            'length' => gmdate('H:i:s', 8511),
        ], ['video_url' => 'https://sg001-harmony01.sliq.net/00304archives/2026/02/10/Health.mp4']);

        $finding = $this->findingsWith([$id])[$id];

        $this->assertSame('none', $finding['status']);
        $this->assertStringContainsString('length is unknown', $finding['reason']);
    }

    /** Named videos with another source can be requeued instead (find_mismatched_copies.php). */
    public function testANamedVideoNotFromSliqIsNotLookedAt(): void
    {
        $id = $this->wrongCopy('Health Professions Subcommittee', 4165, 8511);
        $this->pdo->exec("UPDATE files SET video_index_cache = REPLACE(video_index_cache, 'sg001-harmony01.sliq.net', 'example.com') WHERE id = $id");

        $this->assertSame([], $this->finder->find([$id]));
    }

    /**
     * Its screenshots, bills, speakers and transcript came from the other meeting's
     * recording: they are discarded, so that it goes through the pipeline again once
     * fetch_youtube_uploads.sh has copied the right one.
     */
    public function testApplyingAWrongCopyMatchDiscardsWhatWasReadFromIt(): void
    {
        $id = $this->wrongCopy('Health Professions Subcommittee', 4165, 8511);
        $this->pdo->exec("UPDATE files SET capture_directory = '/house/floor/20260210/', capture_rate = 30, webvtt = 'WEBVTT', transcript = 'x' WHERE id = $id");
        $this->pdo->exec("INSERT INTO video_index (file_id, time, raw_text, type, ignored) VALUES ($id, '00:01:00', 'HB 1', 'bill', 'n')");
        $this->pdo->exec("INSERT INTO video_transcript (file_id, text, time_start, time_end, new_speaker, date_created) VALUES ($id, 'x', '00:00:01', '00:00:02', 'n', '2026-02-10')");

        $this->finder->apply($this->findingsWith([$id])[$id]);

        $row = $this->pdo->query("SELECT path, capture_directory, capture_rate, webvtt, transcript FROM files WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(
            ['path' => 'https://www.youtube.com/watch?v=6-GbVdk1rZY', 'capture_directory' => null, 'capture_rate' => null, 'webvtt' => null, 'transcript' => null],
            $row
        );
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM video_index WHERE file_id = $id")->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM video_transcript WHERE file_id = $id")->fetchColumn());
        $cache = json_decode((string) $this->pdo->query("SELECT video_index_cache FROM files WHERE id = $id")->fetchColumn(), true);
        $this->assertStringContainsString('sliq.net', $cache['sliq_video_url']);
    }

    /** A video never downloaded has nothing to discard, and keeps what it has. */
    public function testApplyingAnUndownloadedMatchKeepsItsIndex(): void
    {
        $id = $this->sliqVideo('Health Professions Subcommittee', 4165);
        $this->pdo->exec("INSERT INTO video_index (file_id, time, raw_text, type, ignored) VALUES ($id, '00:01:00', 'Delegate Cole', 'legislator', 'n')");

        $this->finder->apply($this->findings()[$id]);

        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM video_index WHERE file_id = $id")->fetchColumn());
    }
}
