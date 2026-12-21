<?php

namespace RichmondSunlight\VideoProcessor\Transcripts;

use DateTimeImmutable;
use PDO;
use RichmondSunlight\VideoProcessor\Archive\ArchiveCaptions;
use RuntimeException;

class TranscriptWriter
{
    /** @var (\Closure(): PDO)|null */
    private ?\Closure $pdoFactory;

    public function __construct(
        private PDO $pdo,
        ?\Closure $pdoFactory = null
    ) {
        $this->pdoFactory = $pdoFactory;
    }

    /**
     * Get a fresh PDO connection if a factory is available.
     * Called before the first DB operation of each job to avoid
     * "MySQL server has gone away" after long OpenAI transcription.
     */
    public function reconnect(): void
    {
        if ($this->pdoFactory) {
            $this->pdo = ($this->pdoFactory)();
        }
    }

    /**
     * @param array<int,array{start:float,end:float,text:string}> $segments
     * @param string|null $alignment files.caption_alignment (see CaptionAlignment::status());
     *        null leaves caption_alignment and caption_offset as they are
     * @param float|null $offset files.caption_offset: the seconds subtracted from the captions
     */
    public function write(int $fileId, array $segments, ?string $alignment = null, ?float $offset = null): void
    {
        if (empty($segments)) {
            return;
        }
        foreach ($segments as $i => $segment) {
            $segments[$i]['text'] = VoteTally::fix(self::sanitizeForUtf8mb3($segment['text']));
        }
        $now = new DateTimeImmutable('now');
        $this->pdo->beginTransaction();

        $delete = $this->pdo->prepare('DELETE FROM video_transcript WHERE file_id = :id');
        $delete->execute([':id' => $fileId]);

        // Insert segments into video_transcript table
        $stmt = $this->pdo->prepare('INSERT INTO video_transcript (file_id, text, time_start, time_end, new_speaker, legislator_id, date_created) VALUES (:file_id, :text, :start, :end, :new_speaker, NULL, :created)');
        foreach ($segments as $segment) {
            try {
                $stmt->execute([
                    ':file_id' => $fileId,
                    // The column is TINYTEXT: 255 bytes. Cut on a character boundary.
                    ':text' => mb_strcut($segment['text'], 0, 255, 'UTF-8'),
                    ':start' => $this->formatTime($segment['start']),
                    ':end' => $this->formatTime($segment['end']),
                    ':new_speaker' => 'n',
                    ':created' => $now->format('Y-m-d H:i:s'),
                ]);
            } catch (\Throwable $e) {
                throw new RuntimeException(
                    sprintf('Failed to insert transcript segment for file #%d: %s', $fileId, $segment['text']),
                    0,
                    $e
                );
            }
        }

        // Update files table with transcript and webvtt
        $transcript = self::generatePlainText($segments);
        $webvtt = self::generateWebVtt($segments);

        $updateStmt = $this->pdo->prepare('UPDATE files SET transcript = :transcript, webvtt = :webvtt, date_modified = CURRENT_TIMESTAMP WHERE id = :id');
        $updateStmt->execute([
            ':transcript' => $transcript,
            ':webvtt' => $webvtt,
            ':id' => $fileId,
        ]);

        // The webvtt just written no longer says whether it came from captions
        // or from Whisper, or whether it was moved; these columns do.
        if ($alignment !== null) {
            $this->pdo->prepare('UPDATE files SET caption_alignment = :alignment, caption_offset = :offset WHERE id = :id')
                ->execute([':alignment' => $alignment, ':offset' => $offset, ':id' => $fileId]);
        }

        // An archived video's Internet Archive item still has the old captions, or none.
        ArchiveCaptions::requestIfArchived($this->pdo, $fileId);

        $this->pdo->commit();
    }

    private function formatTime(float $seconds): string
    {
        $totalSeconds = max((int) round($seconds), 0);
        $hours = intdiv($totalSeconds, 3600);
        $minutes = intdiv($totalSeconds % 3600, 60);
        $secs = $totalSeconds % 60;
        return sprintf('%02d:%02d:%02d', $hours, $minutes, $secs);
    }

    /**
     * @param array<int,array{start:float,end:float,text:string}> $segments
     */
    public static function generatePlainText(array $segments): string
    {
        $lines = [];
        foreach ($segments as $segment) {
            $lines[] = trim($segment['text']);
        }
        return implode(' ', $lines);
    }

    /**
     * @param array<int,array{start:float,end:float,text:string}> $segments
     */
    public static function generateWebVtt(array $segments): string
    {
        $lines = ["WEBVTT", ""];
        foreach ($segments as $segment) {
            $start = self::formatWebVttTime($segment['start']);
            $end = self::formatWebVttTime($segment['end']);
            $lines[] = sprintf('%s --> %s', $start, $end);
            $lines[] = trim($segment['text']);
            $lines[] = '';
        }
        return implode("\n", $lines);
    }

    private static function formatWebVttTime(float $seconds): string
    {
        // Rounded, not truncated: 4154.789 is 4154.78899… as a float.
        $totalMillis = (int) round(max($seconds, 0) * 1000);
        $totalSeconds = intdiv($totalMillis, 1000);
        return sprintf(
            '%02d:%02d:%02d.%03d',
            intdiv($totalSeconds, 3600),
            intdiv($totalSeconds % 3600, 60),
            $totalSeconds % 60,
            $totalMillis % 1000
        );
    }

    /**
     * Production columns (video_transcript.text, files.transcript, files.webvtt)
     * are utf8mb3, which rejects 4-byte Unicode (emoji, supplementary planes),
     * malformed UTF-8, and null bytes. Malformed byte sequences are repaired
     * (replaced with substitute characters) first — otherwise the /u regex below
     * returns null on ill-formed input and silently strips nothing — then 4-byte
     * characters and null bytes are removed so one emoji can't poison a
     * transcript forever.
     */
    public static function sanitizeForUtf8mb3(string $text): string
    {
        // Repair/replace ill-formed byte sequences first, so the /u regex below
        // never fails on malformed input and silently no-ops. Malformed bytes are
        // also rejected by MySQL's utf8mb3 validation, so this must run regardless.
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $text = (string) preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $text);
        return str_replace("\0", '', $text);
    }
}
