<?php

namespace RichmondSunlight\VideoProcessor\Resolution;

use PDO;

/**
 * Resolves raw_text → linked_id by looking up the accumulated history of
 * previously resolved entries in video_index.
 *
 * Only past matches that are possible on the video's date count: legislators then in office,
 * and bills a video that day can show (SessionCalendar). Of those, there must be ≥3, and ≥80%
 * must agree. Counting every past match first let years of history outvote the present: "HB277"
 * meant 2019's HB 277 thousands of times, and "Delegate Davis" meant Glenn Davis for a decade.
 *
 * A past link to a legislator counts only if the text has a word resembling their surname (an
 * OCR misreading will do: SurnameResemblance). Committee staff on the House microphone label ("Paules", "Hatcher")
 * were once linked to legislators they don't resemble, and the history then linked every new
 * one the same way: in December 2026, about 320 rows of 2026 alone.
 */
class HistoricalRawTextLookup
{
    private const MIN_OCCURRENCES = 3;
    private const MIN_MAJORITY_FRACTION = 0.80;
    private const CONFIDENCE = 65.0;

    private SessionCalendar $calendar;

    public function __construct(private PDO $pdo, ?SessionCalendar $calendar = null)
    {
        $this->calendar = $calendar ?? new SessionCalendar($pdo);
    }

    /**
     * @param string|null $date The video's date, YYYY-MM-DD
     * @return array{id: int, name?: string, number?: string, confidence: float}|null
     */
    public function lookup(string $rawText, string $type, ?string $date): ?array
    {
        if ($date === null || $date === '' || !in_array($type, ['legislator', 'bill'], true)) {
            return null;
        }
        $date = substr($date, 0, 10);
        if ($type === 'legislator' && NonNameText::matches($rawText)) {
            return null;
        }
        if ($type === 'bill' && ChyronIgnoreList::default()->ignoresBill($rawText)) {
            return null;
        }

        $rows = array_values(array_filter(
            $this->fetchHistoricalMatches($rawText, $type),
            fn($row) => $type === 'bill'
                ? $this->calendar->isInPlay((int) $row['linked_id'], $date)
                : $this->inOffice((int) $row['linked_id'], $date) && $this->namesThem($rawText, (int) $row['linked_id'])
        ));
        $linkedId = $this->pickConsensusId($rows);

        if ($linkedId === null) {
            return null;
        }

        return $type === 'bill' ? $this->billResult($linkedId) : $this->legislatorResult($linkedId);
    }

    /**
     * @return list<array{linked_id: int, cnt: int}>
     */
    private function fetchHistoricalMatches(string $rawText, string $type): array
    {
        $stmt = $this->pdo->prepare('
            SELECT linked_id, COUNT(*) AS cnt
            FROM video_index
            WHERE raw_text = :raw_text
              AND type = :type
              AND linked_id IS NOT NULL
              AND ignored != \'y\'
            GROUP BY linked_id
            ORDER BY cnt DESC
        ');
        $stmt->execute([':raw_text' => $rawText, ':type' => $type]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Returns the consensus linked_id if ≥MIN_OCCURRENCES total and the top
     * candidate holds ≥MIN_MAJORITY_FRACTION of all matches. Returns null otherwise.
     */
    private function pickConsensusId(array $rows): ?int
    {
        if (empty($rows)) {
            return null;
        }

        $total = array_sum(array_column($rows, 'cnt'));
        if ($total < self::MIN_OCCURRENCES) {
            return null;
        }

        $topCount = (int) $rows[0]['cnt'];
        if ($topCount < self::MIN_MAJORITY_FRACTION * $total) {
            return null;
        }

        return (int) $rows[0]['linked_id'];
    }

    /**
     * Whether the text could name the person at all, by their name or an alternate one
     * (SurnameResemblance).
     */
    private function namesThem(string $rawText, int $personId): bool
    {
        // *, not the columns by name: people.alternate_names may not be there yet.
        $stmt = $this->pdo->prepare('SELECT * FROM people WHERE id = :id');
        $stmt->execute([':id' => $personId]);
        $person = $stmt->fetch(PDO::FETCH_ASSOC);
        return $person !== false && SurnameResemblance::namesPerson($rawText, $person);
    }

    private function inOffice(int $personId, string $date): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM terms
            WHERE person_id = :id AND date_started <= :started
              AND (date_ended IS NULL OR date_ended >= :ended)
            LIMIT 1');
        $stmt->execute([':id' => $personId, ':started' => $date, ':ended' => $date]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * @return array{id: int, name: string, confidence: float}|null
     */
    private function legislatorResult(int $personId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT name FROM people WHERE id = :id');
        $stmt->execute([':id' => $personId]);
        $name = $stmt->fetchColumn();
        return $name === false ? null : ['id' => $personId, 'name' => (string) $name, 'confidence' => self::CONFIDENCE];
    }

    /**
     * @return array{id: int, number: string, confidence: float}|null
     */
    private function billResult(int $billId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT number FROM bills WHERE id = :id');
        $stmt->execute([':id' => $billId]);
        $number = $stmt->fetchColumn();
        return $number === false ? null : ['id' => $billId, 'number' => (string) $number, 'confidence' => self::CONFIDENCE];
    }
}
