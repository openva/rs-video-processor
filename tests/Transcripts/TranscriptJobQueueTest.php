<?php

namespace RichmondSunlight\VideoProcessor\Tests\Transcripts;

use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;
use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Jobs\JobLedger;
use RichmondSunlight\VideoProcessor\Transcripts\OpenAIBudget;
use RichmondSunlight\VideoProcessor\Transcripts\TranscriptJobQueue;

class TranscriptJobQueueTest extends TestCase
{
    public function testFetchesJobsWithoutExistingTranscripts(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            chamber TEXT,
            title TEXT,
            path TEXT,
            html TEXT,
            webvtt TEXT,
            srt TEXT,
            date TEXT,
            date_created TEXT
        )');
        TestDatabaseFactory::addPipelineTables($pdo);
        $pdo->exec('CREATE TABLE video_transcript (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            file_id INTEGER,
            text TEXT,
            time_start TEXT,
            time_end TEXT
        )');

        $pdo->prepare('INSERT INTO files (chamber, title, path, webvtt, srt, date, date_created) VALUES ("house", "Test", :path, "", "", "20250101", "2025-01-01")')->execute([
            ':path' => 'https://video.richmondsunlight.com/house/floor/20250101.mp4',
        ]);

        $queue = TranscriptJobQueue::stage($pdo);
        $jobs = $queue->fetch();

        $this->assertCount(1, $jobs);
        $this->assertSame('house', strtolower($jobs[0]->chamber));
    }

    private function database(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE files (
            id INTEGER PRIMARY KEY AUTOINCREMENT, chamber TEXT, title TEXT, path TEXT, html TEXT,
            webvtt TEXT, srt TEXT, date TEXT, date_created TEXT
        )');
        TestDatabaseFactory::addPipelineTables($pdo);
        $pdo->exec('CREATE TABLE video_transcript (
            id INTEGER PRIMARY KEY AUTOINCREMENT, file_id INTEGER, text TEXT, time_start TEXT, time_end TEXT
        )');
        return $pdo;
    }

    private function addVideo(PDO $pdo, string $path, string $date): int
    {
        $pdo->prepare("INSERT INTO files (chamber, title, path, date, date_created) VALUES ('house', 'House Session', :path, :date, :date)")
            ->execute([':path' => $path, ':date' => $date]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * Once OpenAI's cap is reached, every transcript job is set aside, so
     * none counts as pending and rs-machine does not start the instance.
     */
    public function testPutAllAsideStopsCountingUntilResumed(): void
    {
        $pdo = $this->database();
        $first = $this->addVideo($pdo, 'https://video.richmondsunlight.com/house/floor/a.mp4', '2026-01-10');
        $this->addVideo($pdo, 'https://video.richmondsunlight.com/house/floor/b.mp4', '2026-01-11');
        $running = $this->addVideo($pdo, 'https://video.richmondsunlight.com/house/floor/c.mp4', '2026-01-12');
        $ledger = new JobLedger($pdo);
        $ledger->recordFailure($first, JobLedger::STAGE_TRANSCRIPT, 'earlier failure');
        $pdo->exec("UPDATE video_jobs SET next_attempt_at = '2000-01-01 00:00:00'");
        $ledger->claim($running, JobLedger::STAGE_TRANSCRIPT);
        $queue = TranscriptJobQueue::stage($pdo);
        $this->assertSame(2, $queue->countPending());

        $this->assertSame(2, $queue->putAllAside('cap reached', time() + 86400));

        $this->assertSame(0, $queue->countPending());
        $this->assertSame([], $queue->fetch());
        $rows = array_map(
            static fn(array $r): array => ['file_id' => (int) $r['file_id'], 'status' => $r['status'], 'attempts' => (int) $r['attempts']],
            $pdo->query('SELECT file_id, status, attempts FROM video_jobs ORDER BY file_id')->fetchAll(PDO::FETCH_ASSOC)
        );
        // An earlier failure still counts; a job running now is left alone.
        $this->assertSame([
            ['file_id' => $first, 'status' => 'waiting', 'attempts' => 1],
            ['file_id' => $first + 1, 'status' => 'waiting', 'attempts' => 0],
            ['file_id' => $running, 'status' => 'running', 'attempts' => 0],
        ], $rows);

        $this->assertSame(2, $ledger->resumeWaiting(JobLedger::STAGE_TRANSCRIPT));
        $this->assertSame(2, $queue->countPending());
    }

    /** Once archived, a video's audio is read from archive.org, which is free. */
    public function testFetchesArchivedVideosFrom2020On(): void
    {
        $pdo = $this->database();
        $archived = $this->addVideo($pdo, 'https://archive.org/download/va-house-20250101-1/va-house-20250101-1.mp4', '2025-01-01');
        $this->addVideo($pdo, 'https://archive.org/download/rs-house-20191231-house-session/ia_video_x.mp4', '2019-12-31');
        // An old details URL names no file to read.
        $this->addVideo($pdo, 'https://archive.org/details/rs-house-20250102-house-session', '2025-01-02');

        $queue = TranscriptJobQueue::stage($pdo);
        $jobs = $queue->fetch(10);

        $this->assertSame([$archived], array_map(static fn($job) => $job->fileId, $jobs));
        $this->assertSame('https://archive.org/download/va-house-20250101-1/va-house-20250101-1.mp4', $jobs[0]->videoUrl);
    }

    public function testCountsArchivedVideosFrom2020On(): void
    {
        $pdo = $this->database();
        $this->addVideo($pdo, 'https://video.richmondsunlight.com/house/floor/20250101.mp4', '2025-01-01');
        $this->addVideo($pdo, 'https://archive.org/download/va-house-20250102-2/va-house-20250102-2.mp4', '2025-01-02');
        $this->addVideo($pdo, 'https://archive.org/download/rs-house-20100101-house-session/ia_video_x.mp4', '2010-01-01');

        $this->assertSame(2, (TranscriptJobQueue::stage($pdo))->countPending());
    }

    public function testArchivedVideosWithTranscriptsAreNotFetched(): void
    {
        $pdo = $this->database();
        $id = $this->addVideo($pdo, 'https://archive.org/download/va-house-20250101-1/va-house-20250101-1.mp4', '2025-01-01');
        $pdo->prepare("INSERT INTO video_transcript (file_id, text, time_start, time_end) VALUES (:id, 'Hello', '00:00:01', '00:00:02')")
            ->execute([':id' => $id]);

        $this->assertSame([], (TranscriptJobQueue::stage($pdo))->fetch(10));
    }

    /**
     * Once this month's budget is spent, videos without captions wait for next
     * month, uncounted, and videos with captions go on.
     */
    public function testASpentBudgetLeavesOnlyCaptionedVideos(): void
    {
        $pdo = $this->database();
        $captioned = $this->addCaptionedVideo($pdo, 'https://video.richmondsunlight.com/house/floor/a.mp4', '2026-01-10');
        $uncaptioned = $this->addVideo($pdo, 'https://video.richmondsunlight.com/house/floor/b.mp4', '2026-01-11');
        // $0.10: ten minutes of audio is $0.06.
        $budget = new OpenAIBudget($pdo, 0.10);

        $this->assertSame(2, TranscriptJobQueue::stage($pdo, $budget)->countPending());

        $budget->record(600);
        $this->assertSame(2, TranscriptJobQueue::stage($pdo, $budget)->countPending());

        $budget->record(600);
        $queue = TranscriptJobQueue::stage($pdo, $budget);
        $this->assertSame(1, $queue->countPending());
        $this->assertSame([$captioned], self::ids($queue->fetch(10)));
        // Nothing marks the other: next month, it is simply counted again.
        $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM video_jobs WHERE file_id = {$uncaptioned}")->fetchColumn());
    }

    private function addCaptionedVideo(PDO $pdo, string $path, string $date): int
    {
        $id = $this->addVideo($pdo, $path, $date);
        $pdo->prepare("UPDATE files SET webvtt = 'WEBVTT' WHERE id = :id")->execute([':id' => $id]);
        return $id;
    }

    private static function ids(array $jobs): array
    {
        $ids = array_map(static fn($job): int => is_array($job) ? $job['id'] : $job->fileId, $jobs);
        sort($ids);
        return $ids;
    }

    /**
     * Transcribing a video without captions costs OpenAI $0.36 an hour of
     * video, so the old ones are left to bin/transcribe_backlog.php; nothing
     * before 2020 is transcribed at all.
     */
    public function testTheStageLeavesOldUncaptionedVideosToTheBacklog(): void
    {
        $pdo = $this->database();
        $recent = $this->addVideo($pdo, 'https://video.richmondsunlight.com/house/floor/20240115.mp4', '2024-01-15');
        $oldCaptioned = $this->addCaptionedVideo($pdo, 'https://video.richmondsunlight.com/house/floor/20210115.mp4', '2021-01-15');
        $this->addVideo($pdo, 'https://video.richmondsunlight.com/house/floor/20210116.mp4', '2021-01-16');
        $this->addVideo($pdo, 'https://archive.org/download/va-house-20210117-3/va-house-20210117-3.mp4', '2021-01-17');
        $this->addCaptionedVideo($pdo, 'https://video.richmondsunlight.com/house/floor/20190115.mp4', '2019-01-15');
        $this->addVideo($pdo, 'https://video.richmondsunlight.com/house/floor/20190116.mp4', '2019-01-16');

        $queue = TranscriptJobQueue::stage($pdo);
        $this->assertSame(2, $queue->countPending());
        $this->assertSame([$recent, $oldCaptioned], self::ids($queue->fetch(10)));
    }

    /**
     * The backlog is read from archive.org, which is free: an S3 copy would
     * cost $0.09 a GB to read from outside AWS, and again to archive later.
     */
    public function testTheBacklogListsOldUncaptionedVideosOnceArchived(): void
    {
        $pdo = $this->database();
        $this->addVideo($pdo, 'https://video.richmondsunlight.com/house/floor/20240115.mp4', '2024-01-15');
        $this->addCaptionedVideo($pdo, 'https://archive.org/download/va-house-20210115-1/va-house-20210115-1.mp4', '2021-01-15');
        $this->addVideo($pdo, 'https://video.richmondsunlight.com/house/floor/20210116.mp4', '2021-01-16');
        $archived = $this->addVideo($pdo, 'https://archive.org/download/va-house-20210117-3/va-house-20210117-3.mp4', '2021-01-17');
        $this->addVideo($pdo, 'https://archive.org/download/va-house-20190117-4/va-house-20190117-4.mp4', '2019-01-17');
        $done = $this->addVideo($pdo, 'https://archive.org/download/va-house-20210118-5/va-house-20210118-5.mp4', '2021-01-18');
        $pdo->prepare("INSERT INTO video_transcript (file_id, text, time_start, time_end) VALUES (:id, 'Hello', '00:00:01', '00:00:02')")
            ->execute([':id' => $done]);

        $backlog = TranscriptJobQueue::backlog($pdo)->listAll();

        $this->assertSame([$archived], self::ids($backlog));
        $this->assertSame('https://archive.org/download/va-house-20210117-3/va-house-20210117-3.mp4', $backlog[0]['path']);
        // Nothing is claimed: the stage never takes these.
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM video_jobs')->fetchColumn());
    }
}
