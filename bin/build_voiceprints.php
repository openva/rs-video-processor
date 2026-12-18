#!/usr/bin/env php
<?php

/**
 * Rebuild every voiceprint from the voice numbers in the bucket and the
 * chyrons (or House speaker lists) of their videos, then ask for recent
 * videos, and those with no turns yet, to be matched again
 * (bin/detect_voices.php --rematch). Reads no audio. Runs at most once a week,
 * unless --force.
 *
 * Usage:
 *   php bin/build_voiceprints.php
 *   php bin/build_voiceprints.php --force
 */

declare(strict_types=1);

use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceprintRebuild;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceprintStore;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceWindowStore;
use RichmondSunlight\VideoProcessor\Fetcher\S3ClientFactory;
use RichmondSunlight\VideoProcessor\Jobs\JobLedger;

$app = require __DIR__ . '/bootstrap.php';
$log = $app->log;
$force = in_array('--force', $argv, true);

$rebuild = new VoiceprintRebuild(
    $app->pdo,
    new VoiceWindowStore(S3ClientFactory::create(AWS_ACCESS_KEY, AWS_SECRET_KEY, AWS_REGION)),
    new VoiceprintStore($app->pdo),
    new JobLedger($app->pdo),
    gmdate('Y-m-d H:i:s')
);

if (!$force && !$rebuild->due()) {
    echo "Voiceprints were built less than a week ago.\n";
    exit(0);
}

$result = $rebuild->run();
$log->put(sprintf(
    'Built %d voiceprint(s) from %d video(s); %d video(s) to match again.',
    $result['people'],
    $result['videos'],
    $result['requested']
), 3);
