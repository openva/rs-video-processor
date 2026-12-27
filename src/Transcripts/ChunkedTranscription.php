<?php

namespace RichmondSunlight\VideoProcessor\Transcripts;

/**
 * Transcribes a whole video: its audio in pieces (OpenAI rejects files over
 * 25 MB), each piece's segments moved to its place in the video.
 */
final class ChunkedTranscription
{
    /**
     * @param callable(string):void|null $progress told of each step as it
     *        begins, for bin/transcribe_backlog.php to show on the Mac
     * @return array<int,array{start:float,end:float,text:string}>
     */
    public static function run(AudioExtractor $audio, SegmentTranscriber $transcriber, string $videoUrl, ?callable $progress = null): array
    {
        $progress ??= static function (string $message): void {
        };
        $progress('Downloading the video and extracting its audio');
        $chunks = $audio->extractChunks($videoUrl);

        try {
            return self::transcribeChunks($transcriber, $chunks, $progress);
        } finally {
            self::delete($chunks);
        }
    }

    /**
     * Transcribes pieces already extracted (by extractChunks()), leaving
     * their files for the caller to delete.
     *
     * @param array<int,array{path:string,offset:float}> $chunks
     * @param callable(string):void|null $progress
     * @return array<int,array{start:float,end:float,text:string}>
     */
    public static function transcribeChunks(SegmentTranscriber $transcriber, array $chunks, ?callable $progress = null): array
    {
        $progress ??= static function (string $message): void {
        };
        $count = count($chunks);
        $progress(sprintf('Transcribing %d piece%s of up to 20 minutes', $count, $count === 1 ? '' : 's'));
        $segments = [];
        foreach ($chunks as $index => $chunk) {
            $progress(sprintf('Transcribing piece %d of %d', $index + 1, $count));
            // Each piece is timed from zero; shift it to its place in the video.
            foreach ($transcriber->transcribe($chunk['path']) as $segment) {
                $segments[] = [
                    'start' => $segment['start'] + $chunk['offset'],
                    'end' => $segment['end'] + $chunk['offset'],
                    'text' => $segment['text'],
                ];
            }
        }

        return $segments;
    }

    /**
     * Deletes extracted pieces and the directory that holds them.
     *
     * @param array<int,array{path:string,offset:float}> $chunks
     */
    public static function delete(array $chunks): void
    {
        foreach ($chunks as $chunk) {
            @unlink($chunk['path']);
        }
        if (!empty($chunks)) {
            @rmdir(dirname($chunks[0]['path']));
        }
    }
}
