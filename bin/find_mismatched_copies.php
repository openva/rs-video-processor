#!/usr/bin/env php
<?php

/**
 * List videos whose copy on archive.org or S3 (files.path) is not the length of
 * the original recording, and so is probably another meeting's video, and
 * optionally send them through the pipeline again.
 *
 * This is the cheap first check: it reads only each copy's header, our own
 * from the bucket rather than through CloudFront. In December 2026 it found 64
 * videos from 2020 on playing another meeting, all copied before S3 keys and
 * archive identifiers carried the file ID (2026-10).
 *
 * --requeue sends back through the pipeline only the copies WrongCopyRepair
 * judges plainly wrong and downloadable again (VideoRequeuer: their
 * screenshots, bills, speakers and transcript are discarded). The rest are
 * listed for a person to look at. Nothing is deleted from S3 or the Internet
 * Archive: an old archive item keeps the wrong video, and the video gets a
 * new item (va-{chamber}-{date}-{id}), or, if it already has one, the right
 * video replaces the wrong one in it.
 *
 * Usage:
 *   php bin/find_mismatched_copies.php                    # every copy
 *   php bin/find_mismatched_copies.php --since=2026-01-01 # copies of recent videos only
 *   php bin/find_mismatched_copies.php --id=15141         # one video
 *   php bin/find_mismatched_copies.php --verbose          # list the ones that could not be checked too
 *   php bin/find_mismatched_copies.php --requeue          # say which would be sent through again
 *   php bin/find_mismatched_copies.php --requeue --apply  # send them through again
 */

declare(strict_types=1);

use RichmondSunlight\VideoProcessor\Bootstrap\AppBootstrap;
use RichmondSunlight\VideoProcessor\Fetcher\BucketReader;
use RichmondSunlight\VideoProcessor\Fetcher\S3ClientFactory;
use RichmondSunlight\VideoProcessor\Maintenance\CopyDurationCheck;
use RichmondSunlight\VideoProcessor\Maintenance\VideoRequeuer;
use RichmondSunlight\VideoProcessor\Maintenance\WrongCopyRepair;

$app = require __DIR__ . '/bootstrap.php';
$pdo = $app->pdo;

$options = getopt('', ['since:', 'id:', 'verbose', 'requeue', 'apply']);
$requeue = isset($options['requeue']);
$apply = $requeue && isset($options['apply']);
if (isset($options['apply']) && !$requeue) {
    fwrite(STDERR, "--apply only goes with --requeue.\n");
    exit(1);
}

$sql = "SELECT id, chamber, date, title, path, length, video_index_cache FROM files
        WHERE type = 'video'
          AND (path LIKE 'https://archive.org/%' OR path LIKE 'https://video.richmondsunlight.com/%')";
$params = [];
if (isset($options['id'])) {
    $sql .= ' AND id = :id';
    $params[':id'] = (int) $options['id'];
}
if (isset($options['since'])) {
    $sql .= ' AND date >= :since';
    $params[':since'] = (string) $options['since'];
}
$stmt = $pdo->prepare($sql . ' ORDER BY date DESC, id DESC');
$stmt->execute($params);
$files = $stmt->fetchAll(PDO::FETCH_ASSOC);

printf("Checking %d cop%s.\n\n", count($files), count($files) === 1 ? 'y' : 'ies');

// Our own copies are measured through a presigned S3 URL: free within AWS,
// and never through CloudFront, which bills for every byte.
$bucket = new BucketReader(S3ClientFactory::create(AWS_ACCESS_KEY, AWS_SECRET_KEY, AWS_REGION), BucketReader::PUBLIC_HOST, $app->log);
$check = new CopyDurationCheck(static function (string $url) use ($bucket): ?float {
    return CopyDurationCheck::ffprobe($bucket->presignedUrl($url, '+15 minutes') ?? $url);
});
$repair = new WrongCopyRepair();
// Measuring every copy takes hours, longer than the database keeps an idle
// connection open, so each requeue gets a connection of its own.
$connect = AppBootstrap::connectionFactory();

$tally = ['match' => 0, 'mismatch' => 0, 'unknown' => 0];
$mismatched = [];
$actions = ['requeue' => [], 'check' => []];
foreach ($files as $file) {
    $result = $check->check($file);
    $tally[$result['status']]++;
    if ($result['status'] === 'unknown' && isset($options['verbose'])) {
        printf("#%d %s %s %s: %s\n   %s\n", $file['id'], $file['chamber'], $file['date'], $file['title'], $result['reason'], $file['path']);
    }
    if ($result['status'] !== 'mismatch') {
        continue;
    }

    $mismatched[] = (int) $file['id'];
    $decision = $repair->decide($file, $result);
    $actions[$decision['action']][] = (int) $file['id'];
    $label = 'left for a person';
    if ($decision['action'] === 'requeue') {
        $label = $apply ? 'REQUEUED' : 'would requeue';
    }
    printf(
        "#%d %s %s %s: %s\n   %s\n",
        $file['id'],
        $file['chamber'],
        $file['date'],
        $file['title'],
        $requeue ? $label . ': ' . $decision['reason'] : $result['reason'],
        $file['path']
    );

    if ($apply && $decision['action'] === 'requeue') {
        try {
            (new VideoRequeuer($connect()))->requeue((int) $file['id']);
        } catch (Throwable $e) {
            echo '   NOT requeued: ' . $e->getMessage() . "\n";
        }
    }
}

printf("\nSame length: %d. Different length: %d. Could not check: %d.\n", $tally['match'], $tally['mismatch'], $tally['unknown']);
if ($mismatched) {
    echo "\nIDs of copies that are a different length:\n" . implode(', ', $mismatched) . "\n";
}
if ($requeue) {
    printf(
        "\n%d %s through the pipeline again; %d left for a person to look at.%s\n",
        count($actions['requeue']),
        $apply ? 'sent' : 'would be sent',
        count($actions['check']),
        $apply ? '' : ' Nothing was changed; add --apply to requeue.'
    );
}
