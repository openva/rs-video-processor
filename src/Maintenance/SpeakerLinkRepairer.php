<?php

namespace RichmondSunlight\VideoProcessor\Maintenance;

use PDO;
use RichmondSunlight\VideoProcessor\Analysis\Speakers\LegislatorDirectory;

/**
 * Corrects video_index rows that name, as the speaker, someone who held no
 * office on the video's date. Until December 2026 LegislatorDirectory matched
 * names against everyone who had ever served, so a name plate reading "DAVID
 * LEVY" in 2025 was taken for Glenn Davis, who left the House in 2024, and his
 * page showed it as his. Each such row is matched again, against the people in
 * office that day, and is linked to whoever matches, or to no one.
 *
 * Rows linked to someone who was in office are left as they are.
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

    public function __construct(private PDO $pdo, private LegislatorDirectory $legislators)
    {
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
            WHERE vi.file_id > :after AND ' . self::OUT_OF_OFFICE . '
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
        $stmt = $this->pdo->prepare('SELECT vi.id, vi.raw_text, vi.linked_id, f.date, f.chamber
            FROM video_index vi
            INNER JOIN files f ON f.id = vi.file_id
            WHERE vi.file_id = :file_id AND ' . self::OUT_OF_OFFICE . '
            ORDER BY vi.id');
        $stmt->execute([':file_id' => $fileId]);

        $changes = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $changes[] = [
                'id' => (int) $row['id'],
                'raw_text' => (string) $row['raw_text'],
                'from' => (int) $row['linked_id'],
                'to' => $this->legislators->matchId(
                    (string) $row['raw_text'],
                    substr((string) $row['date'], 0, 10),
                    $row['chamber'] !== null ? (string) $row['chamber'] : null
                ),
            ];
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
}
