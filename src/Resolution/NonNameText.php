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
 *
 * Also text on the ignore list (config/chyron_ignore.yaml: banners, rooms, status cards,
 * committees, officers who are not legislators), and OCR noise.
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
        $text = (string) preg_replace('/^\s*(vice\s+chair(man|woman)?|chair(man|woman)?|senator|sen\.|delegate|del\.)\s+/i', '', $text);
        return self::isNoise($text)
            || (bool) preg_match('/\b(' . implode('|', self::TERMS) . ')\b/i', $text)
            || ChyronIgnoreList::default()->ignoresSpeaker($text);
    }

    /**
     * OCR's reading of a blank or blurred plate: no word of three letters or
     * more but runs of E and S or of one letter ("EEE", "SE EE EE", "A EE",
     * "OOOO"). Every name has one ("Cox"). "A EE" had been linked to one
     * senator 101 times. OCR often reads an l as a bar, so "Sas|aw" is Saslaw.
     */
    private static function isNoise(string $text): bool
    {
        preg_match_all('/[A-Za-z]{3,}/', str_replace('|', 'l', $text), $words);
        foreach ($words[0] as $word) {
            if (!preg_match('/^[esES]+$/', $word) && !preg_match('/^(.)\1+$/i', $word)) {
                return false;
            }
        }
        return true;
    }
}
