<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Voice;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Voiceprints from the windows where a chyron or speaker list says who is
 * speaking. Ported from experiments/voiceprint/vp/enroll.py: only the start of
 * each turn (long turns run on into the chair, votes and the next speaker),
 * and each voiceprint is the average of the 80% of a person's windows nearest
 * their median, so the odd window of someone else drops out. Stricter versions
 * (more audio, seeding from the voice recurring across videos) were tried in
 * December 2026 and changed nothing on listened-to stretches.
 */
final class VoiceprintBuilder
{
    public const MIN_WINDOWS = 20;
    public const KEEP = 0.8;
    /** Seconds after a turn starts before its windows count, and how long they go on. */
    public const SKIP = 2;
    public const SPAN = 60;
    /** Each person's windows kept, chosen at random, so a rebuild's memory is bounded. */
    public const MAX_WINDOWS_PER_PERSON = 2000;

    /** @var array<int, list<string>> packed float32 windows by person */
    private array $windows = [];

    /** @var array<int, int> windows seen by person */
    private array $seen = [];

    /** @var array<int, array<int, true>> videos by person */
    private array $videos = [];

    private Randomizer $random;

    public function __construct(int $seed = 2026)
    {
        $this->random = new Randomizer(new Mt19937($seed));
    }

    /**
     * @param list<array{person:int, start:int, end:int}> $turns
     */
    public function add(int $fileId, VoiceWindows $w, array $turns): void
    {
        foreach ($turns as $turn) {
            $from = $turn['start'] + self::SKIP;
            $until = min($turn['end'], $turn['start'] + self::SPAN);
            foreach ($w->starts as $i => $start) {
                if ($start >= $from && $start + VoiceMatcher::WINDOW <= $until) {
                    $this->keep($turn['person'], pack('g*', ...$w->vectors[$i]));
                    $this->videos[$turn['person']][$fileId] = true;
                }
            }
        }
    }

    /**
     * @return array{prints: array<int, list<float>>, windows: array<int,int>, videos: array<int,int>}
     */
    public function build(): array
    {
        $out = ['prints' => [], 'windows' => [], 'videos' => []];
        ksort($this->windows);
        foreach ($this->windows as $person => $packed) {
            if (count($packed) < self::MIN_WINDOWS) {
                continue;
            }
            $vectors = array_map(
                static fn(string $p): array => VoiceMatcher::unit(array_values(unpack('g*', $p))),
                $packed
            );
            $out['prints'][$person] = self::voiceprint($vectors);
            $out['windows'][$person] = count($packed);
            $out['videos'][$person] = count($this->videos[$person]);
        }

        return $out;
    }

    private function keep(int $person, string $window): void
    {
        $n = $this->seen[$person] = ($this->seen[$person] ?? 0) + 1;
        if ($n <= self::MAX_WINDOWS_PER_PERSON) {
            $this->windows[$person][] = $window;
            return;
        }
        $slot = $this->random->getInt(0, $n - 1);
        if ($slot < self::MAX_WINDOWS_PER_PERSON) {
            $this->windows[$person][$slot] = $window;
        }
    }

    /**
     * @param list<list<float>> $vectors unit vectors
     * @return list<float>
     */
    private static function voiceprint(array $vectors): array
    {
        $dims = count($vectors[0]);
        $median = [];
        for ($d = 0; $d < $dims; $d++) {
            $column = array_column($vectors, $d);
            sort($column);
            $n = count($column);
            $median[] = $n % 2 ? $column[intdiv($n, 2)] : ($column[$n / 2 - 1] + $column[$n / 2]) / 2;
        }
        $centre = VoiceMatcher::unit($median);

        $similarity = array_map(static fn(array $v): float => VoiceMatcher::dot($v, $centre), $vectors);
        arsort($similarity);
        $keep = max(1, (int) round(count($vectors) * self::KEEP));
        $nearest = array_map(static fn(int $i): array => $vectors[$i], array_slice(array_keys($similarity), 0, $keep));

        return VoiceMatcher::mean($nearest);
    }
}
