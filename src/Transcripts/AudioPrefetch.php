<?php

namespace RichmondSunlight\VideoProcessor\Transcripts;

use RuntimeException;

/**
 * Downloads videos and extracts their audio in child processes, so that
 * bin/transcribe_backlog.php can download the next video while it transcribes
 * this one. Downloads from archive.org take longer than transcription on the
 * Mac, so starting each one the moment the last is collected keeps the
 * connection busy all the time. Running more downloads at once would not help,
 * because the archive limits each client to about 1.2 MB/s
 * (ParallelDownloader).
 *
 * Each video's audio is put in {dir}/{file id}/, with chunks.json listing its
 * pieces. The directory is renamed into place only when it is complete, so it
 * outlasts a stopped run and is used by the next run instead of being
 * downloaded again.
 */
final class AudioPrefetch
{
    private const LIST = 'chunks.json';

    /** @var array<int,array{process:resource,error:string}> */
    private array $running = [];

    /**
     * @param string[] $command runs one download, given --id=, --url= and
     *        --dir=, and calls store() with the pieces it extracts
     */
    public function __construct(private string $dir, private array $command)
    {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Unable to create {$dir}.");
        }
    }

    public function __destruct()
    {
        $this->stopAll();
    }

    /**
     * Deletes the leftovers of stopped runs: half-made downloads, and audio of
     * videos no longer waiting to be transcribed.
     *
     * @param int[] $keep file IDs whose finished audio is kept
     */
    public function cleanUp(array $keep): void
    {
        $keep = array_fill_keys($keep, true);
        foreach (scandir($this->dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $this->dir . '/' . $name;
            if (ctype_digit($name) && is_dir($path) && isset($keep[(int) $name])) {
                continue;
            }
            self::remove($path);
        }
    }

    /** Begins downloading a video, unless it is downloading or downloaded. */
    public function start(int $fileId, string $url): void
    {
        if (isset($this->running[$fileId]) || is_file($this->ready($fileId) . '/' . self::LIST)) {
            return;
        }
        $error = $this->dir . '/' . $fileId . '.err';
        $process = proc_open(
            array_merge($this->command, ['--id=' . $fileId, '--url=' . $url, '--dir=' . $this->dir]),
            [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => ['file', $error, 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException("Unable to start downloading #{$fileId}.");
        }
        $this->running[$fileId] = ['process' => $process, 'error' => $error];
    }

    /**
     * Waits for a video's download to end, starting it if need be.
     *
     * @return array<int,array{path:string,offset:float}>
     */
    public function collect(int $fileId, string $url): array
    {
        $this->start($fileId, $url);
        if (isset($this->running[$fileId])) {
            $run = $this->running[$fileId];
            unset($this->running[$fileId]);
            $status = proc_close($run['process']);
            $message = trim((string) @file_get_contents($run['error']));
            @unlink($run['error']);
            if ($status !== 0) {
                throw new RuntimeException($message !== '' ? $message : "the download stopped (exit status {$status})");
            }
        }

        $dir = $this->ready($fileId);
        $listed = json_decode((string) @file_get_contents($dir . '/' . self::LIST), true);
        if (!is_array($listed) || $listed === []) {
            self::remove($dir);
            throw new RuntimeException('the download left no audio');
        }

        return array_map(static fn(array $chunk): array => [
            'path' => $dir . '/' . $chunk['file'],
            'offset' => (float) $chunk['offset'],
        ], $listed);
    }

    /** Deletes a video's audio, once transcribed or found wanting. */
    public function discard(int $fileId): void
    {
        self::remove($this->ready($fileId));
    }

    /** Stops every download still running; their partial files are deleted next run. */
    public function stopAll(): void
    {
        foreach ($this->running as $run) {
            proc_terminate($run['process']);
            proc_close($run['process']);
            @unlink($run['error']);
        }
        $this->running = [];
    }

    /**
     * In the child: moves pieces from AudioExtractor::extractChunks(), made in
     * $dir, to where collect() finds them.
     *
     * @param array<int,array{path:string,offset:float}> $chunks
     */
    public static function store(string $dir, int $fileId, array $chunks): void
    {
        $made = dirname($chunks[0]['path']);
        $listed = array_map(static fn(array $chunk): array => [
            'file' => basename($chunk['path']),
            'offset' => $chunk['offset'],
        ], $chunks);
        file_put_contents($made . '/' . self::LIST, json_encode($listed));
        if (!rename($made, $dir . '/' . $fileId)) {
            throw new RuntimeException("Unable to move the audio of #{$fileId} into place.");
        }
    }

    private function ready(int $fileId): string
    {
        return $this->dir . '/' . $fileId;
    }

    private static function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $name) {
                if ($name !== '.' && $name !== '..') {
                    self::remove($path . '/' . $name);
                }
            }
            @rmdir($path);
        } elseif (file_exists($path)) {
            @unlink($path);
        }
    }
}
