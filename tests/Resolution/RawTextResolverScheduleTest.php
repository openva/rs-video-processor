<?php

namespace RichmondSunlight\VideoProcessor\Tests\Resolution;

use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Resolution\BillResolver;
use RichmondSunlight\VideoProcessor\Resolution\HistoricalRawTextLookup;
use RichmondSunlight\VideoProcessor\Resolution\LegislatorResolver;
use RichmondSunlight\VideoProcessor\Resolution\RawTextResolver;
use RichmondSunlight\VideoProcessor\Resolution\ResolutionSchedule;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;

/**
 * resolveAll() tries the videos ResolutionSchedule says are due, on SQLite as on MariaDB.
 */
class RawTextResolverScheduleTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = TestDatabaseFactory::create();
        // An old video whose bills were detected again this week.
        $this->video(1, '2026-02-04', 'HB1396', '2026-12-22 12:18:09');
        // An old video whose entries are as old as it is.
        $this->video(2, '2026-02-05', 'HB1397', '2026-02-06 09:00:00');
        // A recent video.
        $this->video(3, '2026-12-10', 'HB1398', '2026-12-10 15:00:00');
    }

    private function video(int $id, string $date, string $rawText, string $created): void
    {
        $this->pdo->exec("INSERT INTO files (id, chamber, date, date_created, date_modified)
            VALUES ($id, 'house', '$date', '$date', '$date')");
        $this->pdo->exec("INSERT INTO video_index (file_id, time, screenshot, raw_text, type, linked_id, ignored, date_created)
            VALUES ($id, '00:01:00', '00060', '$rawText', 'bill', NULL, 'n', '$created')");
    }

    /**
     * @return list<string> The raw texts the bill resolver was asked about
     */
    private function triedWith(float $roll, ?int $limit = null): array
    {
        $tried = [];
        $bills = $this->createMock(BillResolver::class);
        $bills->method('resolve')->willReturnCallback(function (string $text) use (&$tried) {
            $tried[] = $text;
            return null;
        });
        $history = $this->createMock(HistoricalRawTextLookup::class);
        $history->method('lookup')->willReturn(null);

        $resolver = new RawTextResolver(
            $this->pdo,
            $this->createMock(LegislatorResolver::class),
            $bills,
            null,
            $history,
            new ResolutionSchedule(new DateTimeImmutable('2026-12-24 12:00:00'), fn() => $roll)
        );
        $resolver->resolveAll(false, false, null, $limit);
        sort($tried);
        return $tried;
    }

    public function testTriesOldVideosWithNewEntries(): void
    {
        $this->assertSame(['HB1396', 'HB1398'], $this->triedWith(0.99));
    }

    public function testTriesOldVideosWithOldEntriesWhenTheRollAllows(): void
    {
        $this->assertSame(['HB1396', 'HB1397', 'HB1398'], $this->triedWith(0.0));
    }

    public function testTheLimitCountsOnlyVideosThatAreDue(): void
    {
        // Newest video first, as before; video 2 isn't due, so the second place is video 1's.
        $this->assertSame(['HB1396', 'HB1398'], $this->triedWith(0.99, 2));
    }

    public function testForceTriesEveryVideo(): void
    {
        $tried = [];
        $bills = $this->createMock(BillResolver::class);
        $bills->method('resolve')->willReturnCallback(function (string $text) use (&$tried) {
            $tried[] = $text;
            return null;
        });
        $history = $this->createMock(HistoricalRawTextLookup::class);
        $history->method('lookup')->willReturn(null);
        $resolver = new RawTextResolver(
            $this->pdo,
            $this->createMock(LegislatorResolver::class),
            $bills,
            null,
            $history,
            new ResolutionSchedule(new DateTimeImmutable('2026-12-24 12:00:00'), fn() => 0.99)
        );
        $resolver->resolveAll(true, true);
        sort($tried);
        $this->assertSame(['HB1396', 'HB1397', 'HB1398'], $tried);
    }
}
