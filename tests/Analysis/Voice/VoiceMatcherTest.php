<?php

namespace RichmondSunlight\VideoProcessor\Tests\Analysis\Voice;

use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceMatcher;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceTurn;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceWindows;

class VoiceMatcherTest extends TestCase
{
    /** @param list<float> $starts @param list<list<float>> $vectors */
    private function windows(int $seconds, array $starts, array $vectors, ?string $speech = null): VoiceWindows
    {
        return new VoiceWindows($speech ?? str_repeat("\1", $seconds), $starts, $vectors);
    }

    public function testSilentStretchIsNull(): void
    {
        $w = $this->windows(10, [0.0], [[1.0, 0.0, 0.0]], "\1\1" . str_repeat("\0", 8));
        $this->assertNull(VoiceMatcher::scoreBins($w, [7 => [1.0, 0.0, 0.0]], [7])[0]);
    }

    public function testClosestCandidateByMeanOfTheStretchsWindows(): void
    {
        $w = $this->windows(10, [0.0, 1.0, 2.0], [[0.9, 0.1, 0.0], [1.0, 0.0, 0.1], [0.95, 0.05, 0.0]]);
        [$id, $similarity] = VoiceMatcher::scoreBins($w, [7 => [1.0, 0.0, 0.0], 8 => [0.0, 1.0, 0.0]], [7, 8])[0];
        $this->assertSame(7, $id);
        $this->assertGreaterThan(0.9, $similarity);
    }

    public function testNonCandidatesAreIgnoredButOfficialsAlwaysCompete(): void
    {
        $w = $this->windows(10, [0.0], [[0.0, 1.0, 0.0]]);
        $prints = [7 => [1.0, 0.0, 0.0], 9 => [0.0, 0.0, 1.0], -101 => [0.0, 1.0, 0.0]];
        $this->assertSame(-101, VoiceMatcher::scoreBins($w, $prints, [7])[0][0]);
        $this->assertSame(7, VoiceMatcher::scoreBins($w, [7 => [1.0, 0.0, 0.0], 8 => [0.0, 1.0, 0.0]], [7])[0][0]);
    }

    public function testSpeechWithoutWindowsOrVoiceprintsIsUnknown(): void
    {
        $w = $this->windows(20, [12.0], [[1.0, 0.0, 0.0]]);
        $this->assertSame([VoiceMatcher::UNKNOWN, -1.0], VoiceMatcher::scoreBins($w, [7 => [1.0, 0.0, 0.0]], [7])[0]);
        $this->assertSame([VoiceMatcher::UNKNOWN, -1.0], VoiceMatcher::scoreBins($w, [], [7])[1]);
    }

    public function testWindowBelongsToTheStretchHoldingItsMiddle(): void
    {
        $w = $this->windows(20, [8.0, 9.0], [[1.0, 0.0, 0.0], [0.0, 1.0, 0.0]]);
        $scores = VoiceMatcher::scoreBins($w, [7 => [1.0, 0.0, 0.0], 8 => [0.0, 1.0, 0.0]], [7, 8]);
        $this->assertSame(7, $scores[0][0]);
        $this->assertSame(8, $scores[1][0]);
    }

    public function testTurnsJoinStretchesAndBridgeShortGaps(): void
    {
        $scores = [[7, 0.9], [7, 0.8], null, [7, 0.7], [8, 0.6], [8, 0.6]];
        $turns = VoiceMatcher::turns($scores, 0.53);
        $this->assertEquals([new VoiceTurn(7, 0, 40, 0.8), new VoiceTurn(8, 40, 60, 0.6)], $turns);
    }

    public function testBelowTheCutoffNamesNoOne(): void
    {
        $this->assertSame([], VoiceMatcher::turns([[7, 0.5]], 0.53));
    }

    public function testALongGapEndsTheTurn(): void
    {
        $scores = [[7, 0.9], null, null, null, [7, 0.9]];
        $this->assertEquals([new VoiceTurn(7, 0, 10, 0.9), new VoiceTurn(7, 40, 50, 0.9)], VoiceMatcher::turns($scores, 0.53));
    }

    public function testMinSimilarityDefaultsWithoutASetting(): void
    {
        $this->assertFalse(defined('VOICE_MIN_SIMILARITY'));
        $this->assertSame(0.53, VoiceMatcher::minSimilarity());
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testMinSimilarityCanBeSet(): void
    {
        define('VOICE_MIN_SIMILARITY', '0.6');
        $this->assertSame(0.6, VoiceMatcher::minSimilarity());
    }
}
