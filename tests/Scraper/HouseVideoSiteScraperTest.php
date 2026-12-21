<?php

namespace RichmondSunlight\VideoProcessor\Tests\Scraper;

use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Analysis\Metadata\MetadataIndexer;
use RichmondSunlight\VideoProcessor\Fetcher\CommitteeDirectory;
use RichmondSunlight\VideoProcessor\Scraper\House\HouseVideoSiteScraper;
use RichmondSunlight\VideoProcessor\Scraper\Http\HttpClientInterface;
use RichmondSunlight\VideoProcessor\Sync\VideoFilter;
use RichmondSunlight\VideoProcessor\Sync\VideoImporter;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;
use RichmondSunlight\VideoProcessor\Sync\VideoRecordNormalizer;
use RichmondSunlight\VideoProcessor\Sync\VideoSourceRegistry;

/**
 * The House's video site, video.house.virginia.gov, from December 2026. The
 * fixtures are its pages as saved that month.
 */
class HouseVideoSiteScraperTest extends TestCase
{
    private const BASE = 'https://video.house.virginia.gov';

    /**
     * @param array<string,string> $pages fixture file by URL path and query
     * @return array{0: HttpClientInterface, 1: \ArrayObject<int,string>}
     */
    private function site(array $pages): array
    {
        $requested = new \ArrayObject();
        $client = new class ($pages, $requested) implements HttpClientInterface {
            public function __construct(private array $pages, private \ArrayObject $requested)
            {
            }

            public function get(string $url): string
            {
                $this->requested->append($url);
                $path = substr($url, strlen('https://video.house.virginia.gov'));
                // '/videos/*' stands for every meeting's page.
                if (!isset($this->pages[$path]) && str_starts_with($path, '/videos/') && isset($this->pages['/videos/*'])) {
                    $path = '/videos/*';
                }
                if (!isset($this->pages[$path])) {
                    throw new \RuntimeException('404 Not Found: ' . $url);
                }
                return file_get_contents(__DIR__ . '/../fixtures/' . $this->pages[$path]);
            }
        };

        return [$client, $requested];
    }

    /** @return array<string,mixed> */
    private function onlyRecord(string $detailFixture): array
    {
        [$client] = $this->site([
            '/videos?page=1' => 'house-site-listing.html',
            '/videos/0KsY-WYnDtk' => $detailFixture,
        ]);
        $records = (new HouseVideoSiteScraper($client, maxRecords: 1))->scrape();
        $this->assertCount(1, $records);

        return $records[0];
    }

    public function testListingCardsGiveTheMeeting(): void
    {
        $record = $this->onlyRecord('house-site-committee-tags.html');

        $this->assertSame('house-youtube', $record['source']);
        $this->assertSame('house', $record['chamber']);
        $this->assertSame('0KsY-WYnDtk', $record['youtube_id']);
        $this->assertSame('https://www.youtube.com/watch?v=0KsY-WYnDtk', $record['video_url']);
        $this->assertSame('https://www.youtube.com/watch?v=0KsY-WYnDtk', $record['youtube_url']);
        $this->assertSame('https://www.youtube.com/embed/0KsY-WYnDtk', $record['embed_url']);
        $this->assertSame(self::BASE . '/videos/0KsY-WYnDtk', $record['detail_url']);
        $this->assertSame('Appropriations', $record['title']);
        $this->assertSame('Appropriations', $record['committee_name']);
        $this->assertSame('committee', $record['event_type']);
        $this->assertSame('Committees', $record['category']);
        $this->assertSame('House Committee Room A - 008', $record['location']);
        $this->assertSame('2026-12-17', $record['meeting_date']);
        // The listing gives whole minutes.
        $this->assertSame(105 * 60, $record['duration_seconds']);
    }

    public function testTheRecordIsKnownByItsYouTubeId(): void
    {
        $record = $this->onlyRecord('house-site-committee-tags.html');

        $this->assertSame(
            ['source' => 'house-youtube', 'source_id' => '0KsY-WYnDtk'],
            VideoSourceRegistry::identityOf($record)
        );
        $this->assertSame('2026-12-17', VideoRecordNormalizer::deriveMeetingDate($record));
    }

    /**
     * rs-machine and bin/pipeline.php tell records already seen by content_id,
     * clip_id or video_id. Without one, every House video would look new on
     * every check, and rs-machine would start a processor each time.
     */
    public function testTheRecordHasAKeyThatSaysItHasBeenSeen(): void
    {
        $record = $this->onlyRecord('house-site-committee-tags.html');

        $this->assertSame('0KsY-WYnDtk', $record['video_id']);
    }

    public function testTheDetailPageGivesTheMeetingsTimes(): void
    {
        $record = $this->onlyRecord('house-site-committee-tags.html');

        $this->assertSame('2026-12-17T09:16:00', $record['actual_start']);
        $this->assertSame('2026-12-17T11:01:00', $record['actual_end']);
    }

    /** Pages from about mid-2026 on list tags marked as speakers, with times into the video. */
    public function testSpeakerTagsAreRead(): void
    {
        $record = $this->onlyRecord('house-site-committee-tags.html');

        $this->assertCount(49, $record['speakers']);
        $this->assertSame(
            ['name' => 'The Honorable Abigail D. Spanberger, Governor of Virginia', 'start_time' => '00:15:11'],
            $record['speakers'][0]
        );
        $this->assertSame(['name' => 'Senator Lucas', 'start_time' => '00:49:07'], $record['speakers'][1]);
        $this->assertSame([], $record['agenda']);
    }

    /**
     * Older pages list a "Timeline" of chapters, bills and speakers together,
     * each followed by a second link to the same time. This is one of the
     * meetings whose Sliq copy could not be downloaded.
     */
    public function testTimelineChaptersAreSplitIntoSpeakersAndBills(): void
    {
        $record = $this->onlyRecord('house-site-committee-chapters.html');

        $this->assertSame(['name' => 'Delegate Henson', 'start_time' => '00:13:48'], $record['speakers'][0]);
        $this->assertSame(['name' => 'Delegate Glass', 'start_time' => '00:25:43'], $record['speakers'][1]);
        $this->assertSame(['text' => 'HB 746', 'start_time' => '00:13:54'], $record['agenda'][0]);
        $this->assertSame(['text' => 'HB 622', 'start_time' => '00:25:42'], $record['agenda'][1]);
        foreach (array_merge($record['speakers'], $record['agenda']) as $tag) {
            $this->assertNotSame('', trim($tag['name'] ?? $tag['text']));
        }
    }

    /**
     * A floor session's timeline also names its parts, which are neither people
     * nor bills. They go in the agenda, where they end the bill before them
     * (AgendaExtractor).
     */
    public function testFloorHeadingsAreAgendaNotSpeakers(): void
    {
        $record = $this->onlyRecord('house-site-floor.html');

        $names = array_column($record['speakers'], 'name');
        $this->assertSame('Del. Rae C. Cousins', $names[0]);
        $this->assertContains('Del. Thomas A. (Tom) Garrett, Jr.', $names);
        $this->assertNotContains('Memorial Resolutions', $names);
        $this->assertNotContains('Commending Resolutions', $names);
        $this->assertSame(
            [
                ['text' => 'Memorial Resolutions', 'start_time' => '00:44:16'],
                ['text' => 'Commending Resolutions', 'start_time' => '00:45:03'],
                ['text' => 'HB 30', 'start_time' => '00:46:06'],
            ],
            array_slice($record['agenda'], 0, 3)
        );
    }

    /**
     * video.house.virginia.gov/videos/Uyku41m_Po4: a floor session whose
     * timeline names no one. "Morning Hour" and "POINTS OF PERSONAL PRIVILEGE"
     * were taken for speakers.
     */
    public function testMorningHourAndPersonalPrivilegeAreHeadings(): void
    {
        $record = $this->onlyRecord('house-site-floor-morning-hour.html');

        $this->assertSame([], $record['speakers']);
        $this->assertSame(
            ['Morning Hour', 'POINTS OF PERSONAL PRIVILEGE', 'HB 7001', 'HJ 7001', 'HJ 7002',
                'Memorial Resolutions', 'Commending Resolutions', 'House is in Recess'],
            array_column($record['agenda'], 'text')
        );
    }

    /**
     * Tags read from 91 floor sessions and 108 other meetings of 2025 and 2026
     * (December 2026). A tag with a comma names a person ("HAC Analyst, Andrea
     * Peeks", "Del. Don L. Scott, Jr."), however its title reads; one without
     * lowercase letters is a heading.
     */
    public function testTheKindsOfFloorTag(): void
    {
        $record = $this->onlyRecord('house-site-floor-tag-kinds.html');

        $this->assertSame(
            ['Del. Don L. Scott, Jr.', 'Mr. Speaker', 'HAC Analyst, Andrea Peeks', 'McQuinn',
                'Donna Bonessi, Director of Employment Services & Special Programs'],
            array_column($record['speakers'], 'name')
        );
        $this->assertSame(
            ['HB 3rd Uncontested', 'SB 3rd Uncontested', 'Resolutions Uncontested', 'Uncontested HB Gov Recommendation',
                'Ad Hoc Uncontested', 'Committee Approved Budget Amendments', 'JOINT ASSEMBLY', 'HOUSE OF DELEGATES',
                'HPR25', 'HJR 317'],
            array_column($record['agenda'], 'text')
        );
    }

    public function testFloorSessionsAreFloor(): void
    {
        [$client] = $this->site([
            '/videos?page=1' => 'house-site-floor-listing.html',
            '/videos/dBj1dNIQx2s' => 'house-site-floor.html',
        ]);
        $records = (new HouseVideoSiteScraper($client, maxRecords: 1))->scrape();

        $this->assertSame('June 29, 2026 - Special Session 1', $records[0]['title']);
        $this->assertSame('floor', $records[0]['event_type']);
        $this->assertNull($records[0]['committee_name']);
        $this->assertTrue(VideoFilter::shouldKeep($records[0]));
    }

    public function testSubcommitteesAreSubcommittees(): void
    {
        [$client] = $this->site([
            '/videos?page=1' => 'house-site-listing.html',
            '/videos/0KsY-WYnDtk' => 'house-site-committee-tags.html',
            '/videos/gwVB1g3kKnc' => 'house-site-committee-tags.html',
            '/videos/2Q_yBkiyPlQ' => 'house-site-committee-tags.html',
        ]);
        $records = (new HouseVideoSiteScraper($client, maxRecords: 3))->scrape();

        $this->assertSame('Joint Subcommittee on Tax Policy', $records[2]['title']);
        $this->assertSame('subcommittee', $records[2]['event_type']);
        $this->assertSame('Interim Meetings', $records[2]['category']);
    }

    public function testListingPagesAreReadUntilThereAreEnough(): void
    {
        [$client, $requested] = $this->site([
            '/videos?page=1' => 'house-site-listing.html',
            '/videos?page=2' => 'house-site-listing.html',
            '/videos/*' => 'house-site-committee-tags.html',
        ]);
        $records = (new HouseVideoSiteScraper($client, maxRecords: 25))->scrape();

        $this->assertCount(25, $records);
        $listings = array_values(array_filter((array) $requested, static fn($url) => str_contains($url, '?page=')));
        $this->assertSame([self::BASE . '/videos?page=1', self::BASE . '/videos?page=2'], $listings);
    }

    public function testAMeetingWhosePageFailsIsSkipped(): void
    {
        [$client] = $this->site([
            '/videos?page=1' => 'house-site-listing.html',
            '/videos/0KsY-WYnDtk' => 'house-site-committee-tags.html',
            '/videos/2Q_yBkiyPlQ' => 'house-site-committee-tags.html',
        ]);
        $records = (new HouseVideoSiteScraper($client, maxRecords: 3))->scrape();

        $this->assertSame(['0KsY-WYnDtk', '2Q_yBkiyPlQ'], array_column($records, 'youtube_id'));
    }

    /** If no meeting's page can be read, the site has changed, and that must be reported. */
    public function testEveryMeetingsPageFailingIsAnError(): void
    {
        [$client] = $this->site(['/videos?page=1' => 'house-site-listing.html']);

        $this->expectException(\RuntimeException::class);
        (new HouseVideoSiteScraper($client, maxRecords: 3))->scrape();
    }

    /** A site that no longer looks like this one must fail loudly, not find nothing. */
    public function testAListingWithNoMeetingsIsAnError(): void
    {
        [$client] = $this->site(['/videos?page=1' => 'house-site-floor.html']);

        $this->expectException(\RuntimeException::class);
        (new HouseVideoSiteScraper($client, maxRecords: 5))->scrape();
    }

    /** The times are already into the video, so the indexer takes them as they are. */
    public function testSpeakersAreIndexedAtTheirTimes(): void
    {
        $record = $this->onlyRecord('house-site-committee-tags.html');

        $markers = MetadataIndexer::markers($record);

        $this->assertSame(
            ['raw_text' => 'The Honorable Abigail D. Spanberger, Governor of Virginia', 'time' => '00:15:11', 'screenshot' => '00000912'],
            $markers[0]
        );
        $this->assertCount(49, $markers);
    }

    /**
     * A meeting already imported from Sliq is the same meeting: it must not be
     * imported again, and the YouTube ID is remembered for it.
     */
    public function testAMeetingImportedFromSliqIsNotImportedAgain(): void
    {
        $pdo = TestDatabaseFactory::create();
        $pdo->exec("INSERT INTO committees (id, name, shortname, chamber, parent_id) VALUES (2, 'Appropriations', 'appropriations', 'house', NULL)");
        $importer = new VideoImporter($pdo, new CommitteeDirectory($pdo));
        $sliq = [
            'source' => 'house',
            'chamber' => 'house',
            'content_id' => 21999,
            'title' => 'Appropriations',
            'committee_name' => 'Appropriations',
            'event_type' => 'committee',
            'scheduled_start' => '2026-12-17T09:00:00',
            'duration_seconds' => 6270,
            'video_url' => 'https://sg001-harmony01.sliq.net/00304archives/2026/12/17/Appropriations.mp4',
        ];
        $this->assertSame(1, $importer->import([$sliq]));

        $record = $this->onlyRecord('house-site-committee-tags.html');
        $this->assertSame(0, $importer->import([$record]));
        $this->assertSame(0, $importer->import([$record]));

        $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());
        $this->assertSame(
            [['source' => 'house-youtube', 'source_id' => '0KsY-WYnDtk']],
            $pdo->query("SELECT source, source_id FROM video_sources WHERE source = 'house-youtube'")->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    public function testANewMeetingIsImportedWithItsYouTubeAddress(): void
    {
        $pdo = TestDatabaseFactory::create();
        $pdo->exec("INSERT INTO committees (id, name, shortname, chamber, parent_id) VALUES (2, 'Appropriations', 'appropriations', 'house', NULL)");
        $record = $this->onlyRecord('house-site-committee-tags.html');

        $this->assertSame(1, (new VideoImporter($pdo, new CommitteeDirectory($pdo)))->import([$record]));

        $row = $pdo->query('SELECT title, date, committee_id, path, length FROM files')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('House Appropriations', $row['title']);
        $this->assertSame('2026-12-17', $row['date']);
        $this->assertSame(2, (int) $row['committee_id']);
        $this->assertSame('https://www.youtube.com/watch?v=0KsY-WYnDtk', $row['path']);
        $this->assertSame('01:45:00', $row['length']);
    }
}
