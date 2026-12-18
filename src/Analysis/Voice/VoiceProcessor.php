<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Voice;

use PDO;
use RichmondSunlight\VideoProcessor\Transcripts\AudioExtractor;
use RuntimeException;

/**
 * The voice stage for one video: its voice numbers (from the bucket, or
 * computed from its audio and then kept there), matched against the voiceprints
 * of everyone in office that day, written as voice turns.
 */
class VoiceProcessor
{
    /** @var array<int, list<float>>|null */
    private ?array $prints = null;

    public function __construct(
        private PDO $pdo,
        private VoiceWindowStorage $store,
        private AudioExtractor $audio,
        private VoiceWindowComputer $computer,
        private VoiceprintStore $voiceprints,
        private VoiceTurnWriter $writer,
        private float $minSimilarity
    ) {
    }

    /** @return int turns written */
    public function process(int $fileId): int
    {
        $file = $this->pdo->prepare('SELECT path, date FROM files WHERE id = ?');
        $file->execute([$fileId]);
        $row = $file->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException("No file #{$fileId}.");
        }

        $windows = $this->store->get($fileId) ?? $this->compute($fileId, (string) $row['path']);
        $this->prints ??= $this->voiceprints->load();
        $scores = VoiceMatcher::scoreBins($windows, $this->prints, $this->candidates((string) $row['date']));
        $turns = VoiceMatcher::turns($scores, $this->minSimilarity);
        $this->writer->replace($fileId, $turns, gmdate('Y-m-d H:i:s'));

        return count($turns);
    }

    private function compute(int $fileId, string $path): VoiceWindows
    {
        $audio = $this->audio->extractLossless($path);
        try {
            $bytes = $this->computer->compute($audio);
        } finally {
            @unlink($audio);
        }
        $windows = VoiceWindows::fromBytes($bytes);
        $this->store->put($fileId, $bytes);

        return $windows;
    }

    /**
     * Everyone with a term covering the date, either chamber: legislators
     * testify before the other chamber's committees (as LegislatorDirectory).
     *
     * @return list<int>
     */
    private function candidates(string $date): array
    {
        $stmt = $this->pdo->prepare('SELECT DISTINCT person_id FROM terms
            WHERE date_started <= :date AND (date_ended IS NULL OR date_ended >= :date)');
        $stmt->execute([':date' => substr($date, 0, 10)]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}
