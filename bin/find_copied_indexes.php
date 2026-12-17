#!/usr/bin/env php
<?php

/**
 * List videos whose bills and speakers were read from another meeting's
 * recording (CopiedIndexFinder), and optionally send them through the
 * pipeline again.
 *
 * find_mismatched_copies.php measures the copy a video has now; this looks at
 * what was read from the copy it had. 18633, the 2026-02-13 floor session,
 * passes the first (its copy is right) and fails this (its index is that
 * day's Rehabilitation and Social Services meeting's). In December 2026 it
 * found 13 such groups, 23 videos, all from January to March 2026.
 *
 * A group whose recordings differ in length shares one index between
 * different meetings. Nothing says which, if any, the index belongs to, so
 * --requeue sends every one of them through again (VideoRequeuer: their
 * screenshots, bills, speakers and transcript are discarded), if
 * WrongCopyRepair finds it can be downloaded again; the rest are listed for
 * a person. A group of one length is one recording stored twice: listed only.
 *
 * Usage:
 *   php bin/find_copied_indexes.php                    # every video
 *   php bin/find_copied_indexes.php --since=2026-01-01 # recent videos only
 *   php bin/find_copied_indexes.php --requeue          # say which would be sent through again
 *   php bin/find_copied_indexes.php --requeue --apply  # send them through again
 */

declare(strict_types=1);

use RichmondSunlight\VideoProcessor\Maintenance\CopiedIndexFinder;
use RichmondSunlight\VideoProcessor\Maintenance\VideoRequeuer;
use RichmondSunlight\VideoProcessor\Maintenance\WrongCopyRepair;

$app = require __DIR__ . '/bootstrap.php';
$pdo = $app->pdo;

$options = getopt('', ['since:', 'requeue', 'apply']);
$requeue = isset($options['requeue']);
$apply = $requeue && isset($options['apply']);
if (isset($options['apply']) && !$requeue) {
    fwrite(STDERR, "--apply only goes with --requeue.\n");
    exit(1);
}

$groups = (new CopiedIndexFinder($pdo))->find(isset($options['since']) ? (string) $options['since'] : null);

$file = $pdo->prepare('SELECT id, chamber, date, title, video_index_cache FROM files WHERE id = :id');
$repair = new WrongCopyRepair();
$requeuer = new VideoRequeuer($pdo);
$actions = ['requeue' => [], 'check' => []];
$duplicates = 0;

foreach ($groups as $group) {
    $copied = $group['kind'] === 'copied';
    printf(
        "%s: %s share one index (%d%% of rows alike)%s\n",
        $group['date'],
        implode(', ', array_map(fn($id) => "#{$id}", $group['files'])),
        (int) round($group['overlap'] * 100),
        $copied ? '' : '; one recording stored twice, so left alone'
    );
    if (!$copied) {
        $duplicates++;
    }

    foreach ($group['files'] as $id) {
        $file->execute([':id' => $id]);
        $row = $file->fetch(PDO::FETCH_ASSOC);
        $length = $group['lengths'][$id];
        $line = sprintf(
            '   #%d %s %s, %s',
            $id,
            $row['chamber'],
            $row['title'],
            $length === null ? 'length unknown' : gmdate('G:i:s', $length) . ' long'
        );
        if (!$copied || !$requeue) {
            echo $line . "\n";
            continue;
        }

        $others = implode(', ', array_map(fn($o) => "#{$o}", array_diff($group['files'], [$id])));
        $decision = $repair->decideCopiedIndex($row, "its bills and speakers are also {$others}'s");
        $actions[$decision['action']][] = $id;
        $label = $decision['action'] === 'requeue' ? ($apply ? 'REQUEUED' : 'would requeue') : 'left for a person';
        printf("%s\n      %s: %s\n", $line, $label, $decision['reason']);

        if ($apply && $decision['action'] === 'requeue') {
            try {
                $requeuer->requeue($id);
            } catch (Throwable $e) {
                echo '      NOT requeued: ' . $e->getMessage() . "\n";
            }
        }
    }
}

printf(
    "\n%d group%s: %d of different meetings sharing an index, %d of one recording stored twice.\n",
    count($groups),
    count($groups) === 1 ? '' : 's',
    count($groups) - $duplicates,
    $duplicates
);
if ($requeue) {
    printf(
        "%d %s through the pipeline again; %d left for a person to look at.%s\n",
        count($actions['requeue']),
        $apply ? 'sent' : 'would be sent',
        count($actions['check']),
        $apply ? '' : ' Nothing was changed; add --apply to requeue.'
    );
}
