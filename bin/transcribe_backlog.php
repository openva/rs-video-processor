#!/usr/bin/env php
<?php

/**
 * Transcribe the old videos that have no captions on Waldo's Mac, with
 * mlx-whisper, for free, instead of with OpenAI. The transcript stage leaves
 * them alone: see TranscriptJobQueue::OPENAI_WHISPER_FROM. The server and the
 * Mac trade through the S3 bucket (TranscriptBacklog), so neither needs the
 * other to be running.
 *
 * On the server, every pipeline pass (pipeline_parallel.sh):
 *   php bin/transcribe_backlog.php --sync [--dry-run]
 * stores the transcripts the Mac has sent, then publishes the list of videos
 * still waiting.
 *
 * On the Mac, whenever you like (scripts/transcribe_backlog.sh runs this):
 *   php bin/transcribe_backlog.php --local [--limit=N] [--model=<mlx model>] [--dir=~/rs-transcribe-backlog]
 * reads that list, transcribes each video, and sends each transcript as soon
 * as it is made. The next video is downloaded while one is transcribed
 * (AudioPrefetch), by this script run again with --fetch. It can be stopped at
 * any point and run again: a transcript made but not sent is sent, one sent is
 * not made again, and audio already downloaded is used. No database is
 * used. Videos are read only from archive.org, which is free; reading our S3
 * copy from outside AWS is not, so videos are listed only once archived.
 */

declare(strict_types=1);

use RichmondSunlight\VideoProcessor\Bootstrap\AppBootstrap;
use RichmondSunlight\VideoProcessor\Fetcher\ParallelDownloader;
use RichmondSunlight\VideoProcessor\Fetcher\S3ClientFactory;
use RichmondSunlight\VideoProcessor\Jobs\JobLedger;
use RichmondSunlight\VideoProcessor\Transcripts\AudioExtractor;
use RichmondSunlight\VideoProcessor\Transcripts\AudioPrefetch;
use RichmondSunlight\VideoProcessor\Transcripts\BacklogImporter;
use RichmondSunlight\VideoProcessor\Transcripts\ChunkedTranscription;
use RichmondSunlight\VideoProcessor\Transcripts\LocalWhisperTranscriber;
use RichmondSunlight\VideoProcessor\Transcripts\TranscriptBacklog;
use RichmondSunlight\VideoProcessor\Transcripts\TranscriptJobQueue;
use RichmondSunlight\VideoProcessor\Transcripts\TranscriptWriter;

$options = getopt('', ['sync', 'dry-run', 'local', 'limit:', 'model:', 'dir:', 'fetch', 'id:', 'url:']);

// archive.org gives each connection about 300 KB/s, and four at once about
// 1.2 MB/s, the most it gives one client (see ParallelDownloader).
const ARCHIVE_CONNECTIONS = 4;

if (isset($options['fetch'])) {
    // A child of --local (AudioPrefetch): downloads one video and extracts its
    // audio while the parent transcribes another. Errors go to stderr, which
    // the parent reports.
    require_once __DIR__ . '/../includes/vendor/autoload.php';
    require_once __DIR__ . '/../includes/functions.inc.php';

    $fileId = (int) $options['id'];
    $started = microtime(true);
    $say = static function (string $message) use ($fileId, $started): void {
        printf("  [download #%d %s] %s\n", $fileId, gmdate('H:i:s', (int) (microtime(true) - $started)), $message);
    };
    try {
        $audio = new AudioExtractor($options['dir'], null, null, new ParallelDownloader(null, ARCHIVE_CONNECTIONS, [5, 15, 30], $say));
        AudioPrefetch::store($options['dir'], $fileId, $audio->extractChunks((string) $options['url']));
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    $say('Downloaded, and the audio extracted');
    exit(0);
}

if (isset($options['sync'])) {
    $app = require __DIR__ . '/bootstrap.php';
    $apply = !isset($options['dry-run']);
    $pdoFactory = AppBootstrap::connectionFactory();
    $backlog = new TranscriptBacklog(S3ClientFactory::create(AWS_ACCESS_KEY, AWS_SECRET_KEY, AWS_REGION));

    $pdo = $pdoFactory();
    $tally = $backlog->importAll(
        new BacklogImporter($pdo, new TranscriptWriter($pdo), new JobLedger($pdo, $pdoFactory)),
        $apply,
        $app->log
    );
    if ($tally !== []) {
        $app->log->put('Transcripts made elsewhere: ' . http_build_query($tally, '', ', ') . ($apply ? '' : ' (dry run)'), 3);
    }

    $videos = TranscriptJobQueue::backlog($pdoFactory())->listAll();
    if ($apply) {
        $backlog->publishList($videos);
    }
    printf("%d video(s) wait to be transcribed elsewhere.%s\n", count($videos), $apply ? '' : ' (dry run: the list was not published)');
    exit(0);
}

if (isset($options['local'])) {
    // No database or settings file here: only the class autoloader.
    require_once __DIR__ . '/../includes/vendor/autoload.php';
    require_once __DIR__ . '/../includes/functions.inc.php';

    $home = getenv('HOME') ?: '.';
    $dir = $options['dir'] ?? $home . '/rs-transcribe-backlog';
    $dir = str_starts_with($dir, '~/') ? $home . substr($dir, 1) : $dir;
    $sentDir = $dir . '/sent';
    if (!is_dir($sentDir) && !mkdir($sentDir, 0775, true)) {
        fwrite(STDERR, "Unable to create {$sentDir}.\n");
        exit(1);
    }

    $backlog = new TranscriptBacklog(S3ClientFactory::withDefaultCredentials());
    try {
        $videos = $backlog->fetchList();
    } catch (\Aws\S3\Exception\S3Exception $e) {
        if ($e->getAwsErrorCode() === 'NoSuchKey') {
            echo "There is no list of videos yet: the server publishes it on its next pipeline pass.\n";
            exit(0);
        }
        fwrite(STDERR, 'Could not read the list of videos from S3: ' . $e->getAwsErrorMessage() . "\n");
        exit(1);
    }
    $limit = isset($options['limit']) ? (int) $options['limit'] : PHP_INT_MAX;
    $model = $options['model'] ?? LocalWhisperTranscriber::MLX_TRANSCRIPT_MODEL;
    $transcriber = LocalWhisperTranscriber::mlx($model);
    $videoStarted = microtime(true);
    $say = static function (string $message) use (&$videoStarted): void {
        printf("  [%s] %s\n", gmdate('H:i:s', (int) (microtime(true) - $videoStarted)), $message);
    };
    printf("%d video(s) are waiting to be transcribed.\n\n", count($videos));

    // A sent transcript whose video is no longer listed has been stored.
    $listed = array_fill_keys(array_map(static fn(array $v): int => (int) $v['id'], $videos), true);
    foreach (glob($sentDir . '/*.json') ?: [] as $sent) {
        if (!isset($listed[(int) basename($sent, '.json')])) {
            unlink($sent);
        }
    }

    $send = static function (int $fileId, string $path) use ($backlog, $sentDir): void {
        $backlog->send($fileId, (string) file_get_contents($path));
        rename($path, $sentDir . '/' . basename($path));
    };

    $made = 0;
    $resent = 0;
    $waiting = 0;
    $queue = [];
    foreach ($videos as $video) {
        $fileId = (int) $video['id'];
        $path = $dir . '/' . $fileId . '.json';
        if (is_file($sentDir . '/' . $fileId . '.json')) {
            // Sent already; the server has not stored it yet.
            $waiting++;
            continue;
        }
        if (is_file($path)) {
            // Made on an earlier run, which stopped before sending it.
            $send($fileId, $path);
            printf("#%d: sent the transcript made earlier\n", $fileId);
            $resent++;
            continue;
        }
        if (!str_starts_with((string) $video['path'], 'https://archive.org/download/')) {
            // Read from anywhere else, it would be paid for.
            printf("#%d: not on archive.org (%s); skipped\n", $fileId, $video['path']);
            continue;
        }
        $queue[] = $video;
    }

    $prefetch = new AudioPrefetch($dir . '/audio', [PHP_BINARY, __FILE__, '--fetch']);
    $prefetch->cleanUp(array_map(static fn(array $v): int => (int) $v['id'], $queue));

    foreach ($queue as $i => $video) {
        if ($made >= $limit) {
            break;
        }
        $fileId = (int) $video['id'];
        $path = $dir . '/' . $fileId . '.json';

        $started = $videoStarted = microtime(true);
        printf("#%d %s %s: %s\n", $fileId, $video['chamber'], $video['date'], $video['path']);
        $progress = static function (string $message) use ($say): void {
            $say($message . '...');
        };
        try {
            $progress('Waiting for the video to download and its audio to be extracted');
            $chunks = $prefetch->collect($fileId, (string) $video['path']);
        } catch (Throwable $e) {
            printf("#%d %s %s: FAILED to download, will be tried again next time: %s\n", $fileId, $video['chamber'], $video['date'], $e->getMessage());
            continue;
        }
        $downloadWait = microtime(true) - $started;

        // Download the next while this one is transcribed.
        $next = $queue[$i + 1] ?? null;
        if ($next !== null && $made + 1 < $limit) {
            $prefetch->start((int) $next['id'], (string) $next['path']);
        }

        try {
            $segments = ChunkedTranscription::transcribeChunks($transcriber, $chunks, $progress);
        } catch (Throwable $e) {
            printf("#%d %s %s: FAILED, will be tried again next time: %s\n", $fileId, $video['chamber'], $video['date'], $e->getMessage());
            continue;
        } finally {
            $prefetch->discard($fileId);
        }
        if (empty($segments)) {
            printf("#%d %s %s: nothing was heard; skipped\n", $fileId, $video['chamber'], $video['date']);
            continue;
        }

        // Written whole and then renamed, so a run stopped partway leaves no half file.
        file_put_contents($path . '.tmp', json_encode([
            'file_id' => $fileId,
            'path' => $video['path'],
            'model' => $model,
            'transcribed_at' => gmdate('c'),
            'segments' => $segments,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        rename($path . '.tmp', $path);
        $made++;
        $send($fileId, $path);

        $seconds = microtime(true) - $started;
        $heard = end($segments)['end'];
        printf(
            "#%d %s %s: %d segments, %s of video in %s (%s waiting for the download); sent\n",
            $fileId,
            $video['chamber'],
            $video['date'],
            count($segments),
            gmdate('H:i:s', (int) $heard),
            gmdate('H:i:s', (int) $seconds),
            gmdate('H:i:s', (int) $downloadWait)
        );
    }
    // A download begun for a video past --limit is not waited for.
    $prefetch->stopAll();
    if ($waiting < count($videos)) {
        // Something was printed for the others.
        echo "\n";
    }
    if ($made > 0 || $resent > 0 || $waiting === 0) {
        printf(
            "Transcribed and sent %d video(s)%s. The server stores them on its next pipeline pass.\n",
            $made,
            $resent > 0 ? sprintf(", and sent %d transcribed on an earlier run", $resent) : ''
        );
    }
    if ($waiting > 0) {
        printf("%d video(s) were sent on an earlier run, and wait for the server to store them on its next pipeline pass.\n", $waiting);
    }
    exit(0);
}

fwrite(STDERR, "Give --sync (on the server) or --local (on the Mac). See the top of this file.\n");
exit(1);
