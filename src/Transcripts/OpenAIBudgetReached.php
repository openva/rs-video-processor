<?php

namespace RichmondSunlight\VideoProcessor\Transcripts;

use RichmondSunlight\VideoProcessor\Jobs\NotReadyYet;

/**
 * This month's OpenAI budget (OpenAIBudget) is spent, and the video would have
 * to be transcribed in full. It waits for next month. Unlike
 * OpenAIQuotaExceeded, this is not a wait for every job: videos with captions
 * go on being processed.
 */
class OpenAIBudgetReached extends NotReadyYet
{
    public function __construct(float $spent, float $budget, ?int $now = null)
    {
        $now ??= time();
        $resumesAt = OpenAIBudget::nextMonth($now);
        parent::__construct(
            sprintf(
                'This month\'s OpenAI budget is spent ($%.2f of $%.2f), and this video has no captions to work from. It waits until %s UTC.',
                $spent,
                $budget,
                gmdate('Y-m-d H:i', $resumesAt)
            ),
            $resumesAt - $now
        );
    }
}
