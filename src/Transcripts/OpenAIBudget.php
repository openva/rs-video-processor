<?php

namespace RichmondSunlight\VideoProcessor\Transcripts;

use PDO;

/**
 * Our own monthly limit on what is spent on OpenAI, below the account's
 * spending cap (which stays, set higher, as a backstop: OpenAIQuotaExceeded).
 *
 * OpenAITranscriber records the audio it sends in openai_usage. Once this
 * month's total reaches the budget, videos without captions, each transcribed
 * in full at $0.36 an hour, wait for next month (TranscriptJobQueue,
 * TranscriptProcessor), while videos with captions, about $0.06 each for the
 * timing samples, go on being processed. So spending can pass the budget a
 * little, on captioned videos and on the request that crosses it.
 */
final class OpenAIBudget
{
    /** Whisper's price, $0.006 a minute of audio (December 2026). */
    public const DOLLARS_PER_SECOND = 0.006 / 60;

    /** The monthly budget in dollars, unless OPENAI_MONTHLY_BUDGET is defined. */
    public const MONTHLY_DOLLARS = 20.0;

    /** @var PDO|callable():PDO */
    private $connection;

    /**
     * @param PDO|callable():PDO $connection a factory is called for each query,
     *        since transcription keeps a connection idle long enough to time out
     */
    public function __construct(PDO|callable $connection, private float $monthlyDollars = self::MONTHLY_DOLLARS)
    {
        $this->connection = $connection;
    }

    /** The budget as configured: OPENAI_MONTHLY_BUDGET if defined, else MONTHLY_DOLLARS. */
    public static function configured(PDO|callable $connection): self
    {
        $dollars = defined('OPENAI_MONTHLY_BUDGET') ? (float) constant('OPENAI_MONTHLY_BUDGET') : self::MONTHLY_DOLLARS;

        return new self($connection, $dollars);
    }

    public function monthlyDollars(): float
    {
        return $this->monthlyDollars;
    }

    /**
     * Record audio sent to OpenAI. The money is spent by now, so a failure to
     * record it must not fail the job, which would then be paid for again:
     * it is logged instead, and the account's cap remains as the backstop.
     */
    public function record(float $seconds, ?int $now = null): void
    {
        $now ??= time();
        try {
            $this->pdo()->prepare('INSERT INTO openai_usage (seconds, dollars, date_created) VALUES (:seconds, :dollars, :now)')
                ->execute([
                    ':seconds' => round($seconds, 2),
                    ':dollars' => round($seconds * self::DOLLARS_PER_SECOND, 4),
                    ':now' => gmdate('Y-m-d H:i:s', $now),
                ]);
        } catch (\PDOException $e) {
            error_log(sprintf('Could not record %.0f seconds of audio sent to OpenAI: %s', $seconds, $e->getMessage()));
        }
    }

    /**
     * Dollars spent this calendar month (UTC). If spending can't be read (as
     * before openai_usage is created), 0, so the pipeline and PendingWork go
     * on as they did before there was a budget.
     */
    public function spentThisMonth(?int $now = null): float
    {
        $now ??= time();
        try {
            $stmt = $this->pdo()->prepare('SELECT COALESCE(SUM(dollars), 0) FROM openai_usage WHERE date_created >= :start');
            $stmt->execute([':start' => gmdate('Y-m-01 00:00:00', $now)]);
        } catch (\PDOException $e) {
            error_log('Could not read this month\'s OpenAI spending: ' . $e->getMessage());
            return 0.0;
        }

        return (float) $stmt->fetchColumn();
    }

    public function reached(?int $now = null): bool
    {
        return $this->spentThisMonth($now) >= $this->monthlyDollars;
    }

    /** The start of next month (UTC), when the budget starts again. */
    public static function nextMonth(int $now): int
    {
        return gmmktime(0, 0, 0, (int) gmdate('n', $now) + 1, 1, (int) gmdate('Y', $now));
    }

    private function pdo(): PDO
    {
        return $this->connection instanceof PDO ? $this->connection : ($this->connection)();
    }
}
