<?php

namespace RichmondSunlight\VideoProcessor\Tests\Maintenance;

use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Maintenance\CopyDurationCheck;
use RichmondSunlight\VideoProcessor\Maintenance\WrongCopyRepair;

/**
 * Which copies of another meeting's recording to send through the pipeline
 * again. A requeue discards the video's screenshots, bills, speakers and
 * transcript, so it is done only when the copy is plainly wrong and the
 * pipeline will download the right one.
 */
class WrongCopyRepairTest extends TestCase
{
    /** File 14925 as stored: a 3,900-second meeting whose archived copy is 14924's. */
    private function file(array $cache = [], array $extra = []): array
    {
        return $extra + [
            'id' => 14925,
            'date' => '2026-02-02',
            'path' => 'https://archive.org/download/rs-house-20260202-house-finance-subcommittee-1/ia_video_ftfg64pp12th9TsodqY.mp4',
            'length' => '01:05:02',
            'video_index_cache' => json_encode($cache + [
                'source' => 'house',
                'event_type' => 'subcommittee',
                'duration_seconds' => 3900,
                'video_url' => 'https://archive-video.granicus.com/virginia-house/Finance.mp4',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        ];
    }

    private function decide(array $file, ?float $copySeconds): array
    {
        $check = (new CopyDurationCheck(fn() => $copySeconds))->check($file);
        return (new WrongCopyRepair())->decide($file, $check);
    }

    public function testRequeuesACopyOfAnotherRecording(): void
    {
        $decision = $this->decide($this->file(), 6298.41);

        $this->assertSame('requeue', $decision['action']);
    }

    public function testLeavesACopyOfTheRightLength(): void
    {
        $this->assertSame('none', $this->decide($this->file(), 3899.5)['action']);
    }

    public function testLeavesACopyThatCouldNotBeMeasured(): void
    {
        $this->assertSame('none', $this->decide($this->file(), null)['action']);
    }

    /**
     * files.length is not the source's word: the download stage writes the
     * copy's own length there, and the 2020 House rows' values are of unknown
     * origin. A mismatch against it is listed, not acted on.
     */
    public function testOnlyListsAMismatchWithTheStoredLength(): void
    {
        $file = $this->file([], ['video_index_cache' => json_encode(['video_url' => 'https://example.com/a.mp4', 'event_type' => 'floor']), 'date' => '2020-02-06', 'length' => '04:07:23']);

        $decision = $this->decide($file, 4050.0);

        $this->assertSame('check', $decision['action']);
        $this->assertStringContainsString('files.length', $decision['reason']);
    }

    public function testOnlyListsAVideoWithNoSourceToDownloadAgain(): void
    {
        $file = $this->file(['video_url' => null]);

        $decision = $this->decide($file, 6298.41);

        $this->assertSame('check', $decision['action']);
        $this->assertStringContainsString('no source', $decision['reason']);
    }

    /**
     * The download queue takes committee meetings only from 2024. A requeued
     * 2020 committee meeting would never be downloaded again, and would be
     * left with nothing.
     */
    public function testOnlyListsAVideoFromBeforeTheYearsDownloaded(): void
    {
        $file = $this->file(['event_type' => 'committee', 'source' => 'senate', 'duration_seconds' => 3660], ['date' => '2020-01-09']);

        $decision = $this->decide($file, 5751.0);

        $this->assertSame('check', $decision['action']);
        $this->assertStringContainsString('not downloaded', $decision['reason']);
    }

    /** YouTube videos are downloaded by hand, through the upload manifest. */
    public function testSaysAYouTubeVideoIsFetchedByHand(): void
    {
        $file = $this->file(['source' => 'senate-youtube', 'video_url' => 'https://www.youtube.com/watch?v=oqTBpxgyoWQ', 'duration_seconds' => 3344], ['date' => '2026-02-12']);

        $decision = $this->decide($file, 10788.43);

        $this->assertSame('requeue', $decision['action']);
        $this->assertStringContainsString('fetch_youtube_uploads.sh', $decision['reason']);
    }

    // --- a video whose bills and speakers were read from another meeting (CopiedIndexFinder) ---

    public function testRequeuesAVideoWhoseIndexIsAnotherMeetings(): void
    {
        $decision = (new WrongCopyRepair())->decideCopiedIndex($this->file(), "its bills and speakers are #14924's");

        $this->assertSame('requeue', $decision['action']);
        $this->assertStringContainsString("#14924's", $decision['reason']);
        $this->assertStringContainsString('granicus.com', $decision['reason']);
    }

    public function testOnlyListsACopiedIndexWithNoSourceToDownloadAgain(): void
    {
        $decision = (new WrongCopyRepair())->decideCopiedIndex($this->file(['video_url' => null]), 'copied');

        $this->assertSame('check', $decision['action']);
        $this->assertStringContainsString('no source', $decision['reason']);
    }

    public function testOnlyListsACopiedIndexFromBeforeTheYearsDownloaded(): void
    {
        $file = $this->file(['event_type' => 'committee', 'source' => 'senate'], ['date' => '2020-01-09']);

        $this->assertSame('check', (new WrongCopyRepair())->decideCopiedIndex($file, 'copied')['action']);
    }

    // --- Sliq, which has answered nothing since December 2026 ---

    /**
     * A requeue points the video at its source again, and Sliq's video server no longer
     * answers: the video would be left with nothing to play.
     */
    public function testOnlyListsACopyWhoseSourceIsSliq(): void
    {
        $file = $this->file(['video_url' => 'https://sg001-harmony01.sliq.net/00304archives/2026/02/02/Finance.mp4']);

        $decision = $this->decide($file, 6298.41);

        $this->assertSame('check', $decision['action']);
        $this->assertStringContainsString('match_sliq_copies.php --wrong-copies', $decision['reason']);
    }

    public function testOnlyListsACopiedIndexWhoseSourceIsSliq(): void
    {
        $file = $this->file(['video_url' => 'https://sg001-harmony01.sliq.net/00304archives/2026/02/02/Finance.mp4']);

        $this->assertSame('check', (new WrongCopyRepair())->decideCopiedIndex($file, 'copied')['action']);
    }
}
