<?php

namespace RichmondSunlight\VideoProcessor\Tests\Maintenance;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Maintenance\IndexReport;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;

class IndexReportTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = TestDatabaseFactory::create();
    }

    public function testFindsTimesPastTheEndOfTheVideo(): void
    {
        $this->pdo->exec("INSERT INTO files (id, chamber, date, length) VALUES (1, 'house', '2026-02-02', '01:00:00')");
        $this->pdo->exec("INSERT INTO files (id, chamber, date, length) VALUES (2, 'house', '2026-02-03', '02:00:00')");
        // Length unknown: nothing to compare with.
        $this->pdo->exec("INSERT INTO files (id, chamber, date, length) VALUES (3, 'house', '2026-02-04', NULL)");
        $this->index(1, '00:59:59');
        $this->index(1, '01:00:01');
        $this->index(1, '08:57:57');
        $this->index(2, '01:30:00');
        $this->index(3, '09:00:00');
        $this->index(1, '09:00:00', 'y');
        $this->pdo->exec("INSERT INTO video_transcript (file_id, text, time_start, time_end) VALUES (2, 'x', '02:00:01.00', '02:00:05.00')");

        $report = (new IndexReport($this->pdo))->timesPastEnd();

        $this->assertSame(['index_rows' => 2, 'index_videos' => 1, 'transcript_rows' => 1, 'transcript_videos' => 1], $report['counts']);
        $this->assertSame([1, 2], $report['videos']);
    }

    public function testReportsCoverageByMonth(): void
    {
        $this->pdo->exec("INSERT INTO files (id, chamber, committee_id, date, webvtt) VALUES (1, 'senate', NULL, '2026-02-02', 'WEBVTT')");
        $this->pdo->exec("INSERT INTO files (id, chamber, committee_id, date, webvtt) VALUES (2, 'senate', NULL, '2026-02-03', NULL)");
        $this->pdo->exec("INSERT INTO files (id, chamber, committee_id, date, webvtt) VALUES (3, 'senate', 7, '2026-02-04', 'WEBVTT')");
        $this->pdo->exec("INSERT INTO files (id, chamber, committee_id, date, webvtt) VALUES (4, 'house', NULL, '2025-12-01', 'WEBVTT')");
        $this->index(1, '00:01:00', 'n', 'bill', 42);
        $this->index(1, '00:02:00', 'n', 'legislator', 7);
        $this->index(2, '00:01:00', 'n', 'bill', null);
        $this->index(3, '00:01:00', 'n', 'legislator', 7);

        $rows = (new IndexReport($this->pdo))->coverage('2026-01-01');

        $this->assertSame([
            ['month' => '2026-02', 'chamber' => 'senate', 'kind' => 'committee', 'videos' => 1, 'bills' => 0, 'speakers' => 100, 'transcripts' => 100],
            ['month' => '2026-02', 'chamber' => 'senate', 'kind' => 'no committee', 'videos' => 2, 'bills' => 50, 'speakers' => 50, 'transcripts' => 50],
        ], $rows);
    }

    private function index(int $fileId, string $time, string $ignored = 'n', string $type = 'bill', ?int $linkedId = 1): void
    {
        $this->pdo->prepare("INSERT INTO video_index (file_id, time, screenshot, raw_text, type, linked_id, ignored, date_created)
            VALUES (?, ?, '00000001', 'x', ?, ?, ?, '2026-01-01')")
            ->execute([$fileId, $time, $type, $linkedId, $ignored]);
    }
}
