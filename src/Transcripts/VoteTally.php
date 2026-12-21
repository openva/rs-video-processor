<?php

namespace RichmondSunlight\VideoProcessor\Transcripts;

/**
 * Corrects vote tallies that speech recognition mis-heard: "Eyes 10 knows five" is
 * "Ayes 10, nos 5". The clerk announces every recorded vote this way, and YouTube's
 * captions, Whisper and the House's captioners write it a dozen ways ("As 12 noes, three",
 * "I five knows nine", "Aye's 40, no's 0"). In December 2026 about 4,700 stored transcript
 * lines held one.
 *
 * Only a whole tally is changed: an ayes word and its number, then a nos word and its
 * number. That pairing is what makes "eyes", "as" or "was" safe to rewrite. A tally already
 * written in real words ("AYES 97, NOS ONE", "noes", "yeas ... nays") is left as it is,
 * and so is one with a count no chamber has (over 100), which is OCR-like garble whose real
 * numbers can't be known. A tally split between two lines is not touched.
 */
final class VoteTally
{
    private const AYES = "ayes|aye['’]s|aye|eyes|eye['’]s|i['’]s|i was|i|as|us|is|was|has|uh";
    private const NOS = "nos|noes|no['’]s|knows|nose|nays";

    private const UNITS = [
        'zero' => 0, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5,
        'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10,
        'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15,
        'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18, 'nineteen' => 19,
    ];
    private const TENS = [
        'twenty' => 20, 'thirty' => 30, 'forty' => 40, 'fifty' => 50,
        'sixty' => 60, 'seventy' => 70, 'eighty' => 80, 'ninety' => 90,
    ];

    /** The largest count either chamber can give: the House has 100 members. */
    private const MAX_COUNT = 100;

    public static function fix(string $text): string
    {
        return (string) preg_replace_callback(
            self::pattern(),
            static fn (array $match): string => self::rewrite($match, $text),
            $text,
            -1,
            $count,
            PREG_OFFSET_CAPTURE
        );
    }

    private static function pattern(): string
    {
        static $pattern = null;
        if ($pattern === null) {
            $units = implode('|', array_keys(self::UNITS));
            $tens = implode('|', array_keys(self::TENS));
            $number = "\\d{1,3}(?!\\d)|(?:$tens)(?:[- ](?:one|two|three|four|five|six|seven|eight|nine))?|$units";
            $pattern = "/(?<![\\p{L}'’])(" . self::AYES . ")[\\s,.;:]*($number)[\\s,.;:]+(" . self::NOS
                . ")[\\s,.;:]*($number)(?![\\p{L}\\d])/iu";
        }
        return $pattern;
    }

    /**
     * @param array<int,array{string,int}> $match each group with its offset in $text
     */
    private static function rewrite(array $match, string $text): string
    {
        [$whole, $ayesWord, $ayes, $nosWord, $nos] = array_column($match, 0);
        $ayesLower = self::normalize($ayesWord);
        $nosLower = self::normalize($nosWord);

        // Real words, whatever the spelling or punctuation: nothing was mis-heard.
        if ($ayesLower === 'ayes' && in_array($nosLower, ['nos', 'noes'], true)) {
            return $whole;
        }
        // "Nays" is a real word, so "was 20 nays 18" may be what was said.
        if ($nosLower === 'nays') {
            return $whole;
        }
        $ayesCount = self::count($ayes);
        $nosCount = self::count($nos);
        if ($ayesCount > self::MAX_COUNT || $nosCount > self::MAX_COUNT) {
            return $whole;
        }

        if (self::isUpper($nosWord)) {
            return sprintf('AYES %d, NOS %d', $ayesCount, $nosCount);
        }
        // "I" is always a capital, so it says nothing about where a sentence begins.
        $capital = str_starts_with(self::normalize($ayesWord), 'i')
            ? self::startsSentence(substr($text, 0, $match[0][1]))
            : ctype_upper($ayesWord[0]);
        $ayesOut = $capital ? 'Ayes' : 'ayes';
        return sprintf('%s %d, nos %d', $ayesOut, $ayesCount, $nosCount);
    }

    private static function startsSentence(string $before): bool
    {
        return preg_match('/(^|[.!?>:])\s*$/u', $before) === 1;
    }

    private static function normalize(string $word): string
    {
        return str_replace('’', "'", mb_strtolower($word));
    }

    private static function isUpper(string $word): bool
    {
        $letters = (string) preg_replace('/[^\p{L}]/u', '', $word);
        return mb_strlen($letters) > 1 && $letters === mb_strtoupper($letters);
    }

    private static function count(string $number): int
    {
        if (ctype_digit($number)) {
            return (int) $number;
        }
        $total = 0;
        foreach (preg_split('/[- ]/', strtolower($number)) ?: [] as $word) {
            $total += self::TENS[$word] ?? self::UNITS[$word] ?? 0;
        }
        return $total;
    }
}
