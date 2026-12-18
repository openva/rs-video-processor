<?php

namespace RichmondSunlight\VideoProcessor\Tests\Analysis\Voice;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceJobQueue;
use RichmondSunlight\VideoProcessor\Jobs\JobLedger;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;

class VoiceJobQueueTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = TestDatabaseFactory::create();
    }

    private function video(int $id, string $date, string $event, string $path, bool $speakerRows = true): void
    {
        $this->pdo->prepare('INSERT INTO files (id, chamber, date, path, video_index_cache) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, 'senate', $date, $path, json_encode(['event_type' => $event], JSON_PRETTY_PRINT)]);
        if ($speakerRows) {
            $this->pdo->prepare("INSERT INTO video_index (file_id, time, screenshot, raw_text, type, linked_id, ignored)
                VALUES (?, '00:00:00', '00000000', '/none', 'legislator', NULL, 'y')")->execute([$id]);
        }
    }

    public function testPendingNeedsOurCopyTheYearsAndSpeakerRows(): void
    {
        $this->video(1, '2025-02-01', 'floor', 'https://video.richmondsunlight.com/senate/floor/20250201-1.mp4');
        $this->video(2, '2025-02-01', 'committee', 'https://archive.org/download/x/x.mp4');
        $this->video(3, '2025-02-01', 'floor', 'https://www.youtube.com/watch?v=abc');           // not our copy
        $this->video(4, '2025-02-01', 'floor', 'https://video.richmondsunlight.com/x.mp4', false); // speakers not run
        $this->video(5, '2019-02-01', 'floor', 'https://video.richmondsunlight.com/y.mp4');       // too old
        $queue = new VoiceJobQueue($this->pdo);
        $this->assertSame(2, $queue->countPending());
        $this->assertSame([1, 2], (function () use ($queue) {
            $ids = $queue->fetch(10);
            sort($ids);
            return $ids;
        })());
    }

    public function testOldCommitteeIsNotWanted(): void
    {
        $this->video(1, '2023-02-01', 'committee', 'https://video.richmondsunlight.com/a.mp4');
        $this->video(2, '2023-02-01', 'floor', 'https://video.richmondsunlight.com/b.mp4');
        $this->assertSame([2], (new VoiceJobQueue($this->pdo))->fetch(10));
    }

    public function testDoneIsNotPendingUntilRequested(): void
    {
        $this->video(1, '2025-02-01', 'floor', 'https://video.richmondsunlight.com/a.mp4');
        $ledger = new JobLedger($this->pdo);
        $ledger->recordSuccess(1, JobLedger::STAGE_VOICE);
        $queue = new VoiceJobQueue($this->pdo);
        $this->assertSame(0, $queue->countPending());
        $ledger->request(1, JobLedger::STAGE_VOICE);
        $this->assertSame(1, $queue->countPending());
    }

    public function testAFetchedJobIsClaimed(): void
    {
        $this->video(1, '2025-02-01', 'floor', 'https://video.richmondsunlight.com/a.mp4');
        $queue = new VoiceJobQueue($this->pdo);
        $this->assertSame([1], $queue->fetch(1));
        $this->assertSame([], $queue->fetch(1));
    }

    public function testRematchFetchesOnlyVideosAskedForAgain(): void
    {
        $this->video(1, '2025-02-01', 'floor', 'https://video.richmondsunlight.com/a.mp4');
        $this->video(2, '2025-02-02', 'floor', 'https://video.richmondsunlight.com/b.mp4');
        $ledger = new JobLedger($this->pdo);
        $ledger->recordSuccess(1, JobLedger::STAGE_VOICE);
        $ledger->request(1, JobLedger::STAGE_VOICE);
        $queue = new VoiceJobQueue($this->pdo);
        $this->assertSame([1], $queue->fetch(10, true));
        $this->assertSame([2], $queue->fetch(10));
    }
}
