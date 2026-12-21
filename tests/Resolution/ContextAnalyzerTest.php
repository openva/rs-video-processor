<?php

namespace RichmondSunlight\VideoProcessor\Tests\Resolution;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Resolution\ContextAnalyzer;

class ContextAnalyzerTest extends TestCase
{
    /**
     * Scraped agendas are lists of items with text and a time (Sliq's and the
     * House site's), not strings. Read as strings only, no agenda bill was ever
     * found, and BillResolver's agenda check never applied.
     */
    public function testReadsTheBillsOfAScrapedAgenda(): void
    {
        $cache = json_encode([
            'agenda' => [
                ['text' => 'HB 746', 'start_time' => '00:13:54'],
                ['text' => 'Memorial Resolutions', 'start_time' => '00:44:16'],
                ['key' => 7, 'text' => 'SB 1311 Virginia Retirement System', 'start_time' => '2026-02-10T09:20:00'],
            ],
        ], JSON_PRETTY_PRINT);

        $context = (new ContextAnalyzer(new PDO('sqlite::memory:')))->extractMeetingContext(['video_index_cache' => $cache]);

        $this->assertSame([746, 1311], array_values($context['agenda_bills']));
    }

    public function testStillReadsAnAgendaOfStrings(): void
    {
        $cache = json_encode(['agenda' => ['HB 746 (Henson)', 'HJ 12']]);

        $context = (new ContextAnalyzer(new PDO('sqlite::memory:')))->extractMeetingContext(['video_index_cache' => $cache]);

        $this->assertSame([746, 12], array_values($context['agenda_bills']));
    }
}
