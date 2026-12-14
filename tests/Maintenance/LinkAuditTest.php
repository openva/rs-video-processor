<?php

namespace RichmondSunlight\VideoProcessor\Tests\Maintenance;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Maintenance\LinkAudit;
use RichmondSunlight\VideoProcessor\Tests\Support\LegislatureFixture as L;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;

/**
 * Each check, on the kinds of link found wrong in production in December 2026.
 */
class LinkAuditTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = TestDatabaseFactory::create();
        L::install($this->pdo);
        // A reconvened session, and a December interim meeting.
        $this->pdo->exec("INSERT INTO files (id, chamber, date) VALUES (18758, 'house', '2026-04-22')");
        $this->pdo->exec("INSERT INTO files (id, chamber, date) VALUES (5136, 'house', '2025-12-05')");
    }

    public function testFindsNothingWrongWithGoodLinks(): void
    {
        $this->index(18758, 'HB 277', 'bill', L::HB277_2026);
        $this->index(18758, 'HB1138', 'bill', L::HB1138_2026);
        $this->index(18758, 'HJR 1138', 'bill', L::HJ1138_2026);
        $this->index(18758, 'Senator Stuart (R) Stafford', 'legislator', L::RICHARD_STUART);
        $this->index(5136, 'Delegate Davis', 'legislator', L::WILL_DAVIS);
        $this->index(5136, 'HB 10', 'bill', L::HB10_2026);

        $this->assertSame([], $this->audit(18758));
        $this->assertSame([], $this->audit(5136));
    }

    public function testFindsASpeakerOutOfOffice(): void
    {
        $this->index(5136, 'Delegate Davis', 'legislator', L::GLENN_DAVIS);
        $this->assertSame([['speaker_out_of_office', 'Delegate Davis']], $this->audit(5136));
    }

    public function testFindsASpeakerThatIsNotAName(): void
    {
        $this->index(5136, 'HAC Analyst', 'legislator', L::WILL_DAVIS);
        $this->index(5136, 'Public Testimony', 'legislator', L::WILL_DAVIS);
        $this->assertSame(
            [['speaker_not_a_name', 'HAC Analyst'], ['speaker_not_a_name', 'Public Testimony']],
            $this->audit(5136)
        );
    }

    public function testFindsABillOfAnotherSession(): void
    {
        $this->index(18758, 'HB 277', 'bill', L::HB277_2019);
        $this->assertSame([['bill_out_of_play', 'HB 277']], $this->audit(18758));
    }

    public function testFindsABillShownBeforeItWasIntroduced(): void
    {
        $this->index(5136, 'HB 20', 'bill', L::HB20_2026);
        $this->assertSame([['bill_out_of_play', 'HB 20']], $this->audit(5136));
    }

    public function testFindsABillOfAnotherType(): void
    {
        $this->index(18758, 'HB1138', 'bill', L::HJ1138_2026);
        $this->assertSame([['bill_wrong_type', 'HB1138']], $this->audit(18758));
    }

    /** A calendar heading in the bill's place ("SENATE BILLS ON ..."), linked to a bill. */
    public function testFindsABillLinkedFromAHeading(): void
    {
        $this->index(18758, 'ATE BULLS 0', 'bill', L::HB277_2026);
        $this->assertSame([['bill_not_a_bill', 'ATE BULLS 0']], $this->audit(18758));
    }

    /** Banners, rooms and committee names in the name plate's place. */
    public function testFindsASpeakerLinkedFromABanner(): void
    {
        $this->index(5136, 'SENATE OF VIRGINIA A', 'legislator', L::WILL_DAVIS);
        $this->index(5136, 'A EE', 'legislator', L::WILL_DAVIS);
        $this->assertSame(
            [['speaker_not_a_name', 'SENATE OF VIRGINIA A'], ['speaker_not_a_name', 'A EE']],
            $this->audit(5136)
        );
    }

    public function testIgnoresRowsNotLinkedOrIgnored(): void
    {
        $this->index(18758, 'HB 277', 'bill', null);
        $this->index(18758, 'HB 277', 'bill', L::HB277_2019, 'y');
        $this->assertSame([], $this->audit(18758));
    }

    public function testListsVideosToCheck(): void
    {
        $this->pdo->exec("INSERT INTO files (id, chamber, date) VALUES (100, 'house', '2026-02-02')");
        $this->index(100, 'HB 277', 'bill', L::HB277_2026);
        $this->index(5136, 'Delegate Davis', 'legislator', L::WILL_DAVIS);
        $this->index(18758, 'HB 277', 'bill', null);

        $audit = new LinkAudit($this->pdo);
        $this->assertSame([100, 5136], $audit->videos(0, 10));
        $this->assertSame([5136], $audit->videos(100, 10));
        $this->assertSame([100], $audit->videos(0, 10, '2026-01-01'));
    }

    /**
     * @return list<array{0:string, 1:string}> each finding's check and text
     */
    private function audit(int $fileId): array
    {
        return array_map(
            fn($finding) => [$finding['check'], $finding['raw_text']],
            (new LinkAudit($this->pdo))->findings($fileId)
        );
    }

    private function index(int $fileId, string $raw, string $type, ?int $linkedId, string $ignored = 'n'): void
    {
        $this->pdo->prepare("INSERT INTO video_index (file_id, time, screenshot, raw_text, type, linked_id, ignored, date_created)
            VALUES (?, '00:01:00', '00000060', ?, ?, ?, ?, '2026-01-01')")
            ->execute([$fileId, $raw, $type, $linkedId, $ignored]);
    }
}
