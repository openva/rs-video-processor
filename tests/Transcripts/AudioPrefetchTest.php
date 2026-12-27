<?php

namespace RichmondSunlight\VideoProcessor\Tests\Transcripts;

use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Transcripts\AudioPrefetch;
use RuntimeException;

class AudioPrefetchTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/prefetch_test_' . uniqid('', true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function prefetch(): AudioPrefetch
    {
        return new AudioPrefetch($this->dir, [PHP_BINARY, __DIR__ . '/../fixtures/prefetch/fake_fetch.php']);
    }

    public function testCollectsThePiecesTheChildExtracted(): void
    {
        $prefetch = $this->prefetch();
        $prefetch->start(7, 'https://archive.org/download/x/x.mp4');
        $chunks = $prefetch->collect(7, 'https://archive.org/download/x/x.mp4');

        $this->assertSame([0.0, 1200.0], array_column($chunks, 'offset'));
        $this->assertSame('audio 1', file_get_contents($chunks[1]['path']));
    }

    public function testStartsTheDownloadIfNotYetBegun(): void
    {
        $this->assertCount(2, $this->prefetch()->collect(7, 'https://archive.org/download/x/x.mp4'));
    }

    public function testReportsTheChildsError(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('archive.org said no');
        $this->prefetch()->collect(7, 'fail');
    }

    /** A stopped run's finished download is used, not made again. */
    public function testUsesAudioDownloadedOnAnEarlierRun(): void
    {
        $this->prefetch()->collect(7, 'https://archive.org/download/x/x.mp4');

        // The child would fail now, so these pieces can only be the earlier ones.
        $this->assertCount(2, $this->prefetch()->collect(7, 'fail'));
    }

    public function testDiscardDeletesTheAudio(): void
    {
        $prefetch = $this->prefetch();
        $chunks = $prefetch->collect(7, 'https://archive.org/download/x/x.mp4');
        $prefetch->discard(7);

        $this->assertFileDoesNotExist($chunks[0]['path']);
        $this->assertDirectoryDoesNotExist($this->dir . '/7');
    }

    public function testCleanUpKeepsOnlyFinishedAudioOfVideosStillWaiting(): void
    {
        $prefetch = $this->prefetch();
        $prefetch->collect(7, 'https://archive.org/download/x/x.mp4');
        $prefetch->collect(8, 'https://archive.org/download/x/x.mp4');
        mkdir($this->dir . '/transcript_chunks_half');
        touch($this->dir . '/video_half');

        $prefetch->cleanUp([7]);

        $this->assertSame(['.', '..', '7'], scandir($this->dir));
    }
}
