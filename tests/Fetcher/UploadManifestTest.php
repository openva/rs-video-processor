<?php

namespace RichmondSunlight\VideoProcessor\Tests\Fetcher;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Fetcher\UploadManifest;

/**
 * The Senate's YouTube videos the server could not download, for
 * scripts/fetch_youtube_uploads.sh to download and stage by hand.
 */
class UploadManifestTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->exec('CREATE TABLE files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            chamber TEXT,
            title TEXT,
            date TEXT,
            path TEXT,
            html TEXT,
            video_index_cache TEXT
        )');
    }

    private function add(string $date, string $eventType, array $extra = []): int
    {
        $youtubeId = 'yt' . substr(md5($date . $eventType . json_encode($extra)), 0, 9);
        $row = $extra + [
            'chamber' => 'senate',
            'title' => 'Senate ' . $eventType,
            'date' => $date,
            'path' => 'https://www.youtube.com/watch?v=' . $youtubeId,
            'html' => null,
            // Stored with JSON_PRETTY_PRINT, as VideoImporter does.
            'video_index_cache' => json_encode([
                'source' => 'senate-youtube',
                'event_type' => $eventType,
                'youtube_id' => $youtubeId,
                'video_url' => 'https://www.youtube.com/watch?v=' . $youtubeId,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        ];
        $stmt = $this->pdo->prepare('INSERT INTO files (chamber, title, date, path, html, video_index_cache)
            VALUES (:chamber, :title, :date, :path, :html, :video_index_cache)');
        $stmt->execute(array_combine(array_map(static fn($k) => ':' . $k, array_keys($row)), array_values($row)));

        return (int) $this->pdo->lastInsertId();
    }

    /** @return int[] */
    private function listed(): array
    {
        return array_map(static fn(array $video) => $video['file_id'], (new UploadManifest($this->pdo))->videos());
    }

    public function testListsVideosWithoutACopy(): void
    {
        $waiting = $this->add('2026-02-10', 'committee');
        $this->add('2026-02-11', 'committee', ['path' => 'https://video.richmondsunlight.com/senate/committee/5/20260211-2.mp4']);
        $this->add('2026-02-12', 'committee', ['path' => 'https://archive.org/download/va-senate-20260212-3/va-senate-20260212-3.mp4']);

        $this->assertSame([$waiting], $this->listed());
    }

    /**
     * When yt-dlp fails, the download stage stores a YouTube player in
     * files.html, so the site has something to play. That is not a copy: until
     * 2026-12 the manifest left those videos out, and 39 Senate videos, most
     * of them refused by YouTube's bot detection in February and March 2026,
     * were never downloaded, screenshotted or read for bills and speakers.
     */
    public function testListsVideosGivenOnlyAYouTubePlayer(): void
    {
        $fallback = $this->add('2026-02-10', 'committee', [
            'html' => "\n    <iframe\n        src=\"https://www.youtube-nocookie.com/embed/GNkeAm9KaOk\"\n"
                . "        frameborder=\"0\"\n        data-fallback-reason=\"Bot detection\"></iframe>",
        ]);

        $this->assertSame([$fallback], $this->listed());
    }

    /** The same years as VideoDownloadQueue: floor sessions from 2020, committees from 2024. */
    public function testListsOnlyTheYearsThatAreDownloaded(): void
    {
        $floor2020 = $this->add('2020-01-29', 'floor');
        $this->add('2019-12-31', 'floor');
        $committee2024 = $this->add('2024-01-10', 'committee');
        $subcommittee2026 = $this->add('2026-03-03', 'subcommittee');
        $this->add('2022-03-10', 'committee');
        $this->add('2023-12-31', 'subcommittee');

        $this->assertEqualsCanonicalizing([$floor2020, $committee2024, $subcommittee2026], $this->listed());
    }

    public function testFloorSessionsComeFirstThenNewestFirst(): void
    {
        $committeeOld = $this->add('2026-01-20', 'committee');
        $subcommittee = $this->add('2026-03-01', 'subcommittee');
        $floor = $this->add('2026-01-14', 'floor');
        $committeeNew = $this->add('2026-02-20', 'committee');

        $this->assertSame([$floor, $committeeNew, $committeeOld, $subcommittee], $this->listed());
    }

    /**
     * The House's videos have been on YouTube since it left Sliq in December
     * 2026: those scraped from its new site, and Sliq videos matched to their
     * YouTube copies (SliqCopyFinder), which keep their Sliq source.
     */
    public function testListsTheHousesYouTubeVideos(): void
    {
        $scraped = $this->add('2026-12-17', 'committee', [
            'chamber' => 'house',
            'video_index_cache' => json_encode([
                'source' => 'house-youtube',
                'event_type' => 'committee',
                'youtube_id' => '0KsY-WYnDtk',
                'video_url' => 'https://www.youtube.com/watch?v=0KsY-WYnDtk',
                'youtube_url' => 'https://www.youtube.com/watch?v=0KsY-WYnDtk',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        ]);
        $matched = $this->add('2026-02-10', 'subcommittee', [
            'chamber' => 'house',
            'video_index_cache' => json_encode([
                'source' => 'house',
                'content_id' => 21360,
                'event_type' => 'subcommittee',
                'youtube_id' => '6-GbVdk1rZY',
                'video_url' => 'https://www.youtube.com/watch?v=6-GbVdk1rZY',
                'youtube_url' => 'https://www.youtube.com/watch?v=6-GbVdk1rZY',
                'sliq_video_url' => 'https://sg001-harmony01.sliq.net/00304archives/2026/02/10/x.mp4',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        ]);

        $this->assertEqualsCanonicalizing([$scraped, $matched], $this->listed());
    }

    public function testLeavesOutVideosNotOnYouTube(): void
    {
        $this->add('2026-02-10', 'committee', [
            'chamber' => 'house',
            'path' => 'https://sg001-harmony01.sliq.net/00304archives/2026/02/10/x.mp4',
            'video_index_cache' => json_encode([
                'source' => 'house',
                'event_type' => 'committee',
                'video_url' => 'https://sg001-harmony01.sliq.net/00304archives/2026/02/10/x.mp4',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        ]);
        $this->add('2026-02-10', 'committee', [
            'video_index_cache' => json_encode(['source' => 'senate', 'event_type' => 'committee'], JSON_PRETTY_PRINT),
        ]);

        $this->assertSame([], $this->listed());
    }

    public function testRecordsWhatTheScriptNeeds(): void
    {
        $id = $this->add('2026-02-10', 'committee', ['title' => 'Senate Agriculture']);
        $video = (new UploadManifest($this->pdo))->videos()[0];

        $this->assertSame($id, $video['file_id']);
        $this->assertSame('senate', $video['chamber']);
        $this->assertSame('Senate Agriculture', $video['title']);
        $this->assertSame('2026-02-10', $video['date']);
        $this->assertSame('committee', $video['event_type']);
        $this->assertMatchesRegularExpression('/^yt[0-9a-f]{9}$/', $video['youtube_id']);
        $this->assertSame('https://www.youtube.com/watch?v=' . $video['youtube_id'], $video['youtube_url']);
    }
}
