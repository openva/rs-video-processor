<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Voice;

use PDO;

/**
 * Each legislator's (and official's) voiceprint: 192 numbers, stored as
 * little-endian float32 in voiceprints.vector. Rebuilt all at once.
 */
final class VoiceprintStore
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @param array<int, list<float>> $prints
     * @param array<int,int> $windows
     * @param array<int,int> $videos
     */
    public function replaceAll(array $prints, array $windows, array $videos, string $builtAt): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('DELETE FROM voiceprints');
            $insert = $this->pdo->prepare('INSERT INTO voiceprints (person_id, vector, windows, videos, built_at)
                VALUES (:person, :vector, :windows, :videos, :built)');
            foreach ($prints as $person => $vector) {
                $insert->bindValue(':person', $person, PDO::PARAM_INT);
                $insert->bindValue(':vector', pack('g*', ...$vector), PDO::PARAM_LOB);
                $insert->bindValue(':windows', $windows[$person] ?? 0, PDO::PARAM_INT);
                $insert->bindValue(':videos', $videos[$person] ?? 0, PDO::PARAM_INT);
                $insert->bindValue(':built', $builtAt);
                $insert->execute();
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * @return array<int, list<float>> by person id, in id order
     */
    public function load(): array
    {
        $prints = [];
        foreach ($this->pdo->query('SELECT person_id, vector FROM voiceprints ORDER BY person_id') as $row) {
            $vector = is_resource($row['vector']) ? stream_get_contents($row['vector']) : $row['vector'];
            $prints[(int) $row['person_id']] = array_values(unpack('g*', (string) $vector));
        }

        return $prints;
    }

    public function lastBuilt(): ?string
    {
        $built = $this->pdo->query('SELECT MAX(built_at) FROM voiceprints')->fetchColumn();

        return $built === null || $built === false ? null : (string) $built;
    }
}
