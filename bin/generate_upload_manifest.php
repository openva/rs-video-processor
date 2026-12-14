#!/usr/bin/env php
<?php

/**
 * Generates a manifest of Senate YouTube videos that are missing from S3
 * and uploads it to s3://video.richmondsunlight.com/uploads/manifest.json.
 *
 * The manifest is consumed by scripts/fetch_youtube_uploads.sh, which runs
 * locally to download the videos and upload them back to the uploads/ prefix.
 * Which videos are listed is decided by UploadManifest.
 */

declare(strict_types=1);

use RichmondSunlight\VideoProcessor\Fetcher\S3ClientFactory;
use RichmondSunlight\VideoProcessor\Fetcher\UploadManifest;

$app = require __DIR__ . '/bootstrap.php';
$pdo = $app->pdo;
$log = $app->log;

$videos = (new UploadManifest($pdo))->videos();

if (empty($videos)) {
    $log->put('Upload manifest: no missing Senate YouTube videos.', 3);
    exit(0);
}

$manifest = [
    'generated_at' => date(DATE_ATOM),
    'count'        => count($videos),
    'videos'       => $videos,
];

$s3Client = S3ClientFactory::create(AWS_ACCESS_KEY, AWS_SECRET_KEY, AWS_REGION);

$s3Client->putObject([
    'Bucket'      => 'video.richmondsunlight.com',
    'Key'         => 'uploads/manifest.json',
    'Body'        => json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
    'ContentType' => 'application/json',
    'ACL'         => 'public-read',
]);

$log->put(sprintf('Upload manifest written: %d video(s) pending.', count($videos)), 3);
