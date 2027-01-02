<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Voice;

/**
 * Whose voice each 10-second stretch of a video is, and the turns that makes.
 * Ported from experiments/voiceprint/vp/identify.py (bin_average_scores,
 * turns_from_bins), where these choices were measured.
 */
final class VoiceMatcher
{
    public const BIN = 10;
    /** A stretch with less speech than this is silence. */
    public const MIN_SPEECH_SECONDS = 3;
    public const WINDOW = 3;
    public const UNKNOWN = -1;
    private const SILENCE = -2;
    /**
     * How close a voice must be to a voiceprint to be named, unless
     * VOICE_MIN_SIMILARITY is defined. Calibrated by listening
     * (experiments/voiceprint/): raise it rather than lower it.
     */
    public const MIN_SIMILARITY = 0.53;

    /** The cutoff as configured: VOICE_MIN_SIMILARITY if defined, else MIN_SIMILARITY. */
    public static function minSimilarity(): float
    {
        return defined('VOICE_MIN_SIMILARITY') ? (float) constant('VOICE_MIN_SIMILARITY') : self::MIN_SIMILARITY;
    }

    /**
     * Each stretch's closest voiceprint, from the mean of the stretch's windows'
     * numbers: null for silence; [UNKNOWN, -1.0] for speech with no window to
     * judge or no voiceprint to compare; else [person id, similarity]. A window
     * belongs to the stretch holding its middle. Officials (ids at or below
     * Officials::FIRST) are always candidates.
     *
     * @param array<int, list<float>> $prints unit vectors
     * @param list<int> $candidates
     * @return list<?array{0:int,1:float}>
     */
    public static function scoreBins(VoiceWindows $w, array $prints, array $candidates): array
    {
        $allowed = array_flip($candidates);
        $people = array_filter(
            $prints,
            static fn(int $id): bool => isset($allowed[$id]) || $id <= Officials::FIRST,
            ARRAY_FILTER_USE_KEY
        );

        $byBin = [];
        foreach ($w->starts as $i => $start) {
            $byBin[(int) floor(($start + self::WINDOW / 2) / self::BIN)][] = $i;
        }

        $bins = (int) ceil($w->seconds() / self::BIN);
        $out = [];
        for ($b = 0; $b < $bins; $b++) {
            $speech = substr_count(substr($w->speech, $b * self::BIN, self::BIN), "\1");
            if ($speech < self::MIN_SPEECH_SECONDS) {
                $out[] = null;
                continue;
            }
            if (!$people || empty($byBin[$b])) {
                $out[] = [self::UNKNOWN, -1.0];
                continue;
            }
            $mean = self::mean(array_map(static fn(int $i): array => $w->vectors[$i], $byBin[$b]));
            $best = null;
            $bestSimilarity = -INF;
            foreach ($people as $id => $print) {
                $similarity = self::dot($mean, $print);
                if ($similarity > $bestSimilarity) {
                    [$best, $bestSimilarity] = [$id, $similarity];
                }
            }
            $out[] = [(int) $best, $bestSimilarity];
        }

        return $out;
    }

    /**
     * Runs of stretches naming one person, at or above the cutoff. A short run
     * (up to $bridge stretches) of anything between two runs of the same
     * person is theirs: a pause, a cough, a word from the chair.
     *
     * @param list<?array{0:int,1:float}> $scores
     * @return list<VoiceTurn>
     */
    public static function turns(array $scores, float $minSimilarity, int $bridge = 2): array
    {
        $labels = [];
        foreach ($scores as $score) {
            $labels[] = $score === null ? self::SILENCE
                : ($score[0] !== self::UNKNOWN && $score[1] >= $minSimilarity ? $score[0] : self::UNKNOWN);
        }

        $runs = self::runs($labels);
        for ($i = 1; $i < count($runs) - 1; $i++) {
            [$before, $mid, $after] = [$runs[$i - 1], $runs[$i], $runs[$i + 1]];
            if (
                $before[0] !== self::UNKNOWN && $before[0] !== self::SILENCE && $before[0] === $after[0]
                && $mid[2] - $mid[1] <= $bridge
            ) {
                for ($j = $mid[1]; $j < $mid[2]; $j++) {
                    $labels[$j] = $before[0];
                }
            }
        }

        $turns = [];
        foreach (self::runs($labels) as [$label, $from, $to]) {
            if ($label === self::UNKNOWN || $label === self::SILENCE) {
                continue;
            }
            $named = [];
            for ($j = $from; $j < $to; $j++) {
                if ($scores[$j] !== null && $scores[$j][0] === $label && $scores[$j][1] >= $minSimilarity) {
                    $named[] = $scores[$j][1];
                }
            }
            $similarity = $named ? round(array_sum($named) / count($named), 3) : 0.0;
            $turns[] = new VoiceTurn($label, $from * self::BIN, $to * self::BIN, $similarity);
        }

        return $turns;
    }

    /**
     * @param list<int> $labels
     * @return list<array{0:int,1:int,2:int}> [label, first bin, bin after the last]
     */
    private static function runs(array $labels): array
    {
        $runs = [];
        foreach ($labels as $i => $label) {
            $last = count($runs) - 1;
            if ($last >= 0 && $runs[$last][0] === $label) {
                $runs[$last][2] = $i + 1;
            } else {
                $runs[] = [$label, $i, $i + 1];
            }
        }

        return $runs;
    }

    /**
     * The unit-length mean of some vectors.
     *
     * @param list<list<float>> $vectors
     * @return list<float>
     */
    public static function mean(array $vectors): array
    {
        $sum = array_fill(0, count($vectors[0]), 0.0);
        foreach ($vectors as $v) {
            foreach ($v as $k => $x) {
                $sum[$k] += $x;
            }
        }

        return self::unit($sum);
    }

    /**
     * @param list<float> $v
     * @return list<float>
     */
    public static function unit(array $v): array
    {
        $norm = sqrt(self::dot($v, $v));

        return $norm > 0 ? array_map(static fn(float $x): float => $x / $norm, $v) : $v;
    }

    /**
     * @param list<float> $a
     * @param list<float> $b
     */
    public static function dot(array $a, array $b): float
    {
        $sum = 0.0;
        foreach ($a as $k => $x) {
            $sum += $x * $b[$k];
        }

        return $sum;
    }
}
