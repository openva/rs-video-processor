<?php

namespace RichmondSunlight\VideoProcessor\Tests\Analysis\Voice;

use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Analysis\Voice\EnrollmentTurns;
use RichmondSunlight\VideoProcessor\Analysis\Voice\Officials;

class EnrollmentTurnsTest extends TestCase
{
    private static function row(int $time, ?int $id, string $text, ?string $name = null): array
    {
        return ['time' => $time, 'linked_id' => $id, 'raw_text' => $text, 'name' => $name];
    }

    public function testRepeatedSightingsAreOneTurnEndingAtTheNextPerson(): void
    {
        $rows = [
            self::row(100, 7, 'SENATOR SCOTT A. SUROVELL', 'Surovell, Scott'),
            self::row(104, 7, 'SENATOR SCOTT A. SUROVELL', 'Surovell, Scott'),
            self::row(108, 7, 'SENATOR SCOTT A. SUROVELL', 'Surovell, Scott'),
            self::row(150, 8, 'SENATOR R. CREIGH DEEDS', 'Deeds, Creigh'),
        ];
        $this->assertSame(
            [['person' => 7, 'start' => 100, 'end' => 150], ['person' => 8, 'start' => 150, 'end' => 400]],
            EnrollmentTurns::from($rows, false, 400)
        );
    }

    public function testLinksTheTextCannotNameAreDropped(): void
    {
        $rows = [
            self::row(10, 9, 'Delegate Tran', 'Tran, Kathy'),
            self::row(40, 5, 'Paules', 'Williams, Wren'),
            self::row(90, 6, 'Delegate Price', 'Price, Cia'),
        ];
        $this->assertSame(
            [['person' => 9, 'start' => 10, 'end' => 90], ['person' => 6, 'start' => 90, 'end' => 120]],
            EnrollmentTurns::from($rows, false, 120)
        );
    }

    public function testUnlinkedOfficialChyronIsAnOfficialsTurn(): void
    {
        $rows = [
            self::row(100, 7, 'SENATOR SUROVELL', 'Surovell, Scott'),
            self::row(200, null, 'LIEUTENANT GOVERNOR'),
        ];
        $this->assertSame(
            [['person' => 7, 'start' => 100, 'end' => 200], ['person' => Officials::LIEUTENANT_GOVERNOR, 'start' => 200, 'end' => 260]],
            EnrollmentTurns::from($rows, false, 260)
        );
    }

    public function testOnTheHouseFloorAnUnlinkedListEntryStillEndsATurn(): void
    {
        $rows = [
            self::row(100, 9, 'Del. Kathy K.L. Tran', 'Tran, Kathy'),
            self::row(300, null, 'Del. Somebody New'),
        ];
        $this->assertSame([['person' => 9, 'start' => 100, 'end' => 300]], EnrollmentTurns::from($rows, true, 500));
        $this->assertSame([['person' => 9, 'start' => 100, 'end' => 500]], EnrollmentTurns::from($rows, false, 500));
    }

    public function testALinkFromAnotherNameOfTheirsIsKept(): void
    {
        $row = self::row(10, 435, 'Del. Emily M. Brewer', 'Jordan, Emily')
            + ['alternate_names' => '[{"name": "Brewer, Emily", "date_ended": "2023-04-12"}]'];
        $this->assertSame([['person' => 435, 'start' => 10, 'end' => 60]], EnrollmentTurns::from([$row], false, 60));
    }

    public function testRowsPastTheEndAreDropped(): void
    {
        $rows = [self::row(100, 9, 'Delegate Tran', 'Tran, Kathy'), self::row(700, 6, 'Delegate Price', 'Price, Cia')];
        $this->assertSame([['person' => 9, 'start' => 100, 'end' => 600]], EnrollmentTurns::from($rows, false, 600));
    }

    public function testRowsNeedNotArriveInOrder(): void
    {
        $rows = [self::row(90, 6, 'Delegate Price', 'Price, Cia'), self::row(10, 9, 'Delegate Tran', 'Tran, Kathy')];
        $this->assertSame(
            [['person' => 9, 'start' => 10, 'end' => 90], ['person' => 6, 'start' => 90, 'end' => 100]],
            EnrollmentTurns::from($rows, false, 100)
        );
    }
}
