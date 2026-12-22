<?php

namespace RichmondSunlight\VideoProcessor\Tests\Archive;

use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;
use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Archive\ArchiveJobQueue;

class ArchiveJobQueueTest extends TestCase
{
    public function testSelectsEligibleRows(): void
    {
        $pdo = $this->createTestDatabase();

        // Eligible: has captions, capture_directory, and transcript
        $pdo->exec('INSERT INTO files (chamber,title,date,path,webvtt,capture_directory,transcript,date_created) VALUES ("house","Floor","2025-01-01","https://video.richmondsunlight.com/house/floor/20250101.mp4","WEBVTT","/screenshots/1","Some transcript","2025-01-01")');
        // Ineligible: already on archive.org
        $pdo->exec('INSERT INTO files (chamber,title,date,path,webvtt,capture_directory,transcript,date_created) VALUES ("senate","Floor","2025-01-02","https://archive.org/details/test","WEBVTT","/screenshots/2","Some transcript","2025-01-02")');

        $queue = new ArchiveJobQueue($pdo);
        $jobs = $queue->fetch();
        $this->assertCount(1, $jobs);
        $this->assertSame('house', strtolower($jobs[0]->chamber));
    }

    public function testExcludesRowsWithoutScreenshots(): void
    {
        $pdo = $this->createTestDatabase();

        // Has captions and transcript but no capture_directory
        $pdo->exec('INSERT INTO files (chamber,title,date,path,webvtt,capture_directory,transcript,date_created) VALUES ("house","Floor","2025-01-01","https://video.richmondsunlight.com/house/floor/20250101.mp4","WEBVTT",NULL,"Some transcript","2025-01-01")');

        $queue = new ArchiveJobQueue($pdo);
        $jobs = $queue->fetch();
        $this->assertCount(0, $jobs);
    }

    /**
     * Videos are archived without waiting for a transcript or captions, which
     * some never get. The archive_captions stage adds captions later.
     */
    public function testArchivesVideosWithoutATranscriptOrCaptions(): void
    {
        $pdo = $this->createTestDatabase();
        $pdo->exec('INSERT INTO files (chamber,title,date,path,webvtt,capture_directory,transcript,date_created) VALUES ("house","Floor","2025-01-01","https://video.richmondsunlight.com/house/floor/20250101.mp4",NULL,"/house/floor/20250101-1/",NULL,"2025-01-01")');

        $queue = new ArchiveJobQueue($pdo);

        $this->assertSame(1, $queue->countPending());
        $this->assertCount(1, $queue->fetch());
    }

    public function testCarriesTheCaptionTimingCheck(): void
    {
        $pdo = $this->createTestDatabase();
        $pdo->exec('INSERT INTO files (chamber,title,date,path,webvtt,caption_alignment,capture_directory,date_created) VALUES ("house","Floor","2025-01-01","https://video.richmondsunlight.com/house/floor/20250101.mp4","WEBVTT","aligned","/house/floor/20250101-1/","2025-01-01")');

        $this->assertSame('aligned', (new ArchiveJobQueue($pdo))->fetch()[0]->captionAlignment);
    }

    /**
     * '/pending' means a screenshot job is in flight or has failed. Archiving
     * then would move the video to archive.org, out of the screenshot queue's reach.
     */
    public function testExcludesRowsWhoseScreenshotsAreNotFinished(): void
    {
        $pdo = $this->createTestDatabase();

        foreach (['/pending', '/deleted-source'] as $marker) {
            $pdo->prepare(
                'INSERT INTO files (chamber,title,date,path,webvtt,capture_directory,transcript,date_created)
                 VALUES ("house","Floor","2025-01-01","https://video.richmondsunlight.com/house/floor/20250101.mp4","WEBVTT",:dir,"Some transcript","2025-01-01")'
            )->execute([':dir' => $marker]);
        }

        $queue = new ArchiveJobQueue($pdo);
        $this->assertCount(0, $queue->fetch());
        $this->assertSame(0, $queue->countPending());
    }

    /**
     * rs-machine starts the instance when anything is pending. A job waiting on
     * the Internet Archive must not start it, or keep it running, just to ask
     * the archive one question; it is checked on whatever run comes next.
     */
    public function testAJobWaitingOnTheArchiveIsCheckedButIsNotPendingWork(): void
    {
        $pdo = $this->createTestDatabase();
        $pdo->exec('INSERT INTO files (chamber,title,date,path,webvtt,capture_directory,transcript,date_created) VALUES ("house","Floor","2025-01-01","https://video.richmondsunlight.com/house/floor/20250101-1.mp4","WEBVTT","/house/floor/1","Some transcript","2025-01-01")');
        $ledger = new \RichmondSunlight\VideoProcessor\Jobs\JobLedger($pdo, null, fn(): int => time() - 7200);
        $ledger->begin(1, 'archive');
        $ledger->recordWaiting(1, 'archive', 'Still processing.', 600);

        $queue = new ArchiveJobQueue($pdo);
        $this->assertSame(0, $queue->countPending());
        $this->assertCount(1, $queue->fetch(), 'A run that is going anyway checks it.');
    }

    /**
     * Checking an upload is one question to the archive, so upload_archive.php
     * takes those apart from new uploads and does not count them against its
     * limit: counted together, half of every run went on checks.
     */
    public function testHandsOutWaitingAndNewJobsSeparately(): void
    {
        $pdo = $this->createTestDatabase();
        foreach ([1, 2, 3] as $n) {
            $pdo->exec("INSERT INTO files (chamber,title,date,path,capture_directory,date_created) VALUES ('house','Floor','2025-01-0{$n}','https://video.richmondsunlight.com/house/floor/2025010{$n}-{$n}.mp4','/house/floor/{$n}','2025-01-0{$n}')");
        }
        $earlier = new \RichmondSunlight\VideoProcessor\Jobs\JobLedger($pdo, null, fn(): int => time() - 7200);
        // #1 was uploaded two hours ago and is due to be checked; #2 only just now.
        $earlier->begin(1, 'archive');
        $earlier->recordWaiting(1, 'archive', 'Uploaded; still processing.', 600);
        $now = new \RichmondSunlight\VideoProcessor\Jobs\JobLedger($pdo);
        $now->begin(2, 'archive');
        $now->recordWaiting(2, 'archive', 'Uploaded; still processing.', 600);

        $ids = static fn(array $jobs): array => array_map(static fn($job): int => $job->fileId, $jobs);
        $this->assertSame([1], $ids((new ArchiveJobQueue($pdo))->fetch(10, ArchiveJobQueue::WAITING)));
        $this->assertSame([3], $ids((new ArchiveJobQueue($pdo))->fetch(10, ArchiveJobQueue::NOT_WAITING)));
    }

    /**
     * Old videos without captions or a transcript are transcribed on the Mac
     * from archive.org, so they are archived ahead of everything else: until
     * they are, scripts/transcribe_backlog.sh has nothing to do.
     */
    public function testArchivesTheTranscriptBacklogFirst(): void
    {
        $pdo = $this->createTestDatabase();
        $insert = $pdo->prepare('INSERT INTO files (id,chamber,title,date,path,webvtt,capture_directory,date_created) VALUES (?,?,?,?,?,?,?,?)');
        // A new floor session, which would otherwise come first.
        $insert->execute([1, 'house', 'House Session', '2026-12-01', 'https://video.richmondsunlight.com/house/floor/20261201-1.mp4', null, '/house/floor/20261201-1/', '2026-12-01']);
        // In the backlog: 2021, no captions, no transcript.
        $insert->execute([2, 'senate', 'Senate Finance', '2021-02-01', 'https://video.richmondsunlight.com/senate/finance/20210201-2.mp4', null, '/senate/finance/20210201-2/', '2021-02-01']);
        // 2021 too, but captioned: OpenAI only checks its timing.
        $insert->execute([3, 'senate', 'Senate Session', '2021-02-02', 'https://video.richmondsunlight.com/senate/floor/20210202-3.mp4', 'WEBVTT', '/senate/floor/20210202-3/', '2021-02-02']);
        // 2021 and uncaptioned, but already transcribed.
        $insert->execute([4, 'senate', 'Senate Session', '2021-02-03', 'https://video.richmondsunlight.com/senate/floor/20210203-4.mp4', null, '/senate/floor/20210203-4/', '2021-02-03']);
        $pdo->exec("INSERT INTO video_transcript (file_id, text) VALUES (4, 'Good morning.')");
        // Before TRANSCRIBE_FROM: never transcribed at all.
        $insert->execute([5, 'senate', 'Senate Session', '2019-02-01', 'https://video.richmondsunlight.com/senate/floor/20190201-5.mp4', null, '/senate/floor/20190201-5/', '2019-02-01']);

        $ids = array_map(static fn($job) => $job->fileId, (new ArchiveJobQueue($pdo))->fetch(10));

        $this->assertSame(2, $ids[0]);
        $this->assertSame([1, 4, 3, 5], array_slice($ids, 1));
    }

    private function createTestDatabase(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            chamber TEXT,
            committee_id INTEGER,
            title TEXT,
            date TEXT,
            path TEXT,
            html TEXT,
            webvtt TEXT,
            srt TEXT,
            caption_alignment TEXT,
            capture_directory TEXT,
            transcript TEXT,
            video_index_cache TEXT,
            date_created TEXT
        )');
        TestDatabaseFactory::addPipelineTables($pdo);
        $pdo->exec('CREATE TABLE video_transcript (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            file_id INTEGER,
            text TEXT
        )');
        $pdo->exec('CREATE TABLE committees (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT,
            chamber TEXT
        )');
        return $pdo;
    }
}
