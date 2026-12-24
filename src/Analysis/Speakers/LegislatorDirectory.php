<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Speakers;

use PDO;
use RichmondSunlight\VideoProcessor\Resolution\AlternateNames;
use RichmondSunlight\VideoProcessor\Resolution\FuzzyMatcher\NameMatcher;
use RichmondSunlight\VideoProcessor\Resolution\NonNameText;

/**
 * Matches a speaker's name, from a chyron or an official speaker list, to
 * people.id.
 *
 * Only people in office on the video's date are considered: matched against
 * everyone who ever served, chyrons were taken for legislators long gone
 * ("DAVID LEVY" for Glenn Davis, who left in 2024). Legislators of either
 * chamber are considered, because they testify on their bills before the
 * other chamber's committees; the chamber (the speaker's title, or else the
 * video's) only decides between names that match equally well.
 *
 * An alternate name (people.alternate_names: "Ellen H. Campbell", now McLaughlin)
 * is theirs only on dates it was in use, if it has them, so a later "Delegate
 * Campbell" is Jeff Campbell's alone.
 */
class LegislatorDirectory
{
    /** The score LegislatorResolver also requires; NameMatcher scores 0-100. */
    private const MIN_SCORE = 75.0;

    /**
     * For a name ending in someone's surname and starting with their first initial
     * ("Daniel I. Helmer" for Dan Helmer, "J J Singh" for JJ Singh): above MIN_SCORE,
     * below every match NameMatcher makes of the whole name or the surname alone.
     */
    private const SURNAME_AND_INITIAL_SCORE = 80.0;

    /** How much of a garbled surname must be right when the first name is right too... */
    private const MIN_SURNAME_WITH_FIRST_NAME = 0.7;

    /** ...and when only the title and the party line say that this is a legislator. */
    private const MIN_SURNAME_WITH_PARTY = 0.6;

    /** How much of a garbled first name must be right. */
    private const MIN_FIRST_NAME = 0.7;

    /** A garbled surname this much closer to one person's than to the next's is that person's. */
    private const SURNAME_MARGIN = 0.1;

    /** A party, with or without a district: "(R) Hanover", "(D-71)", OCR's "(074)". */
    private const PARTY = '/\(\s*[RDI0]\s*(?:\)|[-~\x{2013}]?\s*\d)/u';

    /** "Jr.", "Ir.", "Sr.", "III", "Ill", "M.D." after a name, and what parts it from the name. */
    private const SUFFIX = '/(?:[.,]\s*|\s+)(?:[JIS]r|[Il1|]{2,3}|M\.?\s*D)[.,]*$/i';

    /**
     * given: every first, middle and nickname; middle: the middle initial; run: the surname,
     * and the whole name as written several ways, without spaces. All folded (foldOcr()).
     *
     * @var list<array{id:int, names:list<string>, surname:list<string>, initials:list<string>, chamber:string, started:string, ended:?string, given:list<string>, middle:string, run:array{surname:string, whole:list<string>}}>
     */
    private array $terms = [];

    /** @var array<string, list<int>> */
    private array $cache = [];

    private NameMatcher $nameMatcher;

    public function __construct(private PDO $pdo, ?NameMatcher $nameMatcher = null)
    {
        $this->nameMatcher = $nameMatcher ?? new NameMatcher();
        $this->load();
    }

    private function load(): void
    {
        // p.*, not the columns by name: people.alternate_names may not be there yet.
        $sql = 'SELECT p.*, t.chamber, t.date_started, t.date_ended
                FROM people p
                INNER JOIN terms t ON t.person_id = p.id';
        foreach ($this->pdo->query($sql, PDO::FETCH_ASSOC) as $row) {
            $started = (string) $row['date_started'];
            $ended = $row['date_ended'] !== null ? (string) $row['date_ended'] : null;
            $this->addTerm($row, (string) $row['name'], (string) ($row['name_formal'] ?? ''), $started, $ended);

            // An alternate name is matched as another term of theirs, for the part of the term
            // the name was in use.
            foreach (AlternateNames::of($row) as $alternate) {
                $from = max($started, $alternate['date_started'] ?? $started);
                $until = $alternate['date_ended'] === null ? $ended
                    : ($ended === null ? $alternate['date_ended'] : min($ended, $alternate['date_ended']));
                if ($until !== null && $until < $from) {
                    continue;
                }
                $this->addTerm($row, $alternate['name'], (string) $alternate['name_formal'], $from, $until);
            }
        }
    }

    /**
     * @param array<string, mixed> $row the person and the term
     * @param string $name "Last, First"
     * @param string $formalName "First M. Last"
     */
    private function addTerm(array $row, string $name, string $formalName, string $started, ?string $ended): void
    {
        $names = array_values(array_unique(array_filter([
            $this->nameMatcher->pivotCommaName(trim($name)),
            $this->formalName($formalName),
        ])));
        [$surname, $first] = array_pad(array_map('trim', explode(',', $name, 2)), 2, '');
        $formal = preg_split('/\s+/', $names[1] ?? '');
        $this->terms[] = [
            'id' => (int) $row['id'],
            'names' => $names,
            'surname' => $this->words($surname),
            // "Kirk McPike" is formally "R. Kirk McPike": either initial will do.
            'initials' => array_values(array_unique(array_filter([
                strtoupper(substr($first, 0, 1)),
                strtoupper(substr($formal[0] ?? '', 0, 1)),
            ]))),
            'chamber' => strtolower((string) $row['chamber']),
            'started' => $started,
            'ended' => $ended,
        ] + $this->foldedParts($names, $surname);
    }

    /**
     * name_formal as "First M. Last": a few are "Last, First M.", some have a title or a
     * suffix, and O'Bannon's has a backslash.
     */
    private function formalName(string $formal): string
    {
        $formal = preg_replace('/^Dr\.\s+/', '', trim(str_replace('\\', '', $formal)));
        return $this->nameMatcher->pivotCommaName($this->withoutSuffix($formal));
    }

    /**
     * @param list<string> $names "First Last", and the formal name
     * @return array{given:list<string>, middle:string, run:array{surname:string, whole:list<string>}}
     */
    private function foldedParts(array $names, string $surname): array
    {
        $surnameWords = $this->foldedWords($surname);
        $given = [];
        $middle = '';
        $whole = [];
        foreach ($names as $name) {
            $whole[] = $this->foldedRun($name);
            $words = $this->foldedWords($name);
            if (array_slice($words, -count($surnameWords)) !== $surnameWords) {
                continue;
            }
            $before = array_slice($words, 0, -count($surnameWords));
            $given = array_merge($given, $before);
            if (count($before) > 1) {
                $middle = $before[1][0];
                // "Jennifer D. Carroll Foy", who is formally Jennifer Denise.
                $unfolded = preg_split('/\s+/', $name);
                $whole[] = $this->foldedRun($unfolded[0] . $unfolded[1][0] . $surname);
            }
        }
        return [
            'given' => array_values(array_unique($given)),
            'middle' => $middle,
            'run' => ['surname' => $this->foldedRun($surname), 'whole' => array_values(array_unique($whole))],
        ];
    }

    /**
     * @param string $name The speaker's name, as read or listed
     * @param string $date The video's date, YYYY-MM-DD
     * @param string|null $chamber The video's chamber, 'house' or 'senate'
     */
    public function matchId(string $name, string $date, ?string $chamber = null): ?int
    {
        $ids = $this->matchIds($name, $date, $chamber);
        // Two people who match equally well, in the same chamber (or neither in
        // it), can't be told apart; better no match than a guess.
        return count($ids) === 1 ? $ids[0] : null;
    }

    /**
     * Everyone who matches best: one person, none, or a tie matchId() won't
     * guess between ("Delegate Cole" in 2026, when Josh and Nicole Cole sit).
     *
     * @return list<int> people.id, in ascending order
     */
    public function matchIds(string $name, string $date, ?string $chamber = null): array
    {
        $key = $name . "\0" . $date . "\0" . $chamber;
        if (!array_key_exists($key, $this->cache)) {
            $this->cache[$key] = $this->bestMatches($name, $date, $chamber);
        }
        return $this->cache[$key];
    }

    /** @return list<int> */
    private function bestMatches(string $name, string $date, ?string $chamber): array
    {
        if (NonNameText::matches($name)) {
            return [];
        }
        $extracted = $this->nameMatcher->extractLegislatorName($this->clean($name));
        if ($extracted['cleaned'] === '') {
            return [];
        }
        $chamber = $this->chamberOfTitle($extracted['prefix']) ?? ($chamber !== null ? strtolower($chamber) : null);

        $inOffice = array_values(array_filter(
            $this->terms,
            fn($term) => $term['started'] <= $date && ($term['ended'] === null || $term['ended'] >= $date)
        ));

        $best = $this->best($this->scoreAsRead($inOffice, $extracted['cleaned'], $extracted['tokens']), $inOffice, $chamber);
        if (count($best) === 1) {
            return $best;
        }

        // No one, or a tie: read it part by part, allowing for what OCR garbles.
        $candidates = $best === [] ? $inOffice : array_values(array_filter(
            $inOffice,
            fn($term) => in_array($term['id'], $best, true)
        ));
        $scores = $this->scoreByParts(
            $candidates,
            $extracted['cleaned'],
            $this->chamberOfTitle($extracted['prefix']),
            (bool) preg_match(self::PARTY, $name)
        );
        return $this->best($scores, $candidates, $chamber) ?: $best;
    }

    /**
     * @param list<array<string, mixed>> $terms
     * @param list<string> $tokens
     * @return array<int, float> each person's best score, by people.id
     */
    private function scoreAsRead(array $terms, string $cleaned, array $tokens): array
    {
        $words = $this->words($cleaned);
        $scores = [];
        foreach ($terms as $term) {
            $score = 0.0;
            foreach ($term['names'] as $candidate) {
                $score = max($score, $this->nameMatcher->calculateNameScore(
                    $cleaned,
                    $candidate,
                    $tokens
                ));
            }
            if (count($words) > 1 && strlen($words[0]) === 1 && !in_array($words[0], $term['initials'], true)) {
                // "J. Miller" is part of "Paula J. Miller", but is John Miller, if he sits.
                $score = min($score, self::SURNAME_AND_INITIAL_SCORE - 1);
            }
            if ($score < self::MIN_SCORE && $this->surnameAndInitial($words, $term)) {
                $score = self::SURNAME_AND_INITIAL_SCORE;
            }
            if ($score >= self::MIN_SCORE) {
                $scores[$term['id']] = max($scores[$term['id']] ?? 0.0, $score);
            }
        }
        return $scores;
    }

    /**
     * Scores names scoreAsRead() can't place: words run together ("BILLDESTEPH"), a nickname
     * among the first names, a surname OCR garbled. A garbled surname counts only for someone of
     * the title's chamber, and with the first name or the party line to back it: committee
     * staff and witnesses resemble legislators too, but their labels have no title or party.
     *
     * @param list<array<string, mixed>> $terms
     * @return array<int, float> each person's best score, by people.id
     */
    private function scoreByParts(array $terms, string $cleaned, ?string $titleChamber, bool $hasParty): array
    {
        $words = $this->foldedWords($cleaned);
        $run = $this->foldedRun($cleaned);
        $scores = [];
        $garbled = [];
        foreach ($terms as $term) {
            $titled = $titleChamber !== null && $term['chamber'] === $titleChamber;
            $length = count($term['surname']);
            $surname = implode('', array_slice($words, -$length));
            $before = array_slice($words, 0, -$length);

            if (in_array($run, $term['run']['whole'], true)) {
                [$resemblance, $given] = [1.0, 3];
            } elseif ($run === $term['run']['surname']) {
                [$resemblance, $given] = [1.0, 0];
            } else {
                $resemblance = $this->resemblance($surname, $term['run']['surname']);
                $given = $this->givenNames($before, $term);
            }
            if ($given === null) {
                continue; // Someone else's first name.
            }

            if ($resemblance === 1.0) {
                $accepted = $given !== 2 || $titled;
            } else {
                $accepted = $titled && ($given >= 2 && $resemblance >= self::MIN_SURNAME_WITH_FIRST_NAME
                    || $hasParty && $resemblance >= self::MIN_SURNAME_WITH_PARTY);
            }
            if ($accepted) {
                $middle = $term['middle'] !== '' && ($before[1] ?? '') === $term['middle'];
                $score = $resemblance * 70 + $given * 5 + ($middle ? 2 : 0);
                if ($resemblance < 1.0 && $given < 2) {
                    $garbled[$term['id']] = $score;
                }
            } elseif ($titled && $hasParty && $given === 3 && $surname !== '' && $surname[0] === $term['run']['surname'][0]) {
                // All but the first name and the surname's first letter lost ("Matthew JBITIBS",
                // "Dickie Be"). Everyone it could be scores the same, so two of them tie.
                $score = 1.0;
            } else {
                continue;
            }
            $scores[$term['id']] = max($scores[$term['id']] ?? 0.0, $score);
        }

        // Garbled surnames about as near one person's as another's are a tie.
        $top = $scores === [] ? 0.0 : max($scores);
        if (in_array($top, $garbled, true)) {
            foreach ($garbled as $id => $score) {
                if ($top - $score < self::SURNAME_MARGIN * 70) {
                    $scores[$id] = $top;
                }
            }
        }
        return $scores;
    }

    /**
     * How well what precedes the surname fits the person's first names: 3, one of them is there;
     * 2, one is there but garbled; 1, the first initial is; 0, nothing precedes it; null, they are
     * someone else's.
     *
     * @param list<string> $before
     * @param array<string, mixed> $term
     */
    private function givenNames(array $before, array $term): ?int
    {
        if ($before === []) {
            return 0;
        }
        $names = array_filter($before, fn($word) => strlen($word) > 1);
        if ($names === []) {
            $initials = array_map(fn($name) => $name[0], $term['given']);
            return in_array($before[0], $initials, true) && $before[0] !== $term['middle']
                || in_array($before[0], array_map(fn($i) => $this->foldedRun($i), $term['initials']), true) ? 1 : null;
        }
        $theirs = array_filter($term['given'], fn($name) => strlen($name) > 1);
        if (array_intersect($names, $theirs) !== []) {
            return 3;
        }
        foreach ($names as $name) {
            foreach ($theirs as $their) {
                if (min(strlen($name), strlen($their)) >= 4 && $this->resemblance($name, $their) >= self::MIN_FIRST_NAME) {
                    return 2;
                }
            }
        }
        return null;
    }

    /** The share of the letters two folded words have alike. */
    private function resemblance(string $a, string $b): float
    {
        return $a === $b ? 1.0 : 1 - levenshtein($a, $b) / max(strlen($a), strlen($b));
    }

    /**
     * Whoever scores highest, preferring the chamber's own members where they tie.
     *
     * @param array<int, float> $scores by people.id
     * @param list<array<string, mixed>> $terms
     * @return list<int> people.id, in ascending order
     */
    private function best(array $scores, array $terms, ?string $chamber): array
    {
        if ($scores === []) {
            return [];
        }
        $best = array_keys($scores, max($scores), true);
        if (count($best) > 1) {
            // Someone can hold two terms on one date: the day one ends and the next begins.
            $sitting = array_column(array_filter($terms, fn($term) => $term['chamber'] === $chamber), 'id');
            // None in the chamber: still a tie between them all.
            $best = array_values(array_intersect($best, $sitting)) ?: $best;
        }
        sort($best);
        return $best;
    }

    /**
     * The name alone, from the text of a chyron or a speaker list.
     */
    private function clean(string $text): string
    {
        // Chyrons before 2020 have a second line, "(R) James City" or "Lynchburg (R23)",
        // which is no part of the name, and nor is a party that follows it on one
        // line. A nickname in parentheses, "C. E. (Cliff) Hayes", is.
        $text = preg_split('/[\r\n]+/', trim($text))[0];
        $text = str_replace('(3. ', 'G. ', $text);
        $text = $this->withReadableTitle($text);
        $text = preg_replace('/\s*\((?![A-Z][a-z]).*$/', '', $text);

        // OCR leaves out the space after an initial ("JEREMY S.MCPIKE").
        $text = preg_replace('/\.(?=[A-Za-z])/', '. ', $text);

        // And reads specks after the name as a stray mark or a few lowercase
        // letters ("LOCKE -", "FAVOLA a"), or a longer word after capitals ("VANVALKENBURG sits").
        $tokens = preg_split('/\s+/', trim($text));
        $noise = preg_match('/^[^a-z]{2,}\s[a-z\s]+$/', trim($text)) ? '/^([a-z]+|[^A-Za-z]+)$/' : '/^([a-z]{1,3}|[^A-Za-z]+)$/';
        while (count($tokens) > 1 && preg_match($noise, end($tokens))) {
            array_pop($tokens);
        }
        return $this->withoutSuffix(implode(' ', $tokens));
    }

    /**
     * The text with specks before the title removed, and the title as extractLegislatorName()
     * knows it: OCR reads "Dcl.", "De|.", "Yel.", "Senaior", and runs "SENATORDEEDS" together.
     */
    private function withReadableTitle(string $text): string
    {
        $text = preg_replace('/^[\s.,\'"`*_-]+/', '', $text);
        $text = preg_replace('/^[A-Za-z]\s+(?=(?:Sen|Del)\.|(?:Senator|Delegate)\b)/i', '', $text);
        $text = preg_replace('/^[a-z]\s+(?=[A-Z])/', '', $text);
        $text = preg_replace('/^(?:The\s+)?Honorable\s+/i', '', $text);
        $text = preg_replace('/^(?:D[ec][l|i1!]|Yel)\.\s*/i', 'Del. ', $text);
        $text = preg_replace('/^(SENATOR|DELEGATE)(?=[A-Z])/', '$1 ', $text);
        // A J before a period: "Senator]. Miller".
        $text = preg_replace('/\s*\]\./', ' J.', $text);

        $first = preg_split('/\s+/', $text)[0];
        foreach (['Senator', 'Delegate'] as $title) {
            if (levenshtein(strtolower($first), strtolower($title)) === 1) {
                return $title . substr($text, strlen($first));
            }
        }
        return $text;
    }

    private function withoutSuffix(string $name): string
    {
        do {
            $before = $name;
            $name = preg_replace(self::SUFFIX, '', $name);
        } while ($name !== $before);
        return $name;
    }

    /** @return list<string> */
    private function foldedWords(string $name): array
    {
        $folded = $this->nameMatcher->foldOcr($name);
        return $folded === '' ? [] : explode(' ', $folded);
    }

    /** The name folded as one word. */
    private function foldedRun(string $name): string
    {
        return $this->nameMatcher->foldOcr(preg_replace('/\s+/', '', $name));
    }

    /**
     * Whether the name ends in the person's surname and begins with their first initial.
     *
     * @param list<string> $words
     */
    private function surnameAndInitial(array $words, array $term): bool
    {
        $surname = $term['surname'];
        if ($surname === [] || count($words) <= count($surname)) {
            return false;
        }
        return array_slice($words, -count($surname)) === $surname
            && in_array(substr($words[0], 0, 1), $term['initials'], true);
    }

    /**
     * Upper-case words, without punctuation.
     *
     * @return list<string>
     */
    private function words(string $text): array
    {
        $text = preg_replace('/[^A-Za-z\s\'-]/', ' ', strtoupper($text));
        return array_values(array_filter(preg_split('/\s+/', $text), fn($w) => $w !== ''));
    }

    private function chamberOfTitle(?string $prefix): ?string
    {
        $prefix = strtolower(rtrim((string) $prefix, '.'));
        return match ($prefix) {
            'sen', 'senator' => 'senate',
            'del', 'delegate' => 'house',
            default => null,
        };
    }
}
