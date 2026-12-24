<?php

namespace RichmondSunlight\VideoProcessor\Resolution;

/**
 * Whether text could name someone at all: whether a word of it resembles a
 * word of their surname, OCR misreadings included ("McD0ugIe" for McDougle,
 * "Ncrment" for Norment).
 *
 * Committee staff on the House microphone label ("Paules", "Hatcher") were
 * once linked to legislators they don't resemble (Wren Williams, Vivian
 * Watts), and those links were then copied to every new one. Tried against
 * every stored link in December 2026, it refused 0.16% of those
 * LegislatorDirectory agreed with: misreadings too garbled to count.
 */
final class SurnameResemblance
{
    /** The share of a surname's letters a word must match (1 - edit distance / length). */
    private const MIN_RESEMBLANCE = 0.6;

    /**
     * @param string $text the name as read or listed
     * @param string $name people.name, "Last, First"
     */
    public static function names(string $text, string $name): bool
    {
        $surname = explode(',', $name, 2)[0];
        foreach (self::words($surname) as $part) {
            foreach (self::words($text) as $word) {
                if (1 - levenshtein($word, $part) / max(strlen($word), strlen($part)) >= self::MIN_RESEMBLANCE) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether text could name the person by their name or an alternate one ("Brewer" for Emily
     * Jordan, before her marriage): a link from a chyron of another name of theirs is theirs.
     *
     * @param array<string, mixed> $person a people row, with alternate_names if it has the column
     */
    public static function namesPerson(string $text, array $person): bool
    {
        foreach (AlternateNames::allNames($person) as $name) {
            if ($name !== '' && self::names($text, $name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Upper-case words split at spaces, periods and hyphens, with OCR's usual
     * digits for letters read as letters.
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        return array_values(array_filter(array_map(
            fn($w) => preg_replace('/[^A-Z]/', '', strtr(strtoupper($w), ['0' => 'O', '1' => 'L', '|' => 'L'])),
            preg_split('/[\s.\-]+/', $text)
        ), fn($w) => strlen($w) >= 2));
    }
}
