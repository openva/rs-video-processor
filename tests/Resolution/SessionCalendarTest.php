<?php

namespace RichmondSunlight\VideoProcessor\Tests\Resolution;

use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Resolution\SessionCalendar;
use RichmondSunlight\VideoProcessor\Tests\Support\LegislatureFixture as L;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;

class SessionCalendarTest extends TestCase
{
    private SessionCalendar $calendar;

    protected function setUp(): void
    {
        $pdo = TestDatabaseFactory::create();
        L::install($pdo);
        $this->calendar = new SessionCalendar($pdo);
    }

    public function testFindsTheBillOfTheSessionUnderway(): void
    {
        $this->assertSame(L::HB277_2026, $this->calendar->findBill('2026-02-02', 'hb277'));
        $this->assertSame(L::HB277_2025, $this->calendar->findBill('2025-02-02', 'hb277'));
    }

    public function testFindsThisYearsBillsAtTheReconvenedSession(): void
    {
        // Reconvened sessions fall after the session's end; they were left unresolved,
        // and some were matched to 2019's bills.
        $this->assertSame(L::HB277_2026, $this->calendar->findBill('2026-04-22', 'hb277'));
        $this->assertSame(L::HB277_2025, $this->calendar->findBill('2025-04-02', 'hb277'));
    }

    public function testFindsTheLastSessionsBillsBetweenSessions(): void
    {
        $this->assertSame(L::HB5_2025, $this->calendar->findBill('2025-09-15', 'hb5'));
    }

    public function testFindsABillPrefiledForTheNextSession(): void
    {
        $this->assertSame(L::HB10_2026, $this->calendar->findBill('2025-12-05', 'hb10'));
    }

    public function testDoesNotFindABillBeforeItWasIntroduced(): void
    {
        $this->assertNull($this->calendar->findBill('2025-12-05', 'hb20'));
        $this->assertSame(L::HB20_2026, $this->calendar->findBill('2025-12-21', 'hb20'));
    }

    public function testFindsNothingWhenTwoSessionsBillsAreEquallyLikely(): void
    {
        // In December, HB 5 could be last session's or a prefiled one.
        $this->assertNull($this->calendar->findBill('2025-12-05', 'hb5'));
    }

    public function testPrefersTheSpecialSessionUnderway(): void
    {
        $this->assertSame(L::HB1_SPECIAL_2020, $this->calendar->findBill('2020-08-20', 'hb1'));
        $this->assertSame(L::HB5001_SPECIAL_2020, $this->calendar->findBill('2020-08-20', 'hb5001'));
    }

    public function testDoesNotPreferASpecialSessionThatHasNoEndDate(): void
    {
        // The 2026 special session is open: September 2026 may be interim work on 2026's bills.
        $this->assertNull($this->calendar->findBill('2026-09-15', 'hb1'));
        $this->assertSame(L::HB2_2026, $this->calendar->findBill('2026-09-15', 'hb2'));
    }

    public function testFindsTheBillsOfASessionJustEnded(): void
    {
        // 2012's regular session has suffix 1, its special session suffix 2: neither looks
        // "regular", so the session just ended must count whatever its suffix.
        $this->assertSame(L::HB1301_2012, $this->calendar->findBill('2012-03-02', 'hb1301'));
        $this->assertSame(L::HB1301_SPECIAL_2012, $this->calendar->findBill('2012-04-01', 'hb1301'));
        $this->assertSame(L::HB1301_SPECIAL_2012, $this->calendar->findBill('2012-05-14', 'hb1301'));
    }

    public function testFindsTheLatestRegularSessionsBillsAfterASpecialSession(): void
    {
        // After 2020's special session, a bill only its regular session had is still found.
        $this->assertSame(L::HB2_2020, $this->calendar->findBill('2020-12-01', 'hb2'));
        // One both had is the special session's, the more recent.
        $this->assertSame(L::HB1_SPECIAL_2020, $this->calendar->findBill('2020-12-01', 'hb1'));
    }

    public function testDistinguishesBillsFromResolutions(): void
    {
        $this->assertSame(L::HB1138_2026, $this->calendar->findBill('2026-02-02', 'hb1138'));
        $this->assertSame(L::HJ1138_2026, $this->calendar->findBill('2026-02-02', 'hj1138'));
        $this->assertNull($this->calendar->findBill('2026-02-02', 'sr142'));
    }

    public function testDoesNotFindBillsOfLongPastSessions(): void
    {
        $this->assertNull($this->calendar->findBill('2026-04-22', 'hj614'));
    }

    public function testSaysWhetherABillCanAppearOnADate(): void
    {
        $this->assertTrue($this->calendar->isInPlay(L::HB277_2026, '2026-04-22'));
        $this->assertFalse($this->calendar->isInPlay(L::HB277_2019, '2026-04-22'));
        $this->assertFalse($this->calendar->isInPlay(L::HB20_2026, '2025-12-05'));
        $this->assertTrue($this->calendar->isInPlay(L::HB20_2026, '2025-12-21'));
        // Equally likely is still possible: only findBill() must choose.
        $this->assertTrue($this->calendar->isInPlay(L::HB5_2025, '2025-12-05'));
        $this->assertTrue($this->calendar->isInPlay(L::HB5_2026, '2025-12-05'));
        $this->assertFalse($this->calendar->isInPlay(9999, '2025-12-05'));
    }
}
