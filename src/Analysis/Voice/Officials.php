<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Voice;

/**
 * People who speak a great deal but are no legislator, known by their chyrons:
 * they get voiceprints of their own, so their voices are not pinned on the
 * nearest legislator. Their ids are negative, below any people.id.
 */
final class Officials
{
    public const LIEUTENANT_GOVERNOR = -101;
    public const CLERK = -102;
    public const DEPUTY_CLERK = -103;
    /** Every official's id is at or below this. */
    public const FIRST = -101;

    /** Checked in order: "Chief Deputy Clerk of the Senate" is the deputy. */
    private const PATTERNS = [
        self::LIEUTENANT_GOVERNOR => '/LIEUTENANT\s*GOVERNOR/i',
        self::DEPUTY_CLERK => '/DEPUTY\s*CLERK/i',
        self::CLERK => '/CLERK\s*OF\s*THE\s*SENATE/i',
    ];

    /** The official a chyron names, or null. */
    public static function idFor(string $rawText): ?int
    {
        foreach (self::PATTERNS as $id => $pattern) {
            if (preg_match($pattern, $rawText)) {
                return $id;
            }
        }

        return null;
    }
}
