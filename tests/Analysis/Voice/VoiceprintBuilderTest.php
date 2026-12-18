<?php

namespace RichmondSunlight\VideoProcessor\Tests\Analysis\Voice;

use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceprintBuilder;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceWindows;

class VoiceprintBuilderTest extends TestCase
{
    /**
     * One window a second from 0, each vector given by $vectorAt(second).
     */
    private static function windows(int $seconds, callable $vectorAt): VoiceWindows
    {
        $starts = [];
        $vectors = [];
        for ($s = 0; $s + 3 <= $seconds; $s++) {
            $starts[] = (float) $s;
            $vectors[] = $vectorAt($s);
        }

        return new VoiceWindows(str_repeat("\1", $seconds), $starts, $vectors);
    }

    public function testOnlyTheStartOfATurnIsUsed(): void
    {
        $builder = new VoiceprintBuilder();
        $builder->add(1, self::windows(300, static fn(int $s): array => [1.0, 0.0, 0.0]), [['person' => 7, 'start' => 0, 'end' => 300]]);
        $built = $builder->build();
        $this->assertSame(56, $built['windows'][7]); // windows starting at 2 ... 57
    }

    public function testATurnEndingSoonerStopsSooner(): void
    {
        $builder = new VoiceprintBuilder();
        $w = self::windows(100, static fn(int $s): array => [1.0, 0.0, 0.0]);
        $builder->add(1, $w, [['person' => 7, 'start' => 10, 'end' => 40]]);
        $this->assertSame(26, $builder->build()['windows'][7] ?? 0); // 12 ... 37
    }

    public function testNeedsTwentyWindows(): void
    {
        $builder = new VoiceprintBuilder();
        $w = self::windows(100, static fn(int $s): array => [1.0, 0.0, 0.0]);
        $builder->add(1, $w, [['person' => 7, 'start' => 0, 'end' => 24]]); // 2 ... 21: 20
        $builder->add(1, $w, [['person' => 8, 'start' => 0, 'end' => 23]]); // 19
        $built = $builder->build();
        $this->assertArrayHasKey(7, $built['prints']);
        $this->assertArrayNotHasKey(8, $built['prints']);
    }

    public function testOutliersAreDropped(): void
    {
        $builder = new VoiceprintBuilder();
        $w = self::windows(60, static fn(int $s): array => $s < 47 ? [1.0, 0.0, 0.0] : [0.0, 1.0, 0.0]);
        $builder->add(1, $w, [['person' => 7, 'start' => 0, 'end' => 60]]); // 2..46 good (45), 47..57 bad (11)
        $print = $builder->build()['prints'][7];
        $this->assertGreaterThan(0.99, $print[0]);
        $this->assertEqualsWithDelta(1.0, sqrt(array_sum(array_map(static fn(float $x): float => $x * $x, $print))), 1e-9);
    }

    public function testEachPersonKeepsAtMostTheCap(): void
    {
        $builder = new VoiceprintBuilder();
        $w = self::windows(70, static fn(int $s): array => [1.0, 0.0, 0.0]);
        for ($video = 1; $video <= 90; $video++) { // 56 windows each: 5,040
            $builder->add($video, $w, [['person' => 7, 'start' => 0, 'end' => 70]]);
        }
        $built = $builder->build();
        $this->assertSame(VoiceprintBuilder::MAX_WINDOWS_PER_PERSON, $built['windows'][7]);
        $this->assertSame(90, $built['videos'][7]);
    }

    public function testCountsVideos(): void
    {
        $builder = new VoiceprintBuilder();
        $w = self::windows(70, static fn(int $s): array => [1.0, 0.0, 0.0]);
        $builder->add(1, $w, [['person' => 7, 'start' => 0, 'end' => 70]]);
        $builder->add(2, $w, [['person' => 7, 'start' => 0, 'end' => 70]]);
        $this->assertSame(2, $builder->build()['videos'][7]);
    }
}
