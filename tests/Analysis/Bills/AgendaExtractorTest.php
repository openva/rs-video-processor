<?php

namespace RichmondSunlight\VideoProcessor\Tests\Analysis\Bills;

use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Analysis\Bills\AgendaExtractor;

class AgendaExtractorTest extends TestCase
{
    /**
     * Part of the House's timeline for Health Professions, 2026-02-10
     * (video.house.virginia.gov/videos/6-GbVdk1rZY): each patron is tagged just
     * before their bill. Between bills the banner is down (36:23 shows none),
     * so a bill lasts until the next tag of any kind.
     */
    private const RECORD = [
        'speakers' => [
            ['name' => 'Delegate Henson', 'start_time' => '00:13:48'],
            ['name' => 'Delegate Glass', 'start_time' => '00:25:43'],
            ['name' => 'Delegate Wachsmann', 'start_time' => '00:26:32'],
            ['name' => 'Delegate Willett', 'start_time' => '00:36:20'],
        ],
        'agenda' => [
            ['text' => 'HB 746', 'start_time' => '00:13:54'],
            ['text' => 'HB 622', 'start_time' => '00:25:42'],
            ['text' => 'HB 232', 'start_time' => '00:26:32'],
            ['text' => 'HB 622', 'start_time' => '00:29:28'],
            ['text' => 'HB 523', 'start_time' => '00:36:49'],
        ],
    ];

    public function testABillLastsUntilTheNextTag(): void
    {
        $spans = (new AgendaExtractor())->extract(self::RECORD);

        $this->assertSame(
            [
                ['start' => 834, 'end' => 1542, 'bill' => 'HB746'],
                ['start' => 1542, 'end' => 1543, 'bill' => 'HB622'],
                ['start' => 1592, 'end' => 1768, 'bill' => 'HB232'],
                ['start' => 1768, 'end' => 2180, 'bill' => 'HB622'],
                ['start' => 2209, 'end' => 2209 + AgendaExtractor::LONGEST_SPAN, 'bill' => 'HB523'],
            ],
            $spans
        );
    }

    public function testBillsAt(): void
    {
        $extractor = new AgendaExtractor();
        $spans = $extractor->extract(self::RECORD);

        $this->assertSame([], $extractor->billsAt($spans, 830), 'before the first bill');
        $this->assertSame(['HB746'], $extractor->billsAt($spans, 900));
        $this->assertSame([], $extractor->billsAt($spans, 2183), 'Willett is up; HB 523 has not begun');
        $this->assertSame(['HB523'], $extractor->billsAt($spans, 2300));
        $this->assertSame([], $extractor->billsAt($spans, 2209 + AgendaExtractor::LONGEST_SPAN));
    }

    /** "Commending Resolutions" ends the bill before it, though no bill follows. */
    public function testAHeadingEndsABill(): void
    {
        $spans = (new AgendaExtractor())->extract([
            'agenda' => [
                ['text' => 'SB 956', 'start_time' => '00:40:00'],
                ['text' => 'Commending Resolutions', 'start_time' => '00:45:03'],
                ['text' => 'HJ 12', 'start_time' => '00:46:06'],
            ],
        ]);

        $this->assertSame(
            [
                ['start' => 2400, 'end' => 2703, 'bill' => 'SB956'],
                ['start' => 2766, 'end' => 2766 + AgendaExtractor::LONGEST_SPAN, 'bill' => 'HJ12'],
            ],
            $spans
        );
    }

    /** Sliq's lists gave wall-clock times; they are measured from the recording's start, as speakers are. */
    public function testReadsWallClockTimesFromTheRecordingsStart(): void
    {
        $spans = (new AgendaExtractor())->extract([
            'actual_start' => '2026-02-10T09:00:00',
            'duration_seconds' => 7200,
            'speakers' => [['name' => 'Del. Henson', 'start_time' => '2026-02-10T09:13:48']],
            'agenda' => [
                ['text' => 'HB 746', 'start_time' => '2026-02-10T09:13:54'],
                ['text' => 'HB 622', 'start_time' => '2026-02-10T09:25:42'],
            ],
        ]);

        $this->assertSame(['start' => 834, 'end' => 1542, 'bill' => 'HB746'], $spans[0]);
    }

    /** The House site writes some joint resolutions "HJR 317"; Richmond Sunlight calls them HJ. */
    public function testReadsAJointResolutionWrittenHJR(): void
    {
        $spans = (new AgendaExtractor())->extract(['agenda' => [['text' => 'HJR 317', 'start_time' => '00:10:00']]]);

        $this->assertSame('HJ317', $spans[0]['bill'] ?? null);
    }

    public function testNoAgendaNoSpans(): void
    {
        $extractor = new AgendaExtractor();
        $this->assertSame([], $extractor->extract(null));
        $this->assertSame([], $extractor->extract(['speakers' => [['name' => 'Del. Henson', 'start_time' => '00:13:48']]]));
        $this->assertSame([], $extractor->extract(['agenda' => [['text' => 'Memorial Resolutions', 'start_time' => '00:44:16']]]));
    }
}
