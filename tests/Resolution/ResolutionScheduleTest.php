<?php

namespace RichmondSunlight\VideoProcessor\Tests\Resolution;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Resolution\ResolutionSchedule;

class ResolutionScheduleTest extends TestCase
{
    private function schedule(float $roll): ResolutionSchedule
    {
        return new ResolutionSchedule(new DateTimeImmutable('2026-12-24 12:00:00'), fn() => $roll);
    }

    public function testARecentVideoIsAlwaysTried(): void
    {
        $this->assertTrue($this->schedule(0.99)->isDue('2026-12-01', '2026-12-01 10:00:00'));
    }

    /**
     * Bill detection was run again on January–March 2026 videos in December 2026: their rows
     * were new, but the videos 300 days old, so each pass tried each video one time in ten.
     */
    public function testAnOldVideoWithNewEntriesIsAlwaysTried(): void
    {
        $this->assertTrue($this->schedule(0.99)->isDue('2026-02-04', '2026-12-22 12:18:09'));
    }

    public function testAnOldVideoWithOldEntriesIsTriedNowAndThen(): void
    {
        // 300 days old: tried when the roll comes under 30/300.
        $this->assertTrue($this->schedule(0.09)->isDue('2026-02-27', '2026-03-01 00:00:00'));
        $this->assertFalse($this->schedule(0.11)->isDue('2026-02-27', '2026-03-01 00:00:00'));
    }

    public function testEntriesSevenDaysOldCountAsNew(): void
    {
        $this->assertTrue($this->schedule(0.99)->isDue('2020-01-01', '2026-12-17 09:00:00'));
        $this->assertFalse($this->schedule(0.99)->isDue('2020-01-01', '2026-12-16 23:59:59'));
    }

    public function testEntriesOfUnknownAgeGoByTheVideo(): void
    {
        $this->assertFalse($this->schedule(0.99)->isDue('2020-01-01', null));
        $this->assertTrue($this->schedule(0.99)->isDue('2026-12-20', null));
    }

    public function testAVideoOfUnknownDateWaitsForNewEntries(): void
    {
        $this->assertFalse($this->schedule(0.0)->isDue(null, '2025-01-01 00:00:00'));
        $this->assertTrue($this->schedule(0.99)->isDue(null, '2026-12-23 00:00:00'));
        $this->assertFalse($this->schedule(0.99)->isDue(null, '2026-12-10 00:00:00'));
    }
}
