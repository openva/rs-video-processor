<?php

namespace RichmondSunlight\VideoProcessor\Tests\Maintenance;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Maintenance\CopiedIndexFinder;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;

/**
 * Videos whose bills and speakers were read from another meeting's recording.
 *
 * Modelled on 16726 and 18633 (2026-02-13): a 71-minute committee meeting and
 * a 3-hour-47 floor session carrying its index, the speakers read in separate
 * OCR passes and so up to 2 seconds apart.
 */
class CopiedIndexFinderTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = TestDatabaseFactory::create();
    }

    private function file(int $id, string $date, string $length): void
    {
        $this->pdo->prepare("INSERT INTO files (id, chamber, date, length, type) VALUES (?, 'senate', ?, ?, 'video')")
            ->execute([$id, $date, $length]);
    }

    /** @param list<array{0:int, 1:string, 2:string}> $rows seconds, type, raw_text */
    private function index(int $fileId, array $rows, string $ignored = 'n'): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO video_index (file_id, time, screenshot, raw_text, type, ignored, date_created)
                                     VALUES (?, ?, ?, ?, ?, ?, "2026-03-01 00:00:00")');
        foreach ($rows as [$seconds, $type, $text]) {
            $stmt->execute([$fileId, gmdate('H:i:s', $seconds), sprintf('%08d', $seconds), $text, $type, $ignored]);
        }
    }

    /** A committee meeting's index: bills every 5 s from 2330 s, a speaker every 20 s. */
    private function committeeIndex(int $shift = 0): array
    {
        $rows = [];
        for ($s = 2330; $s <= 4267; $s += 5) {
            $rows[] = [$s, 'bill', 'SB ' . (100 + intdiv($s, 300))];
        }
        for ($s = 60; $s <= 4260; $s += 20) {
            $rows[] = [$s + (($s / 20) % 2 ? $shift : 0), 'legislator', 'SENATOR ' . ['STUART', 'FAVOLA', 'LOCKE'][($s / 20) % 3]];
        }
        return $rows;
    }

    public function testFindsAMeetingCarryingAnotherMeetingsIndex(): void
    {
        $this->file(16726, '2026-02-13', '01:11:16');
        $this->file(18633, '2026-02-13', '03:47:25');
        $this->index(16726, $this->committeeIndex());
        $this->index(18633, $this->committeeIndex(shift: 2));

        $found = (new CopiedIndexFinder($this->pdo))->find();

        $this->assertCount(1, $found);
        $this->assertSame([16726, 18633], $found[0]['files']);
        $this->assertSame('copied', $found[0]['kind']);
        $this->assertGreaterThanOrEqual(0.9, $found[0]['overlap']);
    }

    public function testCallsTheSameLengthTheSameRecordingStoredTwice(): void
    {
        $this->file(1784, '2023-01-16', '00:59:52');
        $this->file(17808, '2023-01-16', '00:59:52');
        $this->index(1784, $this->committeeIndex());
        $this->index(17808, $this->committeeIndex());

        $found = (new CopiedIndexFinder($this->pdo))->find();

        $this->assertSame('duplicate', $found[0]['kind']);
    }

    public function testGroupsEveryMeetingThatSharesOneIndex(): void
    {
        foreach ([14912 => '01:14:11', 14915 => '01:16:06', 14916 => '00:55:14'] as $id => $length) {
            $this->file($id, '2026-02-03', $length);
            $this->index($id, $this->committeeIndex());
        }

        $found = (new CopiedIndexFinder($this->pdo))->find();

        $this->assertCount(1, $found);
        $this->assertSame([14912, 14915, 14916], $found[0]['files']);
    }

    public function testLeavesAloneMeetingsOnOneDayWithDifferentIndexes(): void
    {
        $this->file(1, '2026-02-13', '01:11:16');
        $this->file(2, '2026-02-13', '01:11:16');
        $this->index(1, $this->committeeIndex());
        // Same counts and span, but other bills and speakers.
        $this->index(2, array_map(fn($r) => [$r[0], $r[1], $r[2] . ' X'], $this->committeeIndex()));

        $this->assertSame([], (new CopiedIndexFinder($this->pdo))->find());
    }

    public function testLeavesAloneTheSameIndexOnDifferentDays(): void
    {
        $this->file(1, '2026-02-13', '01:11:16');
        $this->file(2, '2026-02-14', '03:47:25');
        $this->index(1, $this->committeeIndex());
        $this->index(2, $this->committeeIndex());

        $this->assertSame([], (new CopiedIndexFinder($this->pdo))->find());
    }

    public function testIgnoresPlaceholderRowsAndTinyIndexes(): void
    {
        $this->file(1, '2026-02-13', '01:11:16');
        $this->file(2, '2026-02-13', '03:47:25');
        $this->index(1, $this->committeeIndex(), 'y');
        $this->index(2, $this->committeeIndex(), 'y');
        $this->file(3, '2026-02-13', '00:30:00');
        $this->file(4, '2026-02-13', '00:45:00');
        $tiny = [[60, 'legislator', 'SENATOR STUART'], [80, 'legislator', 'SENATOR LOCKE']];
        $this->index(3, $tiny);
        $this->index(4, $tiny);

        $this->assertSame([], (new CopiedIndexFinder($this->pdo))->find());
    }

    public function testLooksOnlyAtVideosSinceADate(): void
    {
        $this->file(16726, '2026-02-13', '01:11:16');
        $this->file(18633, '2026-02-13', '03:47:25');
        $this->index(16726, $this->committeeIndex());
        $this->index(18633, $this->committeeIndex());

        $this->assertSame([], (new CopiedIndexFinder($this->pdo))->find('2026-03-01'));
        $this->assertCount(1, (new CopiedIndexFinder($this->pdo))->find('2026-02-13'));
    }

    public function testListsTheGroupsByDate(): void
    {
        foreach ([[3, '2026-02-13', '01:00:00'], [4, '2026-02-13', '02:00:00'], [5, '2026-02-01', '01:00:00'], [6, '2026-02-01', '02:00:00']] as [$id, $date, $length]) {
            $this->file($id, $date, $length);
            $this->index($id, $this->committeeIndex());
        }

        $found = (new CopiedIndexFinder($this->pdo))->find();

        $this->assertSame(['2026-02-01', '2026-02-13'], array_column($found, 'date'));
    }
}
