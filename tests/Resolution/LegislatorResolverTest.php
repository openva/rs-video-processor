<?php

namespace RichmondSunlight\VideoProcessor\Tests\Resolution;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Resolution\LegislatorResolver;
use RichmondSunlight\VideoProcessor\Tests\Support\LegislatureFixture as L;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;

class LegislatorResolverTest extends TestCase
{
    private PDO $pdo;
    private LegislatorResolver $resolver;

    protected function setUp(): void
    {
        $this->pdo = TestDatabaseFactory::create();
        L::install($this->pdo);
        $this->resolver = new LegislatorResolver($this->pdo);
    }

    public function testMatchesWhoeverWasInOfficeOnTheVideosDate(): void
    {
        $this->assertSame(L::GLENN_DAVIS, $this->id('Delegate Davis', '2020-02-01'));
        $this->assertSame(L::WILL_DAVIS, $this->id('Delegate Davis', '2025-12-05'));
    }

    public function testLeavesOutSomeoneWhoseTermHadEnded(): void
    {
        // Glenn Davis's term ended on 2024-01-10, the day the 2024 session began and Will Davis's
        // term did. Matched by session, he was a candidate all session.
        $this->assertSame(L::WILL_DAVIS, $this->id('Delegate Davis', '2024-01-20'));
    }

    public function testMatchesNoOneWhenTwoMatchEquallyWell(): void
    {
        // Both Davises held office on 2024-01-10, the day one term ended and the other began.
        $this->assertNull($this->id('Delegate Davis', '2024-01-10'));
    }

    public function testMatchesInAVideoBetweenSessions(): void
    {
        // A reconvened session's date is in no session; matched by session, it got no one.
        $this->assertSame(L::RICHARD_STUART, $this->id('Senator Stuart', '2026-04-22'));
    }

    public function testMatchesAnAlternateNameWhileItWasInUse(): void
    {
        $this->assertSame(L::ELLEN_MCLAUGHLIN, $this->id('Del. Ellen H. Campbell', '2023-02-01'));
        $this->assertNull($this->id('Del. Ellen H. Campbell', '2023-06-01'));
        $this->assertSame(L::ELLEN_MCLAUGHLIN, $this->id('Del. Ellen H. McLaughlin', '2023-02-01'));
    }

    public function testAnAlternateSurnameTiesWithWhoeverHadItToo(): void
    {
        // Jeff and Ellen Campbell sat together until she married.
        $this->assertNull($this->id('Delegate Campbell', '2023-02-01'));
        $this->assertSame(L::JEFF_CAMPBELL, $this->id('Delegate Campbell', '2023-06-01'));
    }

    public function testMatchesNothingWithoutTheVideosDate(): void
    {
        $this->assertNull($this->resolver->resolve('Delegate Davis', []));
    }

    /**
     * @dataProvider notNames
     */
    public function testNeverMatchesTextThatIsNotAName(string $raw): void
    {
        // Each of these was linked to legislators, "Public Testimony" to 17 of them.
        $this->surround(L::SCOTT_SUROVELL, 'legislator');
        $this->assertNull($this->id($raw, '2025-12-05', 1));
    }

    public static function notNames(): array
    {
        return [
            ['Public Testimony'],
            ['HAC Analyst'],
            ['Staff Attorney'],
            ['G. Paul Nardo Clerk of the House of Delegates'],
            ['KIMBERLY POPE ADAMS CHAIR'],
            ['Judicial Candidate'],
        ];
    }

    public function testStillMatchesAChairByName(): void
    {
        $this->assertSame(L::SCOTT_SUROVELL, $this->id('Chair Surovell', '2025-12-05'));
    }

    public function testTemporalConsensusIgnoresBills(): void
    {
        // A bill's linked_id is a bills.id; one that happens to equal a person's id is no vote.
        $this->surround(L::SCOTT_SUROVELL, 'bill');
        $this->assertNull($this->id('Senator Xyzzy', '2025-12-05', 1));
    }

    public function testTemporalConsensusMatchesALikelyName(): void
    {
        $this->surround(L::SCOTT_SUROVELL, 'legislator');
        $this->assertSame(L::SCOTT_SUROVELL, $this->id('Senator Xyzzy', '2025-12-05', 1));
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

    private function surround(int $linkedId, string $type): void
    {
        foreach ([97, 98, 99, 101, 102] as $shot) {
            $this->pdo->prepare("INSERT INTO video_index (file_id, time, screenshot, raw_text, type, linked_id, ignored, date_created)
                VALUES (1, '00:01:00', ?, 'chyron', ?, ?, 'n', '2026-01-01')")
                ->execute([sprintf('%08d', $shot), $type, $linkedId]);
        }
    }
}
