<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Speakers;

use PDO;
use RichmondSunlight\VideoProcessor\Resolution\FuzzyMatcher\NameMatcher;
use RichmondSunlight\VideoProcessor\Resolution\NonNameText;

/**
 * Matches a speaker's name, from a name plate or an official speaker list, to
 * people.id.
 *
 * Only people in office on the video's date are considered: matched against
 * everyone who ever served, name plates were taken for legislators long gone
 * ("DAVID LEVY" for Glenn Davis, who left in 2024). Legislators of either
 * chamber are considered, because they testify on their bills before the
 * other chamber's committees; the chamber (the speaker's title, or else the
 * video's) only decides between names that match equally well.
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

    /** @var list<array{id:int, names:list<string>, surname:list<string>, initials:list<string>, chamber:string, started:string, ended:?string}> */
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
        $sql = 'SELECT p.id, p.name, p.name_formal, t.chamber, t.date_started, t.date_ended
                FROM people p
                INNER JOIN terms t ON t.person_id = p.id';
        foreach ($this->pdo->query($sql, PDO::FETCH_ASSOC) as $row) {
            // people.name is "Last, First"; name_formal is "First M. Last".
            $names = array_values(array_unique(array_filter([
                $this->nameMatcher->pivotCommaName(trim((string) $row['name'])),
                trim((string) ($row['name_formal'] ?? '')),
            ])));
            [$surname, $first] = array_pad(array_map('trim', explode(',', (string) $row['name'], 2)), 2, '');
            $formal = preg_split('/\s+/', trim((string) ($row['name_formal'] ?? '')));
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
                'started' => (string) $row['date_started'],
                'ended' => $row['date_ended'] !== null ? (string) $row['date_ended'] : null,
            ];
        }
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
        $words = $this->words($extracted['cleaned']);
        $chamber = $this->chamberOfTitle($extracted['prefix']) ?? ($chamber !== null ? strtolower($chamber) : null);

        // Each person's best score, and whether they sat in the chamber.
        $scores = [];
        foreach ($this->terms as $term) {
            if ($term['started'] > $date || ($term['ended'] !== null && $term['ended'] < $date)) {
                continue;
            }
            $score = 0.0;
            foreach ($term['names'] as $candidate) {
                $score = max($score, $this->nameMatcher->calculateNameScore(
                    $extracted['cleaned'],
                    $candidate,
                    $extracted['tokens']
                ));
            }
            if ($score < self::MIN_SCORE && $this->surnameAndInitial($words, $term)) {
                $score = self::SURNAME_AND_INITIAL_SCORE;
            }
            if ($score < self::MIN_SCORE) {
                continue;
            }
            // Someone can hold two terms on one date: the day one ends and the next begins.
            $previous = $scores[$term['id']] ?? ['score' => 0.0, 'inChamber' => false];
            $scores[$term['id']] = [
                'score' => max($previous['score'], $score),
                'inChamber' => $previous['inChamber'] || $term['chamber'] === $chamber,
            ];
        }
        if ($scores === []) {
            return [];
        }

        $top = max(array_column($scores, 'score'));
        $best = array_keys(array_filter($scores, fn($s) => $s['score'] === $top));
        if (count($best) > 1) {
            $inChamber = array_values(array_filter($best, fn($id) => $scores[$id]['inChamber']));
            // Neither in the chamber: still a tie between them all.
            $best = $inChamber !== [] ? $inChamber : $best;
        }
        sort($best);
        return array_values($best);
    }

    /**
     * The name alone, from the text of a name plate or a speaker list.
     */
    private function clean(string $text): string
    {
        // Plates before 2020 have a second line, "(R) James City" or "Lynchburg (R23)",
        // which is no part of the name, and nor is a party that follows it on one
        // line. A nickname in parentheses, "C. E. (Cliff) Hayes", is.
        $text = preg_split('/[\r\n]+/', trim($text))[0];
        $text = preg_replace('/\s*\((?![A-Z][a-z]).*$/', '', $text);

        // OCR leaves out the space after an initial ("JEREMY S.MCPIKE").
        $text = preg_replace('/\.(?=[A-Za-z])/', '. ', $text);

        // And reads specks after the name as a stray mark or a few lowercase
        // letters ("LOCKE -", "FAVOLA a").
        $tokens = preg_split('/\s+/', trim($text));
        while (count($tokens) > 1 && preg_match('/^([a-z]{1,3}|[^A-Za-z]+)$/', end($tokens))) {
            array_pop($tokens);
        }
        return implode(' ', $tokens);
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
