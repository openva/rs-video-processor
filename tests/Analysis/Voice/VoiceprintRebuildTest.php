<?php

namespace RichmondSunlight\VideoProcessor\Tests\Analysis\Voice;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceprintRebuild;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceprintStore;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceWindows;
use RichmondSunlight\VideoProcessor\Jobs\JobLedger;
use RichmondSunlight\VideoProcessor\Tests\Support\InMemoryVoiceWindowStore;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;

class VoiceprintRebuildTest extends TestCase
{
    private PDO $pdo;
    private InMemoryVoiceWindowStore $store;
    private VoiceprintStore $prints;
    private JobLedger $ledger;

    protected function setUp(): void
    {
        $this->pdo = TestDatabaseFactory::create();
        $this->store = new InMemoryVoiceWindowStore();
        $this->prints = new VoiceprintStore($this->pdo);
        $this->ledger = new JobLedger($this->pdo);
        $this->pdo->exec("INSERT INTO people (id, name) VALUES (7, 'Surovell, Scott'), (9, 'Deeds, Creigh')");
    }

    private function video(int $id, string $date = '2025-02-01', int $person = 7, string $chyron = 'SENATOR SCOTT A. SUROVELL'): void
    {
        $this->pdo->prepare("INSERT INTO files (id, chamber, date, path, video_index_cache) VALUES (?, 'senate', ?, 'p', ?)")
            ->execute([$id, $date, json_encode(['event_type' => 'floor'], JSON_PRETTY_PRINT)]);
        $this->pdo->prepare("INSERT INTO video_index (file_id, time, screenshot, raw_text, type, linked_id, ignored)
            VALUES (?, '00:00:10', '1', ?, 'legislator', ?, 'n')")->execute([$id, $chyron, $person]);
        $starts = array_map('floatval', range(0, 57));
        $this->store->put($id, (new VoiceWindows(str_repeat("\1", 60), $starts, array_map(static fn() => [1.0, 0.0, 0.0], $starts)))->toBytes());
        $this->ledger->recordSuccess($id, JobLedger::STAGE_VOICE);
    }

    private function rebuild(string $now = '2026-12-17 12:00:00'): VoiceprintRebuild
    {
        return new VoiceprintRebuild($this->pdo, $this->store, $this->prints, $this->ledger, $now);
    }

    private function jobStatus(int $fileId): string
    {
        $stmt = $this->pdo->prepare("SELECT status FROM video_jobs WHERE file_id = ? AND stage = 'voice'");
        $stmt->execute([$fileId]);

        return (string) $stmt->fetchColumn();
    }

    public function testBuildsFromChyronTurnsAndRequestsRematching(): void
    {
        $this->video(1);
        $this->video(2);
        $result = $this->rebuild()->run();
        $this->assertSame(['people' => 1, 'videos' => 2, 'requested' => 2], $result);
        $this->assertSame([7], array_keys($this->prints->load()));
        $this->assertSame(JobLedger::STATUS_PENDING, $this->jobStatus(1));
        $this->assertSame(JobLedger::STATUS_PENDING, $this->jobStatus(2));
    }

    public function testDueWithoutVoiceprints(): void
    {
        $this->assertTrue($this->rebuild()->due());
    }

    public function testNotDueWithinAWeek(): void
    {
        $this->prints->replaceAll([7 => [1.0, 0.0, 0.0]], [7 => 30], [7 => 1], '2026-12-10 00:00:00');
        $this->assertFalse($this->rebuild('2026-12-16 23:59:00')->due());
        $this->assertTrue($this->rebuild('2026-12-17 00:00:00')->due());
    }

    /**
     * Matching every video again each week would keep the instance busy for
     * hours: only recent videos, and those with no turns yet (matched before
     * there were voiceprints), are asked for.
     */
    public function testRequestsOnlyRecentOrUnmatchedVideos(): void
    {
        $this->prints->replaceAll([7 => [1.0, 0.0, 0.0]], [7 => 30], [7 => 1], '2026-12-01 00:00:00');
        $this->video(1, '2026-12-01');
        $this->video(2, '2025-02-01');
        $this->video(3, '2025-02-01');
        foreach ([1, 2] as $id) {
            $this->pdo->exec("INSERT INTO voice_turns (file_id, person_id, start_seconds, end_seconds, similarity, date_created)
                VALUES ({$id}, 7, 0, 30, 0.8, '2026-12-01 00:00:00')");
        }
        $this->assertSame(2, $this->rebuild()->run()['requested']);
        $this->assertSame(JobLedger::STATUS_PENDING, $this->jobStatus(1));
        $this->assertSame(JobLedger::STATUS_DONE, $this->jobStatus(2));
        $this->assertSame(JobLedger::STATUS_PENDING, $this->jobStatus(3));
    }

    public function testAWindowFileWithNoFilesRowIsSkipped(): void
    {
        $this->video(1);
        $this->store->put(99, (new VoiceWindows("\1\1\1", [0.0], [[1.0, 0.0, 0.0]]))->toBytes());
        $this->assertSame(1, $this->rebuild()->run()['videos']);
    }

    public function testIgnoredRowsTeachNothing(): void
    {
        $this->video(1);
        $this->pdo->exec("UPDATE video_index SET ignored = 'y'");
        $this->assertSame(0, $this->rebuild()->run()['people']);
    }

    /**
     * While voiceprints are still growing (the first weeks, when the earliest
     * were built from a handful of videos), every video is matched again: its
     * turns were made without the people enrolled since.
     */
    public function testEveryVideoIsMatchedAgainWhenTheVoiceprintsGrow(): void
    {
        $this->prints->replaceAll([7 => [1.0, 0.0, 0.0]], [7 => 30], [7 => 1], '2026-12-01 00:00:00');
        $this->video(1, '2025-02-01');
        $this->video(2, '2025-02-02', 9, 'SENATOR R. CREIGH DEEDS');
        $this->pdo->exec("INSERT INTO voice_turns (file_id, person_id, start_seconds, end_seconds, similarity, date_created)
            VALUES (1, 7, 0, 30, 0.8, '2026-12-01 00:00:00'), (2, 7, 0, 30, 0.8, '2026-12-01 00:00:00')");
        $result = $this->rebuild()->run();
        $this->assertSame(2, $result['people']);
        $this->assertSame(2, $result['requested']);
        $this->assertSame(JobLedger::STATUS_PENDING, $this->jobStatus(1));
    }
}
