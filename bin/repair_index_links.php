#!/usr/bin/env php
<?php

/**
 * Repair impossible video_index links (see LinkAudit): unlink them and resolve the rows again
 * with the resolvers as they now are. With --resolve-unlinked, also resolve every video's rows
 * that were never linked, such as the bills of reconvened sessions and interim meetings, whose
 * dates were in no session until December 2026.
 *
 * Without --apply, only reports what would be unlinked. The website caches clips for a day.
 *
 * Usage:
 *   php bin/repair_index_links.php                          # dry run
 *   php bin/repair_index_links.php --file-id=18758 --apply  # one video
 *   php bin/repair_index_links.php --apply                  # every video with an impossible link
 *   php bin/repair_index_links.php --apply --resolve-unlinked   # and every video with rows unlinked
 *   php bin/repair_index_links.php --apply --since=2020-01-01   # only videos from a date on
 *   php bin/repair_index_links.php --apply --after-id=5000      # resume after a file ID
 *   php bin/repair_index_links.php --verbose                # list every row
 */

declare(strict_types=1);

use RichmondSunlight\VideoProcessor\Maintenance\IndexLinkRepairer;
use RichmondSunlight\VideoProcessor\Maintenance\LinkAudit;
use RichmondSunlight\VideoProcessor\Resolution\RawTextResolver;

$app = require __DIR__ . '/bootstrap.php';
$pdo = $app->pdo;
$log = $app->log;

$options = getopt('', ['apply', 'file-id:', 'since:', 'after-id:', 'resolve-unlinked', 'verbose']);
$apply = isset($options['apply']);
$verbose = isset($options['verbose']) || isset($options['file-id']);
$since = $options['since'] ?? null;

$audit = new LinkAudit($pdo);
$repairer = new IndexLinkRepairer($pdo, $audit, new RawTextResolver($pdo));
$totals = ['videos' => 0, 'unlinked' => 0, 'relinked' => 0];
$byCheck = [];

$repair = static function (int $fileId) use ($repairer, $apply, $verbose, &$totals, &$byCheck, $pdo, $log): void {
    try {
        if ($apply) {
            $result = $repairer->repair($fileId);
        } else {
            $result = ['findings' => $repairer->inspect($fileId), 'resolved' => 0];
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        echo sprintf("  File #%d: FAILED: %s\n", $fileId, $e->getMessage());
        $log->put(sprintf('Index link repair failed for file #%d: %s', $fileId, $e->getMessage()), 5);
        return;
    }
    if ($result['findings'] === [] && $result['resolved'] === 0) {
        return;
    }
    $totals['videos']++;
    $totals['unlinked'] += count($result['findings']);
    $totals['relinked'] += $result['resolved'];
    foreach ($result['findings'] as $finding) {
        $byCheck[$finding['check']] = ($byCheck[$finding['check']] ?? 0) + 1;
        if ($verbose) {
            echo sprintf(
                "  File #%d: %s \"%s\" (%s #%d)\n",
                $fileId,
                $apply ? 'unlinked' : 'would unlink',
                str_replace(["\r", "\n"], ' ', $finding['raw_text']),
                $finding['check'],
                $finding['linked_id']
            );
        }
    }
    if ($verbose && $apply) {
        echo sprintf("  File #%d: %d rows linked\n", $fileId, $result['resolved']);
    }
};

if (isset($options['file-id'])) {
    $repair((int) $options['file-id']);
} else {
    $afterId = (int) ($options['after-id'] ?? 0);
    while (($ids = $audit->videos($afterId, 200, $since)) !== []) {
        foreach ($ids as $fileId) {
            $repair($fileId);
            $afterId = $fileId;
        }
        echo sprintf("  ...impossible links through file #%d: %d videos so far\n", $afterId, $totals['videos']);
    }

    if (isset($options['resolve-unlinked'])) {
        if (!$apply) {
            echo "--resolve-unlinked changes the database; it runs only with --apply.\n";
        } else {
            $afterId = (int) ($options['after-id'] ?? 0);
            $resolved = 0;
            while (($ids = $repairer->unresolvedVideos($afterId, 200, $since)) !== []) {
                foreach ($ids as $fileId) {
                    $resolved += $repairer->resolve($fileId);
                    $afterId = $fileId;
                }
                echo sprintf("  ...unlinked rows through file #%d: %d rows linked so far\n", $afterId, $resolved);
            }
            $totals['relinked'] += $resolved;
        }
    }
}

ksort($byCheck);
echo sprintf(
    "%s %d videos: %d impossible links %s (%s); %d rows linked.\n",
    $apply ? 'Repaired' : 'Would repair',
    $totals['videos'],
    $totals['unlinked'],
    $apply ? 'unlinked' : 'to unlink',
    $byCheck === [] ? 'none' : implode(', ', array_map(fn($k, $v) => "{$k}: {$v}", array_keys($byCheck), $byCheck)),
    $totals['relinked']
);
