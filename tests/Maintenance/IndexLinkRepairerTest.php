<?php

namespace RichmondSunlight\VideoProcessor\Tests\Maintenance;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Maintenance\IndexLinkRepairer;
use RichmondSunlight\VideoProcessor\Maintenance\LinkAudit;
use RichmondSunlight\VideoProcessor\Resolution\RawTextResolver;
use RichmondSunlight\VideoProcessor\Tests\Support\LegislatureFixture as L;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;

class IndexLinkRepairerTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = TestDatabaseFactory::create();
        L::install($this->pdo);
        // A reconvened session, matched to 2019's bills and to resolutions for bills.
        $this->pdo->exec("INSERT INTO files (id, chamber, date) VALUES (18758, 'house', '2026-04-22')");
        $this->index(18758, 1, 'HB 277', 'bill', L::HB277_2019);
        $this->index(18758, 2, 'HB1138', 'bill', L::HJ1138_2026);
        $this->index(18758, 3, 'HB 2', 'bill', null);
        $this->index(18758, 4, 'HAC Analyst', 'legislator', L::RICHARD_STUART);
        $this->index(18758, 5, 'Senator Stuart', 'legislator', L::RICHARD_STUART);
        // A December interim meeting with a speaker out of office.
        $this->pdo->exec("INSERT INTO files (id, chamber, date) VALUES (5136, 'house', '2025-12-05')");
        $this->index(5136, 1, 'Delegate Davis', 'legislator', L::GLENN_DAVIS);
    }

    public function testInspectingChangesNothing(): void
    {
        $findings = $this->repairer()->inspect(18758);

        $this->assertSame(['bill_out_of_play', 'bill_wrong_type', 'speaker_not_a_name'], array_column($findings, 'check'));
        $this->assertSame(L::HB277_2019, $this->linkedId(18758, 'HB 277'));
    }

    public function testRelinksWhatTheVideoCanShow(): void
    {
        $this->repairer()->repair(18758);

        $this->assertSame(L::HB277_2026, $this->linkedId(18758, 'HB 277'));
        $this->assertSame(L::HB1138_2026, $this->linkedId(18758, 'HB1138'));
        $this->assertNull($this->linkedId(18758, 'HAC Analyst'));
    }

    public function testRelinksASpeakerToWhoeverWasInOffice(): void
    {
        $this->repairer()->repair(5136);

        $this->assertSame(L::WILL_DAVIS, $this->linkedId(5136, 'Delegate Davis'));
    }

    public function testLeavesNothingForTheAuditToFind(): void
    {
        $this->repairer()->repair(18758);
        $this->repairer()->repair(5136);

        $audit = new LinkAudit($this->pdo);
        $this->assertSame([], $audit->findings(18758));
        $this->assertSame([], $audit->findings(5136));
    }

    public function testLeavesGoodLinksAlone(): void
    {
        $this->repairer()->repair(18758);

        $this->assertSame(L::RICHARD_STUART, $this->linkedId(18758, 'Senator Stuart'));
    }

    public function testResolvesRowsNeverLinked(): void
    {
        // Videos between sessions were never resolved: their date was in no session.
        $this->assertSame([18758], $this->repairer()->unresolvedVideos(0, 10));

        $this->repairer()->resolve(18758);

        $this->assertSame(L::HB2_2026, $this->linkedId(18758, 'HB 2'));
    }

    private function repairer(): IndexLinkRepairer
    {
        return new IndexLinkRepairer($this->pdo, new LinkAudit($this->pdo), new RawTextResolver($this->pdo));
    }

    private function index(int $fileId, int $second, string $raw, string $type, ?int $linkedId): void
    {
        $this->pdo->prepare("INSERT INTO video_index (file_id, time, screenshot, raw_text, type, linked_id, ignored, date_created)
            VALUES (?, ?, ?, ?, ?, ?, 'n', '2026-01-01')")
            ->execute([$fileId, sprintf('00:00:%02d', $second), sprintf('%08d', $second * 100), $raw, $type, $linkedId]);
    }

    private function linkedId(int $fileId, string $raw): ?int
    {
        $stmt = $this->pdo->prepare('SELECT linked_id FROM video_index WHERE file_id = ? AND raw_text = ?');
        $stmt->execute([$fileId, $raw]);
        $id = $stmt->fetchColumn();
        return $id === null || $id === false ? null : (int) $id;
    }
}
