<?php

namespace RichmondSunlight\VideoProcessor\Tests\Transcripts;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;
use RichmondSunlight\VideoProcessor\Transcripts\OpenAIBudget;
use RichmondSunlight\VideoProcessor\Transcripts\OpenAIBudgetReached;

class OpenAIBudgetTest extends TestCase
{
    private function database(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        TestDatabaseFactory::addPipelineTables($pdo);
        return $pdo;
    }

    public function testCountsOnlyThisMonthsAudio(): void
    {
        $budget = new OpenAIBudget($this->database(), 1.0);
        $december = gmmktime(12, 0, 0, 12, 15, 2026);

        $budget->record(3600, gmmktime(23, 59, 59, 11, 30, 2026));
        $budget->record(600, gmmktime(0, 0, 0, 12, 1, 2026));
        $budget->record(1200, $december);

        // 30 minutes at $0.006 a minute.
        $this->assertEqualsWithDelta(0.18, $budget->spentThisMonth($december), 0.0001);
        $this->assertFalse($budget->reached($december));
    }

    public function testReachedOnceTheBudgetIsSpent(): void
    {
        $budget = new OpenAIBudget($this->database(), 0.36);
        $now = gmmktime(12, 0, 0, 12, 15, 2026);

        $budget->record(3599, $now);
        $this->assertFalse($budget->reached($now));
        $budget->record(1, $now);
        $this->assertTrue($budget->reached($now));
        // A new month starts afresh.
        $this->assertFalse($budget->reached(gmmktime(0, 0, 0, 1, 1, 2027)));
    }

    public function testAConnectionFactoryIsCalledForEachQuery(): void
    {
        $pdo = $this->database();
        $calls = 0;
        $budget = new OpenAIBudget(static function () use ($pdo, &$calls): PDO {
            $calls++;
            return $pdo;
        }, 1.0);

        $budget->record(60);
        $budget->spentThisMonth();

        $this->assertSame(2, $calls);
    }

    /** Before the table exists, nothing is held back and nothing fails. */
    public function testWithoutTheTableNothingIsSpentAndRecordingDoesNotFail(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $budget = new OpenAIBudget($pdo, 1.0);
        $log = ini_set('error_log', '/dev/null');

        try {
            $budget->record(60);
            $this->assertSame(0.0, $budget->spentThisMonth());
            $this->assertFalse($budget->reached());
        } finally {
            ini_set('error_log', (string) $log);
        }
    }

    public function testNextMonthIsTheFirstAtMidnightUtc(): void
    {
        $this->assertSame(gmmktime(0, 0, 0, 1, 1, 2027), OpenAIBudget::nextMonth(gmmktime(18, 0, 0, 12, 23, 2026)));
    }

    public function testReachedWaitsUntilNextMonthWithoutStoppingOtherJobs(): void
    {
        $now = gmmktime(0, 0, 0, 12, 31, 2026);
        $e = new OpenAIBudgetReached(20.5, 20.0, $now);

        $this->assertSame(86400, $e->retrySeconds);
        $this->assertFalse($e->everyJobWaits);
        $this->assertStringContainsString('$20.50 of $20.00', $e->getMessage());
    }
}
