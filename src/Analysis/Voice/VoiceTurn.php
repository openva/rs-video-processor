<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Voice;

/**
 * A stretch of a video in which the voice is one person's, in seconds.
 * The similarity is the mean over the 10-second stretches that named them.
 */
final class VoiceTurn
{
    public function __construct(
        public readonly int $personId,
        public readonly int $start,
        public readonly int $end,
        public readonly float $similarity
    ) {
    }
}
