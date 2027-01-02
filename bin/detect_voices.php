#!/usr/bin/env php
<?php

/**
 * Match each video's voices to legislators: the voice stage. Computes a video's
 * voice numbers from its audio the first time (bin/voice_windows.py) and keeps
 * them in the bucket, then names each 10-second stretch whose voice is close
 * enough to the voiceprint of someone in office that day, and stores the turns
 * that makes (voice_turns). bin/build_voiceprints.php asks for videos to be
 * matched again when the voiceprints change.
 *
 * Usage:
 *   php bin/detect_voices.php                        # up to 5 videos
 *   php bin/detect_voices.php --limit=50
 *   php bin/detect_voices.php --rematch --limit=200  # only videos asked for again: no audio
 */

declare(strict_types=1);

use RichmondSunlight\VideoProcessor\Analysis\Voice\PythonVoiceWindowComputer;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceJobQueue;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceMatcher;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceprintStore;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceProcessor;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceTurnWriter;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceWindowStore;
use RichmondSunlight\VideoProcessor\Bootstrap\AppBootstrap;
use RichmondSunlight\VideoProcessor\Fetcher\BucketReader;
use RichmondSunlight\VideoProcessor\Fetcher\S3ClientFactory;
use RichmondSunlight\VideoProcessor\Jobs\JobLedger;
use RichmondSunlight\VideoProcessor\Jobs\StageRunner;
use RichmondSunlight\VideoProcessor\Transcripts\AudioExtractor;

$app = require __DIR__ . '/bootstrap.php';
$log = $app->log;

$limit = 5;
$rematch = in_array('--rematch', $argv, true);
foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = (int) $m[1];
    }
}

$pdoFactory = AppBootstrap::connectionFactory();
$s3 = S3ClientFactory::create(AWS_ACCESS_KEY, AWS_SECRET_KEY, AWS_REGION);
// Videos are read straight from the bucket, not through CloudFront; archived
// ones, whose S3 copy is in Glacier, from archive.org (files.path).
$audio = new AudioExtractor(null, new BucketReader($s3, 'video.richmondsunlight.com', $log));
$pdo = $pdoFactory();
$processor = new VoiceProcessor(
    $pdo,
    new VoiceWindowStore($s3),
    $audio,
    new PythonVoiceWindowComputer(),
    new VoiceprintStore($pdo),
    new VoiceTurnWriter($pdo),
    VoiceMatcher::minSimilarity()
);
$runner = new StageRunner(new JobLedger($app->pdo, $pdoFactory), JobLedger::STAGE_VOICE, $log);

$turns = 0;
$matched = $runner->run(
    $limit,
    static fn() => (new VoiceJobQueue($pdoFactory()))->fetch(1, $rematch)[0] ?? null,
    static fn(int $fileId): int => $fileId,
    static function (int $fileId) use ($processor, &$turns): void {
        $turns += $processor->process($fileId);
    }
);

$log->put(sprintf('Matched voices in %d video(s); %d turn(s).', $matched, $turns), 3);
