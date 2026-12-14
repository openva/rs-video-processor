<?php

namespace RichmondSunlight\VideoProcessor\Resolution;

/**
 * Text that names no legislator: a role or job ("HAC Analyst", "Staff Attorney", "Clerk of the
 * House"), or a caption ("Public Testimony"). Every way of linking a speaker must refuse it,
 * because the history of past links does not: "HAC Analyst" had been linked to one delegate 450
 * times, "Public Testimony" to 17 legislators.
 *
 * Whole words only, so places on older name plates ("Stafford") are not "staff". A title before
 * the name ("Chair Surovell") is the name plate's own, and is allowed.
 */
final class NonNameText
{
    private const TERMS = [
        'staff', 'attorney', 'counsel', 'clerk', 'director', 'manager',
        'assistant', 'secretary', 'chair', 'chairman', 'chairwoman',
        'vice', 'president', 'officer', 'coordinator', 'analyst',
        'advisor', 'administrator', 'executive', 'chief', 'commissioner',
        'committee', 'subcommittee', 'member', 'representative',
        'public', 'testimony', 'candidate', 'judicial',
    ];

    public static function matches(string $text): bool
    {
        $text = preg_replace('/^\s*(vice\s+chair(man|woman)?|chair(man|woman)?|senator|sen\.|delegate|del\.)\s+/i', '', $text);
        return (bool) preg_match('/\b(' . implode('|', self::TERMS) . ')\b/i', $text);
    }
}
