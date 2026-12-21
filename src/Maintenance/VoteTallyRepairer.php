<?php

namespace RichmondSunlight\VideoProcessor\Maintenance;

use PDO;
use RichmondSunlight\VideoProcessor\Archive\ArchiveCaptions;
use RichmondSunlight\VideoProcessor\Transcripts\VoteTally;

/**
 * Corrects the vote tallies in transcripts stored before TranscriptWriter did (December
 * 2026): "Eyes 39 knows zero" becomes "Ayes 39, nos 0" (see VoteTally). Rows are changed in
 * place, so the website's speaker matches (legislator_id, new_speaker) stay on them, and
 * files.webvtt and files.transcript are corrected the same way, line by line. A corrected
 * transcript is left as it is, so this is safe to rerun.
 */
class VoteTallyRepairer
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Videos with a stored transcript, after $afterId, by ID.
     *
     * @return list<int>
     */
    public function candidates(int $afterId, int $batchSize): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT f.id FROM files f
             WHERE f.id > :after
               AND EXISTS (SELECT 1 FROM video_transcript vt WHERE vt.file_id = f.id)
             ORDER BY f.id LIMIT ' . max(1, $batchSize)
        );
        $stmt->execute([':after' => $afterId]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** How many of this video's transcript rows repair() would correct. */
    public function inspect(int $fileId): int
    {
        return count($this->corrections($fileId));
    }

    /**
     * Correct this video's rows, files.webvtt and files.transcript in one transaction, and
     * ask for an archived video's captions to be sent again.
     *
     * @return int the rows corrected
     */
    public function repair(int $fileId): int
    {
        $this->pdo->beginTransaction();
        try {
            $corrections = $this->corrections($fileId);
            if ($corrections === []) {
                $this->pdo->commit();
                return 0;
            }

            $update = $this->pdo->prepare('UPDATE video_transcript SET text = :text WHERE id = :id');
            foreach ($corrections as $id => $text) {
                $update->execute([':text' => $text, ':id' => $id]);
            }

            $stmt = $this->pdo->prepare('SELECT transcript, webvtt FROM files WHERE id = :id');
            $stmt->execute([':id' => $fileId]);
            $file = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['transcript' => null, 'webvtt' => null];
            $this->pdo->prepare('UPDATE files SET transcript = :transcript, webvtt = :webvtt, date_modified = CURRENT_TIMESTAMP WHERE id = :id')
                ->execute([
                    ':transcript' => $file['transcript'] === null ? null : VoteTally::fix((string) $file['transcript']),
                    ':webvtt' => $file['webvtt'] === null ? null : $this->fixWebVtt((string) $file['webvtt']),
                    ':id' => $fileId,
                ]);
            ArchiveCaptions::requestIfArchived($this->pdo, $fileId);

            $this->pdo->commit();
            return count($corrections);
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * The corrected text of each row that has a tally to correct.
     *
     * @return array<int,string> by row ID
     */
    private function corrections(int $fileId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, text FROM video_transcript WHERE file_id = :id ORDER BY id');
        $stmt->execute([':id' => $fileId]);
        $corrections = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $fixed = VoteTally::fix((string) $row['text']);
            if ($fixed !== $row['text']) {
                $corrections[(int) $row['id']] = $fixed;
            }
        }
        return $corrections;
    }

    /** Each cue's text corrected as its row is; the timing lines are left alone. */
    private function fixWebVtt(string $webvtt): string
    {
        $lines = explode("\n", $webvtt);
        foreach ($lines as $i => $line) {
            if (!str_contains($line, '-->')) {
                $lines[$i] = VoteTally::fix($line);
            }
        }
        return implode("\n", $lines);
    }
}
