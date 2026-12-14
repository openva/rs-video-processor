<?php

namespace RichmondSunlight\VideoProcessor\Tests\Maintenance;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Analysis\Speakers\LegislatorDirectory;
use RichmondSunlight\VideoProcessor\Maintenance\SpeakerLinkRepairer;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;

class SpeakerLinkRepairerTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = TestDatabaseFactory::create();
        $people = [
            [384, 'Davis, Glenn', 'Glenn R. Davis', 'house', '2014-01-08', '2024-01-10'],
            [500, 'Davis, Will', 'Will P. Davis', 'house', '2024-01-10', null],
            [342, 'Surovell, Scott', 'Scott A. Surovell', 'senate', '2010-01-13', null],
        ];
        foreach ($people as [$id, $name, $formal, $chamber, $started, $ended]) {
            $this->pdo->prepare('INSERT INTO people (id, name, name_formal) VALUES (?, ?, ?)')
                ->execute([$id, $name, $formal]);
            $this->pdo->prepare('INSERT INTO terms (person_id, chamber, date_started, date_ended) VALUES (?, ?, ?, ?)')
                ->execute([$id, $chamber, $started, $ended]);
        }
        $this->pdo->exec("INSERT INTO files (id, chamber, date) VALUES (5136, 'house', '2025-12-05')");
        $this->pdo->exec("INSERT INTO files (id, chamber, date) VALUES (5167, 'senate', '2025-07-22')");
        $this->pdo->exec("INSERT INTO files (id, chamber, date) VALUES (100, 'house', '2020-02-01')");

        $this->index(5136, '01:15:42', 'Delegate Davis', 384);
        $this->index(5136, '01:16:12', 'Surovell', 342);
        $this->index(5167, '00:01:55', 'DAVID LEVY', 384);
        $this->index(5167, '00:02:00', 'DAVID LEVY', 384, 'y');
        // Glenn Davis in office: left alone.
        $this->index(100, '00:00:10', 'Glenn Davis', 384);
    }

    public function testFindsVideosLinkingSomeoneOutOfOffice(): void
    {
        $this->assertSame([5136, 5167], $this->repairer()->candidates(0, 10));
        $this->assertSame([5167], $this->repairer()->candidates(5136, 10));
    }

    public function testInspectingChangesNothing(): void
    {
        $changes = $this->repairer()->inspect(5136);

        $this->assertSame([['raw_text' => 'Delegate Davis', 'from' => 384, 'to' => 500]], $this->summarize($changes));
        $this->assertSame([384, 342], $this->linkedIds(5136));
    }

    public function testRelinksToWhoeverWasInOffice(): void
    {
        $this->repairer()->repair(5136);

        $this->assertSame([500, 342], $this->linkedIds(5136));
    }

    public function testUnlinksWhenNobodyInOfficeMatches(): void
    {
        $changes = $this->repairer()->repair(5167);

        $this->assertSame([['raw_text' => 'DAVID LEVY', 'from' => 384, 'to' => null]], $this->summarize($changes));
        // The ignored row is not a speaker; it is left as it was.
        $this->assertSame([null, 384], $this->linkedIds(5167));
    }

    public function testLeavesLinksToPeopleInOffice(): void
    {
        $this->assertSame([], $this->repairer()->repair(100));
        $this->assertSame([384], $this->linkedIds(100));
    }

    private function repairer(): SpeakerLinkRepairer
    {
        return new SpeakerLinkRepairer($this->pdo, new LegislatorDirectory($this->pdo));
    }

    private function index(int $fileId, string $time, string $raw, int $linkedId, string $ignored = 'n'): void
    {
        $this->pdo->prepare("INSERT INTO video_index (file_id, time, screenshot, raw_text, type, linked_id, ignored, date_created)
            VALUES (?, ?, '00000001', ?, 'legislator', ?, ?, '2026-01-01')")
            ->execute([$fileId, $time, $raw, $linkedId, $ignored]);
    }

    /** @return list<?int> */
    private function linkedIds(int $fileId): array
    {
        $stmt = $this->pdo->prepare('SELECT linked_id FROM video_index WHERE file_id = ? ORDER BY time');
        $stmt->execute([$fileId]);
        return array_map(fn($id) => $id === null ? null : (int) $id, $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<array{raw_text:string, from:int, to:?int}> */
    private function summarize(array $changes): array
    {
        return array_map(fn($c) => ['raw_text' => $c['raw_text'], 'from' => $c['from'], 'to' => $c['to']], $changes);
    }
}
