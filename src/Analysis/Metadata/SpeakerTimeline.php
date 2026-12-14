<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Metadata;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Turns the House's wall-clock speaker timestamps into seconds into the video.
 *
 * Offsets have to be measured from when the recording started, which is often
 * long before anyone speaks: a floor recording can open with half an hour of
 * a "House is at ease" card. Measuring from the first speaker instead put
 * every speaker that much too early in the video.
 */
class SpeakerTimeline
{
    /**
     * Seconds since the epoch for a timestamp, treating it as a local time.
     *
     * The House site labels some local times "+00:00" and leaves others bare,
     * so any timezone designator is ignored; otherwise the two kinds would be
     * hours apart.
     */
    public static function toSeconds(string $value): ?int
    {
        $value = (string) preg_replace('/(?:Z|[+-]\d{2}:?\d{2})$/i', '', trim($value));
        if ($value === '') {
            return null;
        }

        try {
            return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->getTimestamp();
        } catch (\Exception) {
            return null;
        }
    }

    public static function isTimestamp(string $value): bool
    {
        return preg_match('/\d{4}-\d{2}-\d{2}/', $value) === 1;
    }

    /**
     * When the recording started, in the same seconds as toSeconds().
     *
     * Prefers the recording's own start ("media_start"), then the meeting's
     * recorded start ("actual_start"), then the first speaker, which is right
     * only when the recording begins with someone speaking. A start that is
     * impossible is ignored: one later than every speaker, or, when the
     * video's length is known, one that would put a speaker past the end. A
     * meeting's recorded start is not always its recording's (a meeting split
     * across several recordings, for one).
     *
     * A start later than the first speaker is not impossible: the House's
     * lists sometimes open with an entry made before the recording began (file
     * 14923's, 51 minutes before). Until December 2026 such a start was thrown
     * out for the first speaker, which put 105 videos' speakers late, 86 of
     * them past the end. Those entries are not in the video; offset() leaves
     * them out.
     *
     * @param array<string,mixed> $metadata the scraped record
     * @param string[] $speakerStarts raw speaker timestamps
     */
    public static function recordingStart(array $metadata, array $speakerStarts): ?int
    {
        $earliestSpeaker = null;
        $latestSpeaker = null;
        foreach ($speakerStarts as $start) {
            if (!self::isTimestamp($start)) {
                continue;
            }
            $seconds = self::toSeconds($start);
            if ($seconds === null) {
                continue;
            }
            $earliestSpeaker = $earliestSpeaker === null ? $seconds : min($earliestSpeaker, $seconds);
            $latestSpeaker = $latestSpeaker === null ? $seconds : max($latestSpeaker, $seconds);
        }

        $duration = $metadata['duration_seconds'] ?? null;
        $duration = is_numeric($duration) && (int) $duration > 0 ? (int) $duration : null;

        foreach (['media_start', 'actual_start'] as $key) {
            $value = $metadata[$key] ?? null;
            if (!is_string($value) || !self::isTimestamp($value)) {
                continue;
            }
            $start = self::toSeconds($value);
            if ($start === null) {
                continue;
            }
            if ($latestSpeaker !== null && $start > $latestSpeaker) {
                continue;
            }
            if ($duration !== null && $latestSpeaker !== null && $latestSpeaker - $start > $duration) {
                continue;
            }
            return $start;
        }

        return $earliestSpeaker;
    }

    /**
     * Seconds into the recording at which a speaker entry falls, or null for
     * an entry made before the recording began, which is not in the video.
     */
    public static function offset(string $value, int $recordingStart): ?int
    {
        $seconds = self::toSeconds($value);
        if ($seconds === null || $seconds < $recordingStart) {
            return null;
        }
        return $seconds - $recordingStart;
    }
}
