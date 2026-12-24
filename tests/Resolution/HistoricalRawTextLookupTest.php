<?php

namespace RichmondSunlight\VideoProcessor\Tests\Resolution;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Resolution\HistoricalRawTextLookup;
use RichmondSunlight\VideoProcessor\Tests\Support\LegislatureFixture as L;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;

class HistoricalRawTextLookupTest extends TestCase
{
    private PDO $pdo;
    private HistoricalRawTextLookup $lookup;

    protected function setUp(): void
    {
        $this->pdo = TestDatabaseFactory::create();
        L::install($this->pdo);
        $this->lookup = new HistoricalRawTextLookup($this->pdo);
    }

    // --- consensus logic ---

    public function testReturnsNullWhenNoHistory(): void
    {
        $this->assertNull($this->lookup->lookup('Senator Surovell', 'legislator', '2025-12-05'));
    }

    public function testReturnsNullWhenBelowMinimumOccurrences(): void
    {
        $this->insertHistoricalMatch('Senator Surovell', 'legislator', L::SCOTT_SUROVELL, 2);
        $this->assertNull($this->lookup->lookup('Senator Surovell', 'legislator', '2025-12-05'));
    }

    public function testReturnsNullWhenHistoryIsAmbiguous(): void
    {
        $this->insertHistoricalMatch('SUROVELL STUART', 'legislator', L::SCOTT_SUROVELL, 3);
        $this->insertHistoricalMatch('SUROVELL STUART', 'legislator', L::RICHARD_STUART, 3);
        $this->assertNull($this->lookup->lookup('SUROVELL STUART', 'legislator', '2025-12-05'));
    }

    public function testReturnsClearLegislatorConsensus(): void
    {
        $this->insertHistoricalMatch('Senator Surovell', 'legislator', L::SCOTT_SUROVELL, 4);
        $result = $this->lookup->lookup('Senator Surovell', 'legislator', '2025-12-05');
        $this->assertSame(L::SCOTT_SUROVELL, $result['id']);
        $this->assertSame(65.0, $result['confidence']);
    }

    public function testMajorityAbove80PercentPasses(): void
    {
        $this->insertHistoricalMatch('SENATOR SUROVEL', 'legislator', L::SCOTT_SUROVELL, 9);
        $this->insertHistoricalMatch('SENATOR SUROVEL', 'legislator', L::RICHARD_STUART, 1);
        $this->assertSame(L::SCOTT_SUROVELL, $this->lookup->lookup('SENATOR SUROVEL', 'legislator', '2025-12-05')['id']);
    }

    public function testMajorityAt80PercentPasses(): void
    {
        $this->insertHistoricalMatch('SENATOR SUROVEL', 'legislator', L::SCOTT_SUROVELL, 4);
        $this->insertHistoricalMatch('SENATOR SUROVEL', 'legislator', L::RICHARD_STUART, 1);
        $this->assertSame(L::SCOTT_SUROVELL, $this->lookup->lookup('SENATOR SUROVEL', 'legislator', '2025-12-05')['id']);
    }

    // --- only what's possible on the video's date ---

    public function testReturnsNullWhenTheLegislatorWasOutOfOffice(): void
    {
        $this->insertHistoricalMatch('Delegate Davis', 'legislator', L::GLENN_DAVIS, 5);
        $this->assertNull($this->lookup->lookup('Delegate Davis', 'legislator', '2025-12-05'));
    }

    public function testCountsOnlyLegislatorsInOffice(): void
    {
        // Years of "Delegate Davis" meaning Glenn Davis don't outvote the Davis now in office.
        $this->insertHistoricalMatch('Delegate Davis', 'legislator', L::GLENN_DAVIS, 20);
        $this->insertHistoricalMatch('Delegate Davis', 'legislator', L::WILL_DAVIS, 3);
        $this->assertSame(L::WILL_DAVIS, $this->lookup->lookup('Delegate Davis', 'legislator', '2025-12-05')['id']);
    }

    public function testNeverMatchesTextThatIsNotAName(): void
    {
        // "HAC Analyst" was linked to Del. McQuinn 450 times; that history must not relink it.
        $this->insertHistoricalMatch('HAC Analyst', 'legislator', L::SCOTT_SUROVELL, 450);
        $this->assertNull($this->lookup->lookup('HAC Analyst', 'legislator', '2025-12-05'));
    }

    public function testNeverMatchesSomeoneTheTextDoesNotNameAtAll(): void
    {
        // Committee staff ("Paules", "Troy Hatcher") on the House microphone label were linked to
        // Wren Williams and Vivian Watts, and the history then linked every new one the same way.
        $this->insertHistoricalMatch('Paules', 'legislator', L::SCOTT_SUROVELL, 120);
        $this->assertNull($this->lookup->lookup('Paules', 'legislator', '2025-12-05'));
    }

    public function testStillMatchesAnOcrMisreadingOfTheSurname(): void
    {
        $this->insertHistoricalMatch('Senator Sur0veII (D) Fairfax', 'legislator', L::SCOTT_SUROVELL, 5);
        $this->assertSame(
            L::SCOTT_SUROVELL,
            $this->lookup->lookup('Senator Sur0veII (D) Fairfax', 'legislator', '2025-12-05')['id']
        );
    }

    public function testMatchesAnAlternateNameOfTheirs(): void
    {
        $this->insertHistoricalMatch('Del. Emily M. Brewer', 'legislator', L::EMILY_JORDAN, 5);
        $this->assertSame(L::EMILY_JORDAN, $this->lookup->lookup('Del. Emily M. Brewer', 'legislator', '2023-02-01')['id']);
    }

    public function testReadsWordsRunTogetherAtAPeriodOrHyphen(): void
    {
        $this->insertHistoricalMatch('SCOTTA.SUROVELL', 'legislator', L::SCOTT_SUROVELL, 5);
        $this->assertSame(L::SCOTT_SUROVELL, $this->lookup->lookup('SCOTTA.SUROVELL', 'legislator', '2025-12-05')['id']);
        $this->insertHistoricalMatch('Richard-Stuart', 'legislator', L::RICHARD_STUART, 5);
        $this->assertSame(L::RICHARD_STUART, $this->lookup->lookup('Richard-Stuart', 'legislator', '2025-12-05')['id']);
    }

    public function testOnlyThoseTheTextNamesCountTowardTheConsensus(): void
    {
        // Stray links to someone else entirely don't outvote the one the text names.
        $this->insertHistoricalMatch('STUART ee', 'legislator', L::RICHARD_STUART, 3);
        $this->insertHistoricalMatch('STUART ee', 'legislator', L::SCOTT_SUROVELL, 2);
        $this->assertSame(L::RICHARD_STUART, $this->lookup->lookup('STUART ee', 'legislator', '2025-12-05')['id']);
    }

    /** A calendar heading's past links must not link it again. */
    public function testNeverMatchesABillHeading(): void
    {
        $this->insertHistoricalMatch('ATE BULLS 0', 'bill', L::HB277_2026, 20);
        $this->assertNull($this->lookup->lookup('ATE BULLS 0', 'bill', '2026-02-02'));
    }

    public function testReturnsClearBillConsensus(): void
    {
        $this->insertHistoricalMatch('H8 277', 'bill', L::HB277_2026, 3);
        $result = $this->lookup->lookup('H8 277', 'bill', '2026-02-02');
        $this->assertSame(L::HB277_2026, $result['id']);
        $this->assertSame('hb277', $result['number']);
        $this->assertSame(65.0, $result['confidence']);
    }

    public function testReturnsNullWhenTheBillIsOutOfPlay(): void
    {
        // The reconvened sessions' bills were matched to 2019's.
        $this->insertHistoricalMatch('HB277', 'bill', L::HB277_2019, 7);
        $this->assertNull($this->lookup->lookup('HB277', 'bill', '2026-04-22'));
    }

    public function testCountsOnlyBillsInPlay(): void
    {
        $this->insertHistoricalMatch('HB277', 'bill', L::HB277_2019, 7000);
        $this->insertHistoricalMatch('HB277', 'bill', L::HB277_2026, 3);
        $this->assertSame(L::HB277_2026, $this->lookup->lookup('HB277', 'bill', '2026-04-22')['id']);
    }

    public function testReturnsNullWithoutTheVideosDate(): void
    {
        $this->insertHistoricalMatch('Senator Surovell', 'legislator', L::SCOTT_SUROVELL, 5);
        $this->assertNull($this->lookup->lookup('Senator Surovell', 'legislator', null));
    }

    // --- helper ---

    private function insertHistoricalMatch(string $rawText, string $type, int $linkedId, int $count): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO video_index (file_id, time, screenshot, raw_text, type, linked_id, ignored, date_created)
             VALUES (1, "00:01:00", "00060", :raw_text, :type, :linked_id, "n", "2025-01-01 00:00:00")'
        );
        for ($i = 0; $i < $count; $i++) {
            $stmt->execute([':raw_text' => $rawText, ':type' => $type, ':linked_id' => $linkedId]);
        }
    }
}
