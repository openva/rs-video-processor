<?php

namespace RichmondSunlight\VideoProcessor\Tests\Resolution;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Resolution\BillResolver;
use RichmondSunlight\VideoProcessor\Resolution\HistoricalRawTextLookup;
use RichmondSunlight\VideoProcessor\Resolution\LegislatorResolver;
use RichmondSunlight\VideoProcessor\Resolution\RawTextResolver;
use RichmondSunlight\VideoProcessor\Tests\Support\LegislatureFixture as L;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;

class RawTextResolverHistoricalFallbackTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = TestDatabaseFactory::create();
        L::install($this->pdo);
        $this->pdo->exec("INSERT INTO files (id, chamber, date, video_index_cache, date_created, date_modified)
                    VALUES (1, 'senate', '2025-12-05', NULL, '2025-12-05', '2025-12-05')");
        $this->unresolved(1, 'Senator Sur0vell', 'legislator');
        // Past matches of the same text.
        for ($i = 0; $i < 4; $i++) {
            $this->pdo->exec("INSERT INTO video_index (file_id, time, screenshot, raw_text, type, linked_id, ignored, date_created)
                        VALUES (2, '00:01:00', '00060', 'Senator Sur0vell', 'legislator', " . L::SCOTT_SUROVELL . ", 'n', '2025-01-10')");
        }
    }

    public function testHistoricalFallbackIsUsedWhenPrimaryFails(): void
    {
        $legislatorResolver = $this->createMock(LegislatorResolver::class);
        $legislatorResolver->method('resolve')->willReturn(null);

        $resolver = new RawTextResolver(
            $this->pdo,
            $legislatorResolver,
            $this->createMock(BillResolver::class),
            null,
            new HistoricalRawTextLookup($this->pdo)
        );
        $stats = $resolver->resolveFile(1);

        $this->assertSame(1, $stats['resolved']);
        $this->assertSame(0, $stats['unresolved']);
        $this->assertSame(L::SCOTT_SUROVELL, $this->linkedId(1, 'Senator Sur0vell'));
    }

    public function testHistoricalFallbackNotUsedWhenPrimarySucceeds(): void
    {
        $legislatorResolver = $this->createMock(LegislatorResolver::class);
        $legislatorResolver->method('resolve')->willReturn(['id' => 77, 'name' => 'Other', 'confidence' => 90.0]);

        $historicalLookup = $this->createMock(HistoricalRawTextLookup::class);
        $historicalLookup->expects($this->never())->method('lookup');

        $resolver = new RawTextResolver(
            $this->pdo,
            $legislatorResolver,
            $this->createMock(BillResolver::class),
            null,
            $historicalLookup
        );
        $resolver->resolveFile(1);

        $this->assertSame(77, $this->linkedId(1, 'Senator Sur0vell'));
    }

    public function testResolvesTheVideosOwnDate(): void
    {
        $legislatorResolver = $this->createMock(LegislatorResolver::class);
        $legislatorResolver->expects($this->once())->method('resolve')
            ->with('Senator Sur0vell', $this->callback(fn($context) => $context['date'] === '2025-12-05'))
            ->willReturn(null);

        (new RawTextResolver($this->pdo, $legislatorResolver))->resolveFile(1);
    }

    // --- the whole resolver, on the videos that went wrong ---

    public function testResolvesBillsAtAReconvenedSession(): void
    {
        // Between sessions by date: these were left unresolved, or matched to 2019's bills.
        $this->pdo->exec("INSERT INTO files (id, chamber, date, date_created, date_modified)
                    VALUES (18758, 'house', '2026-04-22', '2026-04-22', '2026-04-22')");
        $this->unresolved(18758, 'HB 277', 'bill');
        $this->unresolved(18758, 'HB1138', 'bill');

        (new RawTextResolver($this->pdo))->resolveFile(18758);

        $this->assertSame(L::HB277_2026, $this->linkedId(18758, 'HB 277'));
        $this->assertSame(L::HB1138_2026, $this->linkedId(18758, 'HB1138'));
    }

    public function testResolvesSpeakersBetweenSessions(): void
    {
        $this->pdo->exec("INSERT INTO files (id, chamber, date, date_created, date_modified)
                    VALUES (5136, 'house', '2025-12-05', '2025-12-05', '2025-12-05')");
        $this->unresolved(5136, 'Delegate Davis', 'legislator');

        (new RawTextResolver($this->pdo))->resolveFile(5136);

        $this->assertSame(L::WILL_DAVIS, $this->linkedId(5136, 'Delegate Davis'));
    }

    public function testNeverLinksTextThatIsNotAName(): void
    {
        $this->unresolved(1, 'HAC Analyst', 'legislator');
        for ($i = 0; $i < 10; $i++) {
            $this->pdo->exec("INSERT INTO video_index (file_id, time, screenshot, raw_text, type, linked_id, ignored, date_created)
                        VALUES (3, '00:01:00', '00060', 'HAC Analyst', 'legislator', " . L::SCOTT_SUROVELL . ", 'n', '2025-01-10')");
        }

        (new RawTextResolver($this->pdo))->resolveFile(1);

        $this->assertNull($this->linkedId(1, 'HAC Analyst'));
    }

    private function unresolved(int $fileId, string $raw, string $type): void
    {
        $this->pdo->prepare("INSERT INTO video_index (file_id, time, screenshot, raw_text, type, linked_id, ignored, date_created)
                    VALUES (?, '00:01:00', '00060', ?, ?, NULL, 'n', '2025-12-05')")->execute([$fileId, $raw, $type]);
    }

    private function linkedId(int $fileId, string $raw): ?int
    {
        $stmt = $this->pdo->prepare('SELECT linked_id FROM video_index WHERE file_id = ? AND raw_text = ?');
        $stmt->execute([$fileId, $raw]);
        $id = $stmt->fetchColumn();
        return $id === null || $id === false ? null : (int) $id;
    }
}
