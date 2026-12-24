<?php

namespace RichmondSunlight\VideoProcessor\Resolution;

use DateTimeImmutable;

/**
 * Which videos with unresolved entries a resolution pass tries.
 *
 * Most unresolved entries are OCR noise that will never match, and old videos have the most of
 * it, so trying every video on every pass would spend hours on nothing. A video is therefore
 * always tried while it is recent (RECENT_DAYS) or has entries written in the last NEW_DAYS
 * (when detection is run again on it), and otherwise only now and then: with chance
 * RECENT_DAYS / its age in days, so less often the older it is.
 *
 * NEW_DAYS is shorter than RECENT_DAYS because new entries need trying only once or twice. In
 * December 2026 those of the last 30 days came to 115,000 (74,000 bills, which the first pass
 * links, and 41,000 speakers, mostly noise), against 645 in videos of the last 30 days.
 *
 * Until December 2026 only the video's own date counted. Bill detection was then run again on
 * January–March 2026 videos, and their new rows went unlinked for days: each pass tried each
 * of those videos about one time in ten.
 */
class ResolutionSchedule
{
    public const RECENT_DAYS = 30;
    public const NEW_DAYS = 7;

    private DateTimeImmutable $now;

    /** @var callable(): float A number from 0 to 1 */
    private $random;

    public function __construct(?DateTimeImmutable $now = null, ?callable $random = null)
    {
        $this->now = $now ?? new DateTimeImmutable();
        $this->random = $random ?? fn(): float => mt_rand() / mt_getrandmax();
    }

    /**
     * @param string|null $videoDate files.date
     * @param string|null $newestEntry The latest date_created of its unresolved entries
     */
    public function isDue(?string $videoDate, ?string $newestEntry): bool
    {
        $entryAge = $this->ageInDays($newestEntry);
        if ($entryAge !== null && $entryAge <= self::NEW_DAYS) {
            return true;
        }

        $videoAge = $this->ageInDays($videoDate);
        if ($videoAge === null) {
            return false;
        }
        if ($videoAge <= self::RECENT_DAYS) {
            return true;
        }
        return ($this->random)() < self::RECENT_DAYS / $videoAge;
    }

    /**
     * Whole days from the date to today, counted by calendar date as MySQL's DATEDIFF() does.
     */
    private function ageInDays(?string $date): ?int
    {
        if ($date === null || !preg_match('/^\d{4}-\d{2}-\d{2}/', $date)) {
            return null;
        }
        $day = new DateTimeImmutable(substr($date, 0, 10));
        $today = new DateTimeImmutable($this->now->format('Y-m-d'));
        return (int) $day->diff($today)->format('%r%a');
    }
}
