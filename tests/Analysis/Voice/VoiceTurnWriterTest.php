<?php

namespace RichmondSunlight\VideoProcessor\Tests\Analysis\Voice;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceTurn;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceTurnWriter;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;

class VoiceTurnWriterTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = TestDatabaseFactory::create();
        TestDatabaseFactory::addPipelineTables($this->pdo);
    }

    private function rows(int $fileId): array
    {
        $stmt = $this->pdo->prepare('SELECT person_id, start_seconds, end_seconds, similarity FROM voice_turns WHERE file_id = ? ORDER BY start_seconds');
        $stmt->execute([$fileId]);

        return array_map(static fn(array $r): array => array_map('floatval', $r), $stmt->fetchAll(PDO::FETCH_NUM));
    }

    public function testReplaceSwapsAVideosTurnsOnly(): void
    {
        $writer = new VoiceTurnWriter($this->pdo);
        $writer->replace(1, [new VoiceTurn(7, 0, 30, 0.81)], '2026-12-17 10:00:00');
        $writer->replace(2, [new VoiceTurn(8, 10, 20, 0.6)], '2026-12-17 10:00:00');
        $writer->replace(1, [new VoiceTurn(-101, 40, 60, 0.7), new VoiceTurn(9, 60, 90, 0.55)], '2026-12-17 11:00:00');
        $this->assertSame([[-101.0, 40.0, 60.0, 0.7], [9.0, 60.0, 90.0, 0.55]], $this->rows(1));
        $this->assertSame([[8.0, 10.0, 20.0, 0.6]], $this->rows(2));
    }

    public function testReplaceWithNoTurnsClearsTheVideo(): void
    {
        $writer = new VoiceTurnWriter($this->pdo);
        $writer->replace(1, [new VoiceTurn(7, 0, 30, 0.81)], '2026-12-17 10:00:00');
        $writer->replace(1, [], '2026-12-17 11:00:00');
        $this->assertSame([], $this->rows(1));
    }
}
