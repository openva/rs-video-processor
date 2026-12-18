<?php

namespace RichmondSunlight\VideoProcessor\Tests\Archive;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Archive\ArchiveJob;
use RichmondSunlight\VideoProcessor\Archive\ArchiveMetadata;
use RichmondSunlight\VideoProcessor\Archive\InternetArchiveUploader;
use RichmondSunlight\VideoProcessor\Jobs\NotReadyYet;
use RichmondSunlight\VideoProcessor\Tests\Support\FakeBucket;

class InternetArchiveUploaderTest extends TestCase
{
    private string $originalHome;

    protected function setUp(): void
    {
        $this->originalHome = getenv('HOME');
    }

    protected function tearDown(): void
    {
        putenv('HOME=' . $this->originalHome);
    }

    /**
     * @param array<int,?array> $responses metadata API replies, in order; the last repeats
     * @param ?float $copySeconds the length ffprobe finds for the downloaded copy
     */
    private function uploader(array $responses, array &$commands, ?array &$downloads = null, ?float $copySeconds = null): InternetArchiveUploader
    {
        $home = sys_get_temp_dir() . '/ia-home-' . uniqid();
        mkdir($home . '/.config/internetarchive', 0777, true);
        file_put_contents($home . '/.config/internetarchive/ia.ini', '[s3]');
        putenv('HOME=' . $home);
        $downloads = [];

        $uploader = new InternetArchiveUploader(
            new TestLogger(),
            function (string $command, array &$output) use (&$commands) {
                $commands[] = $command;
                $output[] = 'ok';
                return 0;
            },
            function (string $url) use (&$downloads) {
                $downloads[] = $url;
                $path = tempnam(sys_get_temp_dir(), 'ia_video_') . '.mp4';
                file_put_contents($path, 'video');
                return $path;
            },
            function (string $identifier) use (&$responses) {
                return count($responses) > 1 ? array_shift($responses) : $responses[0];
            },
            null,
            null,
            fn(string $path): ?float => $copySeconds
        );
        $uploader->firstCheckSeconds = 0;

        return $uploader;
    }

    private function job(?string $captionAlignment = 'aligned'): ArchiveJob
    {
        return new ArchiveJob(1, 'house', 'Test Video', '2025-01-01', 'https://video.richmondsunlight.com/house/floor/file.mp4', 'WEBVTT', null, null, null, null, null, $captionAlignment);
    }

    /**
     * The House and Senate's own captions can be minutes early or late until
     * the transcript stage has checked them, so the video goes up alone and
     * the archive_captions stage adds them once they are checked.
     */
    public function testCaptionsWhoseTimingIsUncheckedAreNotUploaded(): void
    {
        $commands = [];
        $uploader = $this->uploader([[], self::item(true)], $commands);

        $uploader->upload($this->job(null), []);

        $this->assertStringNotContainsString('.vtt', $commands[0]);
        $this->assertStringNotContainsString('.srt', $commands[0]);
    }

    /** Checked and found impossible to line up: nothing will improve on them, and the website shows them too. */
    public function testUnalignedCaptionsAreUploaded(): void
    {
        $commands = [];
        $uploader = $this->uploader([[], self::item(true)], $commands);

        $uploader->upload($this->job('unaligned'), []);

        $this->assertStringContainsString("/va-house-20250101-1.en.vtt'", $commands[0]);
    }

    /** An item as the metadata API describes it: our original MP4 and what IA derives from it. */
    private static function item(bool $withMp4, bool $pending = false): array
    {
        $files = [['name' => 'va-house-20250101-1_meta.xml', 'source' => 'original']];
        if ($withMp4) {
            $files[] = ['name' => 'ia_video_abc.mp4', 'source' => 'original', 'size' => '685385803'];
            $files[] = ['name' => 'ia_video_abc.ia.mp4', 'source' => 'derivative', 'size' => '90000000'];
        }
        $item = ['metadata' => ['identifier' => 'va-house-20250101-1'], 'files' => $files];
        if ($pending) {
            $item['pending_tasks'] = true;
            $item['tasks'] = [['cmd' => 'archive.php', 'status' => 'queued']];
        }
        return $item;
    }

    public function testUploadsANewVideoAndReturnsItsOriginalMp4(): void
    {
        $commands = [];
        $uploader = $this->uploader([[], self::item(true)], $commands);

        $url = $uploader->upload($this->job(), ['title' => 'Test Video']);

        $this->assertSame('https://archive.org/download/va-house-20250101-1/ia_video_abc.mp4', $url);
        $this->assertCount(1, $commands);
    }

    /**
     * The archive's player shows captions only when they share the video's
     * name ("myvid.mp4" with "myvid.en.vtt"), and ia names each file in the
     * item after the local file, so both are named after the identifier.
     */
    public function testTheVideoAndCaptionsAreNamedAfterTheIdentifier(): void
    {
        $commands = [];
        $files = [];
        $home = sys_get_temp_dir() . '/ia-home-' . uniqid();
        mkdir($home . '/.config/internetarchive', 0777, true);
        file_put_contents($home . '/.config/internetarchive/ia.ini', '[s3]');
        putenv('HOME=' . $home);
        $downloaded = tempnam(sys_get_temp_dir(), 'ia_video_') . '.mp4';
        $uploader = new InternetArchiveUploader(
            new TestLogger(),
            function (string $command, array &$output) use (&$commands, &$files) {
                $commands[] = $command;
                preg_match_all("/'([^']+\\.(?:mp4|vtt|srt))'/", $command, $m);
                foreach ($m[1] as $path) {
                    $files[basename($path)] = is_file($path) ? file_get_contents($path) : null;
                }
                return 0;
            },
            function (string $url) use ($downloaded) {
                file_put_contents($downloaded, 'video');
                return $downloaded;
            },
            function () use (&$commands) {
                // Nothing there before the upload; the video once it is done.
                return $commands === [] ? [] : self::item(true);
            }
        );
        $uploader->firstCheckSeconds = 0;

        $uploader->upload($this->job(), []);

        $this->assertSame(['va-house-20250101-1.mp4' => 'video', 'va-house-20250101-1.en.vtt' => 'WEBVTT'], $files);
        $this->assertFileDoesNotExist($downloaded, 'The download is moved, not copied.');
        foreach (array_keys($files) as $name) {
            $this->assertStringNotContainsString(sys_get_temp_dir() . '/' . $name, $commands[0], 'Each upload gets its own folder.');
        }
    }

    /**
     * The transcript stage writes its checked captions as WebVTT, so SRT on
     * its own has never been checked.
     */
    public function testSrtCaptionsAloneAreNotUploaded(): void
    {
        $commands = [];
        $uploader = $this->uploader([[], self::item(true)], $commands);
        $job = new ArchiveJob(1, 'house', 'Test Video', '2025-01-01', 'https://video.richmondsunlight.com/house/floor/file.mp4', null, "1\n00:00:01,000 --> 00:00:02,000\nHello", null, null);

        $uploader->upload($job, []);

        $this->assertMatchesRegularExpression("#/va-house-20250101-1\\.mp4' #", $commands[0]);
        $this->assertStringNotContainsString('.srt', $commands[0]);
    }

    /** A later try finds the earlier upload finished, and does not upload again. */
    public function testAVideoAlreadyOnTheArchiveIsNotUploadedAgain(): void
    {
        $commands = [];
        $uploader = $this->uploader([self::item(true)], $commands, $downloads);

        $url = $uploader->upload($this->job(), []);

        $this->assertSame('https://archive.org/download/va-house-20250101-1/ia_video_abc.mp4', $url);
        $this->assertSame([], $commands);
        $this->assertSame([], $downloads, 'Nor is it downloaded.');
    }

    public function testAnUploadStillBeingProcessedIsWaitedFor(): void
    {
        $commands = [];
        $uploader = $this->uploader([self::item(false, true)], $commands, $downloads);

        try {
            $uploader->upload($this->job(), []);
            $this->fail('Expected NotReadyYet.');
        } catch (NotReadyYet $e) {
            $this->assertStringContainsString('archive.php queued', $e->getMessage());
            $this->assertSame(InternetArchiveUploader::RECHECK_SECONDS, $e->retrySeconds);
        }
        $this->assertSame([], $commands);
        $this->assertSame([], $downloads);
    }

    public function testANewUploadNotYetProcessedIsWaitedFor(): void
    {
        $commands = [];
        $uploader = $this->uploader([[], self::item(false, true)], $commands);

        $this->expectException(NotReadyYet::class);
        try {
            $uploader->upload($this->job(), []);
        } finally {
            $this->assertCount(1, $commands, 'It was uploaded once.');
        }
    }

    /** An item left without its video and with nothing pending was a failed upload. */
    public function testAnItemWithoutItsVideoAndNothingPendingIsUploadedAgain(): void
    {
        $commands = [];
        $uploader = $this->uploader([self::item(false), self::item(true)], $commands);

        $this->assertNotNull($uploader->upload($this->job(), []));
        $this->assertCount(1, $commands);
    }

    /** If the archive cannot be asked, uploading might duplicate an upload in progress. */
    public function testNothingIsUploadedWhenTheArchiveCannotBeChecked(): void
    {
        $commands = [];
        $uploader = $this->uploader([null], $commands, $downloads);

        $this->assertNull($uploader->upload($this->job(), []));
        $this->assertSame([], $commands);
        $this->assertSame([], $downloads);
    }

    /** The progress bar ran to hundreds of log lines when an upload failed. */
    public function testAFailedUploadIsLoggedWithoutTheProgressBar(): void
    {
        $home = sys_get_temp_dir() . '/ia-home-' . uniqid();
        mkdir($home . '/.config/internetarchive', 0777, true);
        file_put_contents($home . '/.config/internetarchive/ia.ini', '[s3]');
        putenv('HOME=' . $home);
        $video = tempnam(sys_get_temp_dir(), 'video_') . '.mp4';
        file_put_contents($video, 'not really a video');

        $logger = new TestLogger();
        $commands = [];
        $uploader = new InternetArchiveUploader(
            $logger,
            function (string $command, array &$output) use (&$commands) {
                $commands[] = $command;
                // What exec() collects from ia: the bar redraws itself with \r.
                $bar = '';
                for ($i = 0; $i <= 100; $i += 5) {
                    $bar .= sprintf("\r uploading video.mp4: %3d%%|#####     | %d/1205 [00:%02d<00:40, 30.1MiB/s]", $i, $i * 12, $i % 60);
                }
                $output = ['va-house-20250101-1:', $bar, ' error uploading video.mp4: 403 Forbidden. Access Denied.'];
                return 1;
            },
            static fn(string $url) => $video,
            static fn(string $identifier) => []
        );

        $result = $uploader->upload(new ArchiveJob(1, 'house', 'Test', '2025-01-01', 'https://video.richmondsunlight.com/house/floor/file.mp4', null, null, null, null), []);

        $this->assertNull($result);
        $this->assertStringStartsWith('TQDM_DISABLE=1 ia upload ', $commands[0], 'ia is told not to draw the bar.');
        $failure = array_values(array_filter($logger->entries, static fn($e) => str_contains($e['message'], 'upload failed')))[0]['message'];
        $this->assertStringContainsString('403 Forbidden', $failure);
        $this->assertStringNotContainsString('%|', $failure);
        $this->assertStringNotContainsString("\r", $failure);
        @unlink($video);
    }

    /**
     * When ia dies of an exception, Python prints the whole traceback, which
     * ran to 40 lines of the log on 2026-12-17. Only the exception it ended
     * with says what went wrong.
     */
    public function testATracebackIsLoggedAsItsLastLine(): void
    {
        // As ia reported it for file #18551 on 2026-12-17, shortened.
        $output = [
            'va-senate-20260123-18551:',
            "urllib3.exceptions.SSLError: EOF occurred in violation of protocol (_ssl.c:2417)",
            '',
            'The above exception was the direct cause of the following exception:',
            '',
            'Traceback (most recent call last):',
            '  File "/usr/lib/python3/dist-packages/requests/adapters.py", line 486, in send',
            '    resp = conn.urlopen(',
            '           ^^^^^^^^^^^^^',
            'During handling of the above exception, another exception occurred:',
            'Traceback (most recent call last):',
            '  File "/usr/bin/ia", line 33, in <module>',
            "    sys.exit(load_entry_point('internetarchive==3.5.0', 'console_scripts', 'ia')())",
            '  File "/usr/lib/python3/dist-packages/requests/adapters.py", line 517, in send',
            '    raise SSLError(e, request=request)',
            "requests.exceptions.SSLError: (MaxRetryError(\"HTTPSConnectionPool(host='s3.us.archive.org', port=443): Max retries exceeded with url: /va-senate-20260123-18551/va-senate-20260123-18551.mp4 (Caused by SSLError(SSLEOFError(8, 'EOF occurred in violation of protocol (_ssl.c:2417)')))\"), 'https://s3.us.archive.org/va-senate-20260123-18551/va-senate-20260123-18551.mp4')",
        ];

        $message = InternetArchiveUploader::errorMessage($output);

        $this->assertStringStartsWith('requests.exceptions.SSLError: ', $message);
        $this->assertStringContainsString("host='s3.us.archive.org'", $message);
        $this->assertStringNotContainsString('Traceback', $message);
        $this->assertStringNotContainsString('File "', $message);
    }

    public function testOutputWithoutATracebackIsKeptWhole(): void
    {
        $this->assertSame(
            'va-house-20250101-1:; error uploading video.mp4: 403 Forbidden. Access Denied.',
            InternetArchiveUploader::errorMessage(['va-house-20250101-1:', ' error uploading video.mp4: 403 Forbidden. Access Denied.'])
        );
        $this->assertSame('No output from ia.', InternetArchiveUploader::errorMessage(['', "\r"]));
    }

    /**
     * When its task queue is full the archive turns away every upload, so
     * the job waits, and so does the rest of the run.
     */
    public function testAnUploadTurnedAwayForTheRequestRateWaits(): void
    {
        $home = sys_get_temp_dir() . '/ia-home-' . uniqid();
        mkdir($home . '/.config/internetarchive', 0777, true);
        file_put_contents($home . '/.config/internetarchive/ia.ini', '[s3]');
        putenv('HOME=' . $home);
        $video = tempnam(sys_get_temp_dir(), 'video_') . '.mp4';
        file_put_contents($video, 'not really a video');

        $logger = new TestLogger();
        $uploader = new InternetArchiveUploader(
            $logger,
            function (string $command, array &$output) {
                // As ia reported it on 2026-11-03.
                $output = [
                    'va-senate-20190128-18362:',
                    ' error uploading ia_video_3v6ia2tvg5os23eOqV7.mp4: Please reduce your request rate. - total_tasks_queued exceeds global_limit',
                ];
                return 1;
            },
            static fn(string $url) => $video,
            static fn(string $identifier) => []
        );
        $uploader->firstCheckSeconds = 0;

        try {
            $uploader->upload($this->job(), []);
            $this->fail('Expected NotReadyYet.');
        } catch (NotReadyYet $e) {
            $this->assertSame(InternetArchiveUploader::BUSY_RECHECK_SECONDS, $e->retrySeconds);
            $this->assertTrue($e->everyJobWaits);
            $this->assertStringContainsString('total_tasks_queued exceeds global_limit', $e->getMessage());
        }
        $this->assertSame([], array_filter($logger->entries, static fn($e) => $e['level'] >= 5), 'It is not logged as an error.');
        $this->assertFileDoesNotExist($video, 'The downloaded video is still deleted.');
    }

    /**
     * "Internet Archive: Temporarily Offline" (HTTP 503) on 2026-11-05. Every
     * video would get that answer, so the job waits without using an attempt
     * and the run stops, rather than each video failing in turn.
     */
    public function testTheArchiveBeingDownMakesEveryJobWait(): void
    {
        $home = sys_get_temp_dir() . '/ia-home-' . uniqid();
        mkdir($home . '/.config/internetarchive', 0777, true);
        file_put_contents($home . '/.config/internetarchive/ia.ini', '[s3]');
        putenv('HOME=' . $home);
        $commands = [];
        $downloads = [];
        $offline = new Response(503, [], '<html><head><title>Internet Archive: Temporarily Offline</title></head></html>');
        $uploader = new InternetArchiveUploader(
            new TestLogger(),
            function (string $command, array &$output) use (&$commands) {
                $commands[] = $command;
                return 0;
            },
            function (string $url) use (&$downloads) {
                $downloads[] = $url;
                return tempnam(sys_get_temp_dir(), 'ia_video_');
            },
            null,
            new Client(['handler' => HandlerStack::create(new MockHandler([$offline]))])
        );

        try {
            $uploader->upload($this->job(), []);
            $this->fail('Expected NotReadyYet.');
        } catch (NotReadyYet $e) {
            $this->assertTrue($e->everyJobWaits);
            $this->assertSame(ArchiveMetadata::OFFLINE_RECHECK_SECONDS, $e->retrySeconds);
        }
        $this->assertSame([], $downloads);
        $this->assertSame([], $commands);
    }

    public function testLogsMissingConfig(): void
    {
        $home = sys_get_temp_dir() . '/ia-home-' . uniqid();
        mkdir($home, 0777, true);
        putenv('HOME=' . $home);

        $logger = new TestLogger();
        $uploader = new InternetArchiveUploader($logger);
        $job = new ArchiveJob(1, 'house', 'Test Video', '2025-01-01', 'https://video.richmondsunlight.com/house/floor/file.mp4', null, null, null, null);
        $result = $uploader->upload($job, ['title' => 'Test']);

        $this->assertNull($result);
        $this->assertNotEmpty($logger->entries);
        $this->assertSame(6, $logger->entries[0]['level']);
    }

    /** A House job whose source record says the recording is $seconds long. */
    private function jobOfLength(int $seconds): ArchiveJob
    {
        $cache = json_encode(['source' => 'house', 'duration_seconds' => $seconds], JSON_PRETTY_PRINT);
        return new ArchiveJob(1, 'house', 'Test Video', '2025-01-01', 'https://video.richmondsunlight.com/house/floor/file.mp4', 'WEBVTT', null, null, $cache, null, null, 'aligned');
    }

    /** An item holding original MP4s of the given names and lengths, in seconds. */
    private static function itemWith(array $lengths): array
    {
        $files = [['name' => 'va-house-20250101-1_meta.xml', 'source' => 'original']];
        foreach ($lengths as $name => $length) {
            $files[] = ['name' => $name, 'source' => 'original', 'size' => (string) (100000 * $length), 'length' => (string) $length];
        }
        return ['metadata' => ['identifier' => 'va-house-20250101-1'], 'files' => $files];
    }

    /**
     * Until 2026-10 S3 keys had no file ID, so one video's download could
     * overwrite another's, and the archive stage uploaded what it found: 51
     * archive items hold another meeting's recording. A copy whose length is
     * not the recording's is not uploaded.
     */
    public function testACopyOfAnotherRecordingIsNotUploaded(): void
    {
        $commands = [];
        // File 14925: a 3,900-second meeting whose copy was 14924's 6,298 seconds.
        $uploader = $this->uploader([[]], $commands, $downloads, 6298.41);

        try {
            $uploader->upload($this->jobOfLength(3900), []);
            $this->fail('Expected the copy to be refused.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('another recording', $e->getMessage());
        }
        $this->assertSame([], $commands);
    }

    public function testACopyOfTheRecordingsLengthIsUploaded(): void
    {
        $commands = [];
        $uploader = $this->uploader([[], self::itemWith(['va-house-20250101-1.mp4' => 3899.5])], $commands, $downloads, 3899.5);

        $url = $uploader->upload($this->jobOfLength(3900), []);

        $this->assertSame('https://archive.org/download/va-house-20250101-1/va-house-20250101-1.mp4', $url);
        $this->assertCount(1, $commands);
    }

    public function testAVideoAlreadyThereOfTheRecordingsLengthIsKept(): void
    {
        $commands = [];
        $uploader = $this->uploader([self::itemWith(['ia_video_abc.mp4' => 3901.2])], $commands, $downloads);

        $url = $uploader->upload($this->jobOfLength(3900), []);

        $this->assertSame('https://archive.org/download/va-house-20250101-1/ia_video_abc.mp4', $url);
        $this->assertSame([], $commands);
    }

    /**
     * An item already holding another recording (file 16763's held 16615's)
     * gets the right one, and the job then points at it, not the larger one.
     */
    public function testAnItemHoldingAnotherRecordingGetsTheRightOne(): void
    {
        $commands = [];
        $uploader = $this->uploader([
            self::itemWith(['ia_video_g5ek.mp4' => 10666.18]),
            self::itemWith(['ia_video_g5ek.mp4' => 10666.18, 'va-house-20250101-1.mp4' => 4018.0]),
        ], $commands, $downloads, 4018.0);

        $url = $uploader->upload($this->jobOfLength(4018), []);

        $this->assertCount(1, $commands);
        $this->assertSame('https://archive.org/download/va-house-20250101-1/va-house-20250101-1.mp4', $url);
    }

    /**
     * File 16717's item already holds another recording under the name this
     * upload uses. Uploading replaces it; until the archive lists the new
     * length, the job waits rather than point at the old video.
     */
    public function testAReplacedVideoIsWaitedForUntilTheArchiveListsIt(): void
    {
        $commands = [];
        $uploader = $this->uploader([self::itemWith(['va-house-20250101-1.mp4' => 10788.43])], $commands, $downloads, 3344.0);

        try {
            $uploader->upload($this->jobOfLength(3344), []);
            $this->fail('Expected NotReadyYet.');
        } catch (NotReadyYet $e) {
            $this->assertCount(1, $commands, 'It was uploaded again.');
        }
    }

    /** Without a recorded length there is nothing to compare, and nothing changes. */
    public function testAVideoOfUnknownLengthIsUploadedAsBefore(): void
    {
        $commands = [];
        $uploader = $this->uploader([[], self::item(true)], $commands, $downloads, 6298.41);

        $this->assertNotNull($uploader->upload($this->job(), []));
        $this->assertCount(1, $commands);
    }

    /** Our own videos come from the bucket, never over HTTPS through CloudFront. */
    public function testDownloadsOurOwnVideosFromTheBucket(): void
    {
        $bucket = new FakeBucket([new Response(200, ['Content-Type' => 'video/mp4'], 'MP4DATA')]);
        $uploader = new InternetArchiveUploader(null, null, null, null, null, $bucket->reader);
        $downloader = (new \ReflectionProperty($uploader, 'downloader'))->getValue($uploader);

        $path = $downloader('https://video.richmondsunlight.com/house/floor/20260216-18637.mp4');

        try {
            $this->assertStringEndsWith('.mp4', $path);
            $this->assertSame('MP4DATA', file_get_contents($path));
            $this->assertSame(['/video.richmondsunlight.com/house/floor/20260216-18637.mp4'], $bucket->requestedPaths());
        } finally {
            @unlink($path);
        }
    }
}

class TestLogger extends \Log
{
    public array $entries = [];

    public function put($message, $level = 3)
    {
        $this->entries[] = ['level' => $level, 'message' => $message];
        return true;
    }
}
