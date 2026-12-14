<?php

namespace RichmondSunlight\VideoProcessor\Tests\Resolution;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Resolution\BillResolver;
use RichmondSunlight\VideoProcessor\Tests\Support\LegislatureFixture as L;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;

class BillResolverTest extends TestCase
{
    private PDO $pdo;
    private BillResolver $resolver;

    protected function setUp(): void
    {
        $this->pdo = TestDatabaseFactory::create();
        L::install($this->pdo);
        $this->resolver = new BillResolver($this->pdo);
    }

    public function testDistinguishesABillFromAJointResolution(): void
    {
        // HB 1138 was matched to HJ 1138 1,220 times: only the digits were compared.
        $this->assertSame(L::HB1138_2026, $this->id('HB 1138', '2026-02-02'));
        $this->assertSame(L::HJ1138_2026, $this->id('HJR 1138', '2026-02-02'));
        $this->assertSame(L::HJ1138_2026, $this->id('HJ1138', '2026-02-02'));
    }

    public function testDoesNotMatchAResolutionThatDoesNotExist(): void
    {
        // SB 142 exists; SR 142 doesn't, and is not SB 142.
        $this->assertSame(L::SB142_2026, $this->id('SB 142', '2026-02-02'));
        $this->assertNull($this->id('SR 142', '2026-02-02'));
    }

    public function testMatchesThisYearsBillAtTheReconvenedSession(): void
    {
        $this->assertSame(L::HB277_2026, $this->id('H.B. 277', '2026-04-22'));
    }

    public function testMatchesNothingWhenTwoBillsAreEquallyLikely(): void
    {
        $this->assertNull($this->id('HB 5', '2025-12-05'));
    }

    public function testMatchesNothingWithoutTheVideosDate(): void
    {
        $this->assertNull($this->resolver->resolve('HB 277', []));
    }

    public function testTemporalConsensusAcceptsABillInPlay(): void
    {
        $this->surround(L::HB277_2026);
        $this->assertSame(L::HB277_2026, $this->id('HB 9999', '2026-04-22', 1));
    }

    public function testTemporalConsensusRejectsABillOutOfPlay(): void
    {
        $this->surround(L::HB277_2019);
        $this->assertNull($this->id('HB 9999', '2026-04-22', 1));
    }

    public function testTemporalConsensusRejectsAnotherTypeOfBill(): void
    {
        $this->surround(L::HJ1138_2026);
        $this->assertNull($this->id('HB 9999', '2026-04-22', 1));
    }

    public function testTemporalConsensusIgnoresSpeakers(): void
    {
        // Speakers' linked_ids are people.ids; one that happens to equal a bill's id is no vote.
        $this->surround(L::HB277_2026, 'legislator');
        $this->assertNull($this->id('HB 9999', '2026-04-22', 1));
    }

    private function id(string $raw, string $date, ?int $fileId = null): ?int
    {
        $context = ['date' => $date];
        if ($fileId !== null) {
            $context += ['file_id' => $fileId, 'screenshot' => '00000100'];
        }
        $result = $this->resolver->resolve($raw, $context);
        return $result === null ? null : (int) $result['id'];
    }

    /**
     * Frames around screenshot 100 of file 1 already linked to this bill (or person).
     */
    private function surround(int $linkedId, string $type = 'bill'): void
    {
        foreach ([95, 96, 97, 98, 99, 101, 102] as $shot) {
            $this->pdo->prepare("INSERT INTO video_index (file_id, time, screenshot, raw_text, type, linked_id, ignored, date_created)
                VALUES (1, '00:01:00', ?, 'chyron', ?, ?, 'n', '2026-01-01')")
                ->execute([sprintf('%08d', $shot), $type, $linkedId]);
        }
    }
}
