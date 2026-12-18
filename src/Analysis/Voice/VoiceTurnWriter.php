<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Voice;

use PDO;

/**
 * Stores a video's voice turns, replacing whatever it had.
 */
final class VoiceTurnWriter
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @param list<VoiceTurn> $turns
     */
    public function replace(int $fileId, array $turns, string $now): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE FROM voice_turns WHERE file_id = ?')->execute([$fileId]);
            $insert = $this->pdo->prepare('INSERT INTO voice_turns
                (file_id, person_id, start_seconds, end_seconds, similarity, date_created)
                VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($turns as $turn) {
                $insert->execute([$fileId, $turn->personId, $turn->start, $turn->end, round($turn->similarity, 3), $now]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
}
