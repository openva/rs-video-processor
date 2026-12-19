<?php

namespace RichmondSunlight\VideoProcessor\Tests\Analysis\Voice;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceprintStore;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceProcessor;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceTurnWriter;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceWindowComputer;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceWindows;
use RichmondSunlight\VideoProcessor\Tests\Support\InMemoryVoiceWindowStore;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;
use RichmondSunlight\VideoProcessor\Transcripts\AudioExtractor;

class VoiceProcessorTest extends TestCase
{
    private PDO $pdo;
    private InMemoryVoiceWindowStore $store;
    public int $extracted = 0;
    public int $computed = 0;
    /** @var list<string> audio files handed out */
    public array $audioFiles = [];
    private string $computes;

    protected function setUp(): void
    {
        $this->pdo = TestDatabaseFactory::create();
        $this->store = new InMemoryVoiceWindowStore();
        $this->pdo->exec("INSERT INTO files (id, chamber, date, path) VALUES (1, 'senate', '2025-02-01', 'https://video.richmondsunlight.com/a.mp4')");
        $this->pdo->exec("INSERT INTO people (id, name) VALUES (7, 'Surovell, Scott'), (8, 'Deeds, Creigh'), (9, 'Norment, Tommy')");
        $this->pdo->exec("INSERT INTO terms (person_id, chamber, date_started, date_ended) VALUES
            (7, 'senate', '2024-01-10', NULL), (8, 'senate', '2024-01-10', NULL), (9, 'senate', '2020-01-08', '2024-01-09')");
        $this->computes = $this->speaking(60, [1.0, 0.0, 0.0])->toBytes();
    }

    /** $seconds of speech, every window the same voice. */
    private function speaking(int $seconds, array $voice, string $mark = "\1"): VoiceWindows
    {
        $starts = $mark === "\1" ? array_map('floatval', range(0, $seconds - 3)) : [];

        return new VoiceWindows(str_repeat($mark, $seconds), $starts, array_map(static fn() => $voice, $starts));
    }

    private function processor(): VoiceProcessor
    {
        $test = $this;
        $audio = new class ($test) extends AudioExtractor {
            public function __construct(private VoiceProcessorTest $test)
            {
            }

            /** Whisper's 32 kbps MP3 shifts the voice numbers off those the cutoff was set on. */
            public function extract(string $videoUrl): string
            {
                throw new \LogicException('The voice stage must not read the lossy MP3.');
            }

            public function extractLossless(string $videoUrl): string
            {
                $this->test->extracted++;
                $path = tempnam(sys_get_temp_dir(), 'voice_test_');
                $this->test->audioFiles[] = $path;
                return $path;
            }
        };
        $computer = new class ($test, $this->computes) implements VoiceWindowComputer {
            public function __construct(private VoiceProcessorTest $test, private string $bytes)
            {
            }

            public function compute(string $audioPath): string
            {
                $this->test->computed++;
                return $this->bytes;
            }
        };

        return new VoiceProcessor(
            $this->pdo,
            $this->store,
            $audio,
            $computer,
            new VoiceprintStore($this->pdo),
            new VoiceTurnWriter($this->pdo),
            0.53
        );
    }

    private function turns(): array
    {
        return $this->pdo->query('SELECT person_id, start_seconds, end_seconds FROM voice_turns WHERE file_id = 1 ORDER BY start_seconds')
            ->fetchAll(PDO::FETCH_NUM);
    }

    private function prints(array $prints): void
    {
        $n = array_fill_keys(array_keys($prints), 30);
        (new VoiceprintStore($this->pdo))->replaceAll($prints, $n, $n, '2026-12-17 00:00:00');
    }

    public function testWithoutVoiceprintsStoresWindowsAndNoTurns(): void
    {
        $this->assertSame(0, $this->processor()->process(1));
        $this->assertSame(1, $this->computed);
        $this->assertSame($this->computes, $this->store->files[1]);
        $this->assertSame([], $this->turns());
        foreach ($this->audioFiles as $file) {
            $this->assertFileDoesNotExist($file);
        }
    }

    public function testStoredWindowsAreMatchedWithoutAudio(): void
    {
        $this->store->put(1, $this->speaking(30, [0.0, 1.0, 0.0])->toBytes());
        $this->prints([7 => [1.0, 0.0, 0.0], 8 => [0.0, 1.0, 0.0]]);
        $this->assertSame(1, $this->processor()->process(1));
        $this->assertSame([0, 0], [$this->extracted, $this->computed]);
        $this->assertSame([[8, 0, 30]], $this->turns());
    }

    public function testWritesTurnsAboveTheCutoff(): void
    {
        $this->prints([7 => [1.0, 0.0, 0.0]]);
        $this->assertSame(1, $this->processor()->process(1));
        $this->assertSame([[7, 0, 60]], $this->turns());
    }

    public function testAVideoWithNoSpeechIsDoneWithNoTurns(): void
    {
        $this->computes = $this->speaking(60, [1.0, 0.0, 0.0], "\0")->toBytes();
        $this->prints([7 => [1.0, 0.0, 0.0]]);
        $this->assertSame(0, $this->processor()->process(1));
        $this->assertSame([], $this->turns());
    }

    public function testOnlyPeopleInOfficeThatDayAreCandidates(): void
    {
        $this->store->put(1, $this->speaking(30, [0.0, 0.0, 1.0])->toBytes());
        $this->prints([7 => [1.0, 0.0, 0.0], 9 => [0.0, 0.0, 1.0]]);
        $this->processor()->process(1);
        $this->assertSame([], $this->turns()); // only Norment's voice matched, and he had left
    }

    public function testRematchingReplacesEarlierTurns(): void
    {
        $this->store->put(1, $this->speaking(30, [1.0, 0.0, 0.0])->toBytes());
        $this->prints([7 => [1.0, 0.0, 0.0]]);
        $this->processor()->process(1);
        $this->prints([8 => [1.0, 0.0, 0.0]]);
        $this->processor()->process(1);
        $this->assertSame([[8, 0, 30]], $this->turns());
    }
}
