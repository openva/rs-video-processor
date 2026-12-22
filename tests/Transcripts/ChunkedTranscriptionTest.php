<?php

namespace RichmondSunlight\VideoProcessor\Tests\Transcripts;

use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Transcripts\AudioExtractor;
use RichmondSunlight\VideoProcessor\Transcripts\ChunkedTranscription;
use RichmondSunlight\VideoProcessor\Transcripts\SegmentTranscriber;

class ChunkedTranscriptionTest extends TestCase
{
    private function audio(int $pieces): AudioExtractor
    {
        return new class ($pieces) extends AudioExtractor {
            public function __construct(private int $pieces)
            {
            }

            public function extractChunks(string $videoUrl, int $segmentSeconds = 1200): array
            {
                $dir = sys_get_temp_dir() . '/chunked_test_' . uniqid('', true);
                mkdir($dir);
                $chunks = [];
                for ($i = 0; $i < $this->pieces; $i++) {
                    $path = $dir . '/chunk_' . $i . '.mp3';
                    touch($path);
                    $chunks[] = ['path' => $path, 'offset' => (float) ($i * 1200)];
                }
                return $chunks;
            }
        };
    }

    private function transcriber(): SegmentTranscriber
    {
        return new class implements SegmentTranscriber {
            public function transcribe(string $audioPath): array
            {
                return [['start' => 1.0, 'end' => 2.0, 'text' => 'Good morning.']];
            }
        };
    }

    public function testShiftsEachPieceToItsPlaceInTheVideo(): void
    {
        $segments = ChunkedTranscription::run($this->audio(2), $this->transcriber(), 'https://archive.org/download/x/x.mp4');

        $this->assertSame([1.0, 1201.0], array_column($segments, 'start'));
    }

    /**
     * A long video takes many minutes to download and transcribe, and on the
     * Mac nothing else shows that anything is happening.
     */
    public function testReportsEachStepAsItBegins(): void
    {
        $said = [];
        ChunkedTranscription::run(
            $this->audio(2),
            $this->transcriber(),
            'https://archive.org/download/x/x.mp4',
            function (string $message) use (&$said): void {
                $said[] = $message;
            }
        );

        $this->assertCount(4, $said);
        $this->assertStringContainsString('Downloading', $said[0]);
        $this->assertStringContainsString('2 pieces', $said[1]);
        $this->assertStringContainsString('piece 1 of 2', $said[2]);
        $this->assertStringContainsString('piece 2 of 2', $said[3]);
    }
}
