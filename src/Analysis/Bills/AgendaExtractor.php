<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Bills;

use RichmondSunlight\VideoProcessor\Analysis\Metadata\SpeakerTimeline;

/**
 * When each bill on a scraped record's timeline was under way, so that bill
 * detection can name the bill for frames whose banner OCR could not read.
 *
 * The House's site tags each bill when it is taken up, and its patron just
 * before (HouseVideoSiteScraper puts bills and headings in "agenda", people in
 * "speakers"). Between bills the banner is down, so a bill is taken to last
 * only until the next tag of any kind, and never longer than LONGEST_SPAN.
 */
class AgendaExtractor
{
    /**
     * A bill tag counts for at most this long, so the last one on a timeline
     * doesn't run on to the end of the video. The longest span between tags
     * in the 2026 committee fixture is under 12 minutes.
     */
    public const LONGEST_SPAN = 900;

    private const BILL = '/^\s*([HS])(B|JR?|R)\s*(\d{1,4})\s*$/i';

    /**
     * @param array<string,mixed>|null $metadata the scraped record
     * @return list<array{start:int, end:int, bill:string}> in order of start
     */
    public function extract(?array $metadata): array
    {
        $agenda = is_array($metadata['agenda'] ?? null) ? $metadata['agenda'] : [];
        if ($agenda === []) {
            return [];
        }
        $speakers = is_array($metadata['speakers'] ?? null) ? $metadata['speakers'] : [];

        $raw = [];
        foreach ($agenda as $item) {
            if (is_array($item) && is_string($item['start_time'] ?? null)) {
                $raw[] = [$item['start_time'], $this->bill((string) ($item['text'] ?? ''))];
            }
        }
        foreach ($speakers as $item) {
            if (is_array($item) && is_string($item['start_time'] ?? null)) {
                $raw[] = [$item['start_time'], null];
            }
        }

        $tags = $this->timed($metadata, $raw);
        usort($tags, static fn (array $a, array $b) => $a['time'] <=> $b['time']);

        $spans = [];
        foreach ($tags as $i => $tag) {
            if ($tag['bill'] === null) {
                continue;
            }
            $end = $tag['time'] + self::LONGEST_SPAN;
            for ($j = $i + 1; $j < count($tags); $j++) {
                if ($tags[$j]['time'] > $tag['time']) {
                    $end = min($end, $tags[$j]['time']);
                    break;
                }
            }
            $spans[] = ['start' => $tag['time'], 'end' => $end, 'bill' => $tag['bill']];
        }
        return $spans;
    }

    /**
     * The bills under way at a moment, seconds into the video.
     *
     * @param list<array{start:int, end:int, bill:string}> $spans
     * @return list<string>
     */
    public function billsAt(array $spans, int $seconds): array
    {
        $bills = [];
        foreach ($spans as $span) {
            if ($span['start'] <= $seconds && $seconds < $span['end'] && !in_array($span['bill'], $bills, true)) {
                $bills[] = $span['bill'];
            }
        }
        return $bills;
    }

    /**
     * Each tag's time in seconds into the video, read as MetadataIndexer reads
     * speakers': as it is, or (Sliq's wall-clock times) from the recording's start.
     *
     * @param array<string,mixed> $metadata
     * @param list<array{0:string, 1:?string}> $raw
     * @return list<array{time:int, bill:?string}>
     */
    private function timed(array $metadata, array $raw): array
    {
        $recordingStart = SpeakerTimeline::recordingStart($metadata, array_column($raw, 0));
        $tags = [];
        foreach ($raw as [$time, $bill]) {
            if (!SpeakerTimeline::isTimestamp($time)) {
                $seconds = preg_match('/^(\d+):(\d{2}):(\d{2})$/', trim($time), $m)
                    ? (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3]
                    : null;
            } elseif ($recordingStart !== null) {
                $seconds = SpeakerTimeline::offset($time, $recordingStart);
            } else {
                $seconds = null;
            }
            if ($seconds !== null) {
                $tags[] = ['time' => $seconds, 'bill' => $bill];
            }
        }
        return $tags;
    }

    private function bill(string $text): ?string
    {
        // "HJR 317" is HJ 317.
        return preg_match(self::BILL, $text, $m) ? strtoupper($m[1] . $m[2][0]) . $m[3] : null;
    }
}
