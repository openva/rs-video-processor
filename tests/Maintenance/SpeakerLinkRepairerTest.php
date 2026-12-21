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
            [469, 'Graves, Angelia Williams', 'Angelia Williams Graves', 'senate', '2023-11-20', null],
            [484, 'Williams, Wren', 'Wren M. Williams', 'house', '2022-01-12', null],
            [98, 'Watts, Vivian', 'Vivian E. Watts', 'house', '1996-01-10', null],
            [449, 'Cole, Josh', 'Joshua G. Cole', 'house', '2020-01-08', null],
            [554, 'Cole, Nicole', 'Nicole Tarlton Cole', 'house', '2026-01-14', null],
            [285, 'Norment, Tommy', 'Thomas K. Norment, Jr.', 'senate', '1992-01-01', '2024-01-10'],
            [210, 'Miller, John', 'John C. Miller', 'senate', '2008-01-09', '2016-04-04'],
            [180, 'Miller, Paula', 'Paula J. Miller', 'house', '2004-01-14', '2012-01-11'],
            [75, 'Marshall, Bob', 'Robert G. Marshall', 'house', '1992-01-08', '2018-01-10'],
            [60, 'Marshall, Daniel', 'Daniel W. Marshall, III', 'house', '2002-01-09', '2022-01-12'],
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

    // --- every link, not only those to people out of office ---

    /** Real cases, as stored in December 2026. */
    private function inOfficeCases(): void
    {
        $this->pdo->exec("INSERT INTO files (id, chamber, date) VALUES (18584, 'senate', '2026-02-03')");
        $this->pdo->exec("INSERT INTO files (id, chamber, date) VALUES (18842, 'house', '2026-01-21')");
        $this->pdo->exec("INSERT INTO files (id, chamber, date) VALUES (14916, 'house', '2026-02-03')");
        $this->pdo->exec("INSERT INTO files (id, chamber, date) VALUES (700, 'senate', '2016-02-01')");
        $this->index(18584, '01:08:38', 'WILLIAMS GRAVES', 484);
        $this->index(18842, '00:40:19', 'Hatcher', 98);
        $this->index(18842, '00:41:16', 'Delegate Watts', 98);
        $this->index(14916, '00:10:00', 'Delegate Cole', 449);
        // An older chyron today's matcher can't read, but which does name him.
        $this->index(700, '00:05:00', "Sen. Thomas K. Norment. Jr (R) James City", 285);
    }

    public function testEveryLinkRelinksToWhomTodaysMatcherFinds(): void
    {
        $this->inOfficeCases();

        $changes = $this->repairer(everyLink: true)->repair(18584);

        $this->assertSame([['raw_text' => 'WILLIAMS GRAVES', 'from' => 484, 'to' => 469]], $this->summarize($changes));
    }

    public function testEveryLinkUnlinksTextThatDoesNotNameThem(): void
    {
        $this->inOfficeCases();

        $changes = $this->repairer(everyLink: true)->repair(18842);

        // A committee staff member on the microphone label; the delegate's own label is kept.
        $this->assertSame([['raw_text' => 'Hatcher', 'from' => 98, 'to' => null]], $this->summarize($changes));
        $this->assertSame([null, 98], $this->linkedIds(18842));
    }

    public function testEveryLinkUnlinksAGuessBetweenTwoInOffice(): void
    {
        $this->inOfficeCases();

        $changes = $this->repairer(everyLink: true)->repair(14916);

        $this->assertSame([['raw_text' => 'Delegate Cole', 'from' => 449, 'to' => null]], $this->summarize($changes));
    }

    public function testEveryLinkKeepsAnOlderChyronThatNamesThem(): void
    {
        $this->inOfficeCases();

        $this->assertSame([], $this->repairer(everyLink: true)->repair(700));
        $this->assertSame([285], $this->linkedIds(700));
    }

    /**
     * Where the text resembles both people, only the chamber can say the stored one
     * is wrong: Wren Williams sits in the House, and that was a Senate committee.
     * Today's matcher reads older chyrons badly, and both of these are right.
     */
    public function testEveryLinkKeepsALinkTheTextAndChamberFit(): void
    {
        $this->pdo->exec("INSERT INTO files (id, chamber, date) VALUES (800, 'senate', '2010-02-01')");
        $this->pdo->exec("INSERT INTO files (id, chamber, date) VALUES (801, 'house', '2014-02-01')");
        $this->index(800, '00:01:00', 'Senator J. Miller (D) Newport News', 210);
        $this->index(801, '00:01:00', 'Dei. Robert G. Marshall Prince William (R-13)', 75);
        $directory = $this->createMock(LegislatorDirectory::class);
        $directory->method('matchIds')->willReturnCallback(
            fn(string $text) => str_contains($text, 'Miller') ? [180] : [60]
        );
        $repairer = new SpeakerLinkRepairer($this->pdo, $directory, true);

        $this->assertSame([], $repairer->repair(800));
        $this->assertSame([], $repairer->repair(801));
    }

    public function testEveryLinkKeepsATieOnALongerChyron(): void
    {
        $this->pdo->exec("INSERT INTO files (id, chamber, date) VALUES (802, 'house', '2014-02-01')");
        $this->index(802, '00:01:00', 'Del. Robert (3. Marshall Prince William (R-13)', 75);
        $directory = $this->createMock(LegislatorDirectory::class);
        $directory->method('matchIds')->willReturn([60, 75]);

        $this->assertSame([], (new SpeakerLinkRepairer($this->pdo, $directory, true))->repair(802));
    }

    /**
     * A legislator's chyron, by its party and district, whose surname OCR garbled:
     * the link was made when it could be read, and is right.
     */
    public function testEveryLinkKeepsAGarbledChyronWithAPartyAndDistrict(): void
    {
        $this->pdo->exec("INSERT INTO files (id, chamber, date) VALUES (803, 'house', '2013-02-01')");
        $this->index(803, '00:01:00', 'Del. Richard P. "Dickie" Be Slaunlon (R-20)', 75);
        $this->index(803, '00:02:00', 'Del. Matthew JBITIBS Portsmouth (D80)', 75);
        $directory = $this->createMock(LegislatorDirectory::class);
        $directory->method('matchIds')->willReturn([]);

        $this->assertSame([], (new SpeakerLinkRepairer($this->pdo, $directory, true))->repair(803));
    }

    public function testEveryLinkStillRepairsLinksToPeopleOutOfOffice(): void
    {
        $this->assertSame(
            [['raw_text' => 'Delegate Davis', 'from' => 384, 'to' => 500]],
            $this->summarize($this->repairer(everyLink: true)->inspect(5136))
        );
    }

    public function testEveryLinkLooksAtEveryVideoWithASpeakerLinked(): void
    {
        $this->inOfficeCases();

        $this->assertSame([100, 700, 5136, 5167, 14916, 18584, 18842], $this->repairer(everyLink: true)->candidates(0, 10));
        // Without it, only those linking someone out of office.
        $this->assertSame([5136, 5167], $this->repairer()->candidates(0, 10));
    }

    private function repairer(bool $everyLink = false): SpeakerLinkRepairer
    {
        return new SpeakerLinkRepairer($this->pdo, new LegislatorDirectory($this->pdo), $everyLink);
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
