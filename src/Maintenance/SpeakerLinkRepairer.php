<?php

namespace RichmondSunlight\VideoProcessor\Maintenance;

use PDO;
use RichmondSunlight\VideoProcessor\Analysis\Speakers\LegislatorDirectory;
use RichmondSunlight\VideoProcessor\Resolution\SurnameResemblance;

/**
 * Corrects video_index rows that name, as the speaker, someone who held no
 * office on the video's date. Until December 2026 LegislatorDirectory matched
 * names against everyone who had ever served, so a chyron reading "DAVID
 * LEVY" in 2025 was taken for Glenn Davis, who left the House in 2024, and his
 * page showed it as his. Each such row is matched again, against the people in
 * office that day, and is linked to whoever matches, or to no one.
 *
 * Rows linked to someone who was in office are left as they are, unless
 * $everyLink is set. Then they are matched again too, because links made
 * before December 2026 to people in office could be just as wrong: "WILLIAMS
 * GRAVES" (Angelia Williams Graves) as Wren Williams, "Senator McWaters" as
 * Frank Wagner, committee staff on the House microphone label ("Hatcher") as
 * Vivian Watts, and "Delegate Cole" as Josh Cole though Nicole Cole sat too:
 * about 1,500 rows. Such a row is linked to whoever LegislatorDirectory finds
 * instead, or, where it finds no one, unlinked if the text can't name the
 * person (SurnameResemblance) or names two people equally. Otherwise it is
 * left alone: about 16,000 links from older chyrons ("Del. Algie T. Howell. Jr.
 * Norfolk (D-90)") are right, though LegislatorDirectory can't read them.
 */
class SpeakerLinkRepairer
{
    private const OUT_OF_OFFICE = "vi.type = 'legislator' AND vi.ignored != 'y' AND vi.linked_id IS NOT NULL
        AND NOT EXISTS (
            SELECT 1 FROM terms t
            WHERE t.person_id = vi.linked_id
              AND t.date_started <= f.date
              AND (t.date_ended IS NULL OR t.date_ended >= f.date)
        )";

    private const EVERY_LINK = "vi.type = 'legislator' AND vi.ignored != 'y' AND vi.linked_id IS NOT NULL";

    /** @var array<int, array<string, mixed>> people rows by id */
    private array $people = [];

    public function __construct(private PDO $pdo, private LegislatorDirectory $legislators, private bool $everyLink = false)
    {
    }

    private function scope(): string
    {
        return $this->everyLink ? self::EVERY_LINK : self::OUT_OF_OFFICE;
    }

    /**
     * The next videos, by file ID, with a speaker linked to someone out of office.
     *
     * @return list<int>
     */
    public function candidates(int $afterFileId, int $limit): array
    {
        $stmt = $this->pdo->prepare('SELECT DISTINCT vi.file_id
            FROM video_index vi
            INNER JOIN files f ON f.id = vi.file_id
            WHERE vi.file_id > :after AND ' . $this->scope() . '
            ORDER BY vi.file_id
            LIMIT ' . max(1, $limit));
        $stmt->execute([':after' => $afterFileId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * What repair() would change in a video, without changing it.
     *
     * @return list<array{id:int, raw_text:string, from:int, to:?int}>
     */
    public function inspect(int $fileId): array
    {
        $stmt = $this->pdo->prepare('SELECT vi.id, vi.raw_text, vi.linked_id, f.date, f.chamber,
                EXISTS (
                    SELECT 1 FROM terms t
                    WHERE t.person_id = vi.linked_id
                      AND t.date_started <= f.date
                      AND (t.date_ended IS NULL OR t.date_ended >= f.date)
                ) AS in_office
            FROM video_index vi
            INNER JOIN files f ON f.id = vi.file_id
            WHERE vi.file_id = :file_id AND ' . $this->scope() . '
            ORDER BY vi.id');
        $stmt->execute([':file_id' => $fileId]);

        $changes = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $from = (int) $row['linked_id'];
            $ids = $this->legislators->matchIds(
                (string) $row['raw_text'],
                substr((string) $row['date'], 0, 10),
                $row['chamber'] !== null ? (string) $row['chamber'] : null
            );
            $to = count($ids) === 1 ? $ids[0] : null;
            if ($to === $from) {
                continue;
            }
            if ((bool) $row['in_office'] && !$this->wrongInOffice($row, $from, $ids)) {
                continue;
            }
            $changes[] = ['id' => (int) $row['id'], 'raw_text' => (string) $row['raw_text'], 'from' => $from, 'to' => $to];
        }
        return $changes;
    }

    /**
     * @return list<array{id:int, raw_text:string, from:int, to:?int}> the changes made
     */
    public function repair(int $fileId): array
    {
        $changes = $this->inspect($fileId);
        if ($changes === []) {
            return [];
        }

        $update = $this->pdo->prepare('UPDATE video_index SET linked_id = :to WHERE id = :id');
        $this->pdo->beginTransaction();
        try {
            foreach ($changes as $change) {
                $update->execute([':to' => $change['to'], ':id' => $change['id']]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $changes;
    }

    /**
     * Whether a link to someone then in office is plainly wrong, given what
     * LegislatorDirectory finds for its text now.
     *
     * Today's matcher reads older chyrons badly ("Robert G. Marshall" as Daniel
     * Marshall, "Senator J. Miller (D) Newport News" as Paula Miller), so where
     * the text could name the stored person, only the chamber can overrule it:
     * "WILLIAMS GRAVES" in a Senate committee is the senator, not Wren
     * Williams of the House. And a tie unlinks only a bare title and surname
     * ("Delegate Cole"), not a longer chyron the matcher couldn't place; nor is a
     * chyron with a party and district unlinked for a garbled surname.
     *
     * @param array{raw_text:string, date:string, chamber:?string} $row
     * @param list<int> $ids LegislatorDirectory's best matches
     */
    private function wrongInOffice(array $row, int $from, array $ids): bool
    {
        $text = (string) $row['raw_text'];
        $couldBeThem = SurnameResemblance::namesPerson($text, $this->person($from));
        if (count($ids) === 1) {
            return !$couldBeThem || $this->sat($ids[0], $row) && !$this->sat($from, $row);
        }
        if (count($ids) > 1) {
            return $this->bareTitleAndSurname($text);
        }
        // A party and district ("(R-20)", "(D80)", OCR's "(0-41)") marks a legislator's
        // chyron whose surname OCR garbled ("Dickie Be Slaunlon"); committee staff have none.
        return !$couldBeThem && !preg_match('/\(\s*[RDI0]\s*(?:\)|[-\x{2013}]?\s*\d)/u', $text);
    }

    private function bareTitleAndSurname(string $text): bool
    {
        $words = preg_split('/\s+/', trim(preg_replace('/^(delegate|del|senator|sen)\b\.?/i', '', trim($text))));
        return count(array_filter($words, fn($w) => preg_match('/[A-Za-z]{2}/', $w))) <= 1;
    }

    /**
     * Whether the person sat in the video's chamber on its date.
     *
     * @param array{date:string, chamber:?string} $row
     */
    private function sat(int $personId, array $row): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM terms
            WHERE person_id = :id AND chamber = :chamber AND date_started <= :started
              AND (date_ended IS NULL OR date_ended >= :ended)
            LIMIT 1');
        $date = substr((string) $row['date'], 0, 10);
        $stmt->execute([':id' => $personId, ':chamber' => strtolower((string) $row['chamber']), ':started' => $date, ':ended' => $date]);
        return (bool) $stmt->fetchColumn();
    }

    /** @return array<string, mixed> the people row, or an empty one */
    private function person(int $personId): array
    {
        if ($this->people === []) {
            // *, not the columns by name: people.alternate_names may not be there yet.
            foreach ($this->pdo->query('SELECT * FROM people', PDO::FETCH_ASSOC) as $row) {
                $this->people[(int) $row['id']] = $row;
            }
        }
        return $this->people[$personId] ?? [];
    }
}
