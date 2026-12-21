#!/usr/bin/env php
<?php

/**
 * Correct the vote tallies that speech recognition mis-heard in transcripts stored before
 * December 2026: "Eyes 39 knows zero" becomes "Ayes 39, nos 0" (see VoteTally,
 * VoteTallyRepairer). New transcripts are corrected as they are written.
 *
 * Reads every video with a transcript, a batch at a time. Without --apply, only reports.
 *
 * Usage:
 *   php bin/repair_vote_tallies.php                  # dry run: report what would change
 *   php bin/repair_vote_tallies.php --file-id=14736  # one video
 *   php bin/repair_vote_tallies.php --apply          # repair
 *   php bin/repair_vote_tallies.php --apply --limit=20   # repair at most 20 videos
 *   php bin/repair_vote_tallies.php --verbose        # list every video, not only the totals
 */

declare(strict_types=1);

use RichmondSunlight\VideoProcessor\Maintenance\VoteTallyRepairer;

$app = require __DIR__ . '/bootstrap.php';
$pdo = $app->pdo;
$log = $app->log;

$options = getopt('', ['apply', 'limit:', 'file-id:', 'verbose']);
$apply = isset($options['apply']);
$limit = isset($options['limit']) ? max(1, (int) $options['limit']) : PHP_INT_MAX;
$verbose = isset($options['verbose']) || isset($options['file-id']);

$repairer = new VoteTallyRepairer($pdo);
$videos = 0;
$rows = 0;

$process = static function (int $fileId) use ($repairer, $apply, $verbose, $pdo, $log, &$videos, &$rows): void {
    try {
        $corrected = $apply ? $repairer->repair($fileId) : $repairer->inspect($fileId);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        echo sprintf("  File #%d: FAILED: %s\n", $fileId, $e->getMessage());
        $log->put(sprintf('Vote tally repair failed for file #%d: %s', $fileId, $e->getMessage()), 5);
        return;
    }
    if ($corrected > 0) {
        $videos++;
        $rows += $corrected;
        if ($verbose) {
            echo sprintf("  File #%d: %s %d rows\n", $fileId, $apply ? 'corrected' : 'would correct', $corrected);
        }
    }
};

if (isset($options['file-id'])) {
    $process((int) $options['file-id']);
} else {
    $afterId = 0;
    while ($videos < $limit && ($ids = $repairer->candidates($afterId, 200)) !== []) {
        foreach ($ids as $fileId) {
            $process($fileId);
            $afterId = $fileId;
            if ($videos >= $limit) {
                break;
            }
        }
        echo sprintf("  ...through file #%d: %d videos to correct so far\n", $afterId, $videos);
    }
}

echo sprintf("\n%s %d rows in %d videos.\n", $apply ? 'Corrected' : 'Would correct', $rows, $videos);
if (!$apply && $videos > 0) {
    echo "Dry run. Run again with --apply to correct them.\n";
}
if ($apply && $videos > 0) {
    $log->put(sprintf('Corrected the vote tallies in %d transcript rows of %d videos.', $rows, $videos), 3);
}
