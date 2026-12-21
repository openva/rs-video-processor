#!/usr/bin/env php
<?php

/**
 * Correct speakers linked to someone who held no office on the video's date (see
 * SpeakerLinkRepairer). Each such row is matched again against the people then in
 * office, and linked to whoever matches, or to no one.
 *
 * With --every-link, links to people in office are matched again too, and changed
 * only where plainly wrong: in December 2026 that relinked about 1,000 rows
 * ("WILLIAMS GRAVES" from Wren Williams to Angelia Williams Graves, "Senator
 * McWaters" from Frank Wagner to Jeff McWaters) and unlinked about 1,800 (committee
 * staff such as "Hatcher", "Delegate Cole" when two Coles sat, and OCR noise, some
 * of it a garbled older chyron that was linked right).
 *
 * Without --apply, only reports. The website caches each legislator's clips for a day,
 * so corrected pages change within 24 hours.
 *
 * Usage:
 *   php bin/repair_speaker_links.php                  # dry run: report what would change
 *   php bin/repair_speaker_links.php --file-id=5136   # one video
 *   php bin/repair_speaker_links.php --apply          # repair
 *   php bin/repair_speaker_links.php --apply --limit=20   # repair at most 20 videos
 *   php bin/repair_speaker_links.php --verbose        # list every row, not only the totals
 *   php bin/repair_speaker_links.php --every-link     # dry run over links to people in office too
 */

declare(strict_types=1);

use RichmondSunlight\VideoProcessor\Analysis\Speakers\LegislatorDirectory;
use RichmondSunlight\VideoProcessor\Maintenance\SpeakerLinkRepairer;

$app = require __DIR__ . '/bootstrap.php';
$pdo = $app->pdo;
$log = $app->log;

$options = getopt('', ['apply', 'limit:', 'file-id:', 'verbose', 'every-link']);
$apply = isset($options['apply']);
$limit = isset($options['limit']) ? max(1, (int) $options['limit']) : PHP_INT_MAX;
$verbose = isset($options['verbose']) || isset($options['file-id']);

$repairer = new SpeakerLinkRepairer($pdo, new LegislatorDirectory($pdo), isset($options['every-link']));
$names = $pdo->query('SELECT id, name FROM people')->fetchAll(PDO::FETCH_KEY_PAIR);
$name = static fn(?int $id): string => $id === null ? 'no one' : ($names[$id] ?? '#' . $id);
$totals = ['videos' => 0, 'relinked' => 0, 'unlinked' => 0];

$process = static function (int $fileId) use ($repairer, $apply, $verbose, $name, &$totals, $pdo, $log): void {
    try {
        $changes = $apply ? $repairer->repair($fileId) : $repairer->inspect($fileId);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        echo sprintf("  File #%d: FAILED: %s\n", $fileId, $e->getMessage());
        $log->put(sprintf('Speaker link repair failed for file #%d: %s', $fileId, $e->getMessage()), 5);
        return;
    }
    if ($changes === []) {
        return;
    }
    $totals['videos']++;
    foreach ($changes as $change) {
        $totals[$change['to'] === null ? 'unlinked' : 'relinked']++;
        if ($verbose) {
            echo sprintf(
                "  File #%d: \"%s\": %s %s to %s\n",
                $fileId,
                str_replace(["\r", "\n"], ' ', $change['raw_text']),
                $name($change['from']),
                $apply ? 'changed' : 'would change',
                $name($change['to'])
            );
        }
    }
};

if (isset($options['file-id'])) {
    $process((int) $options['file-id']);
} else {
    $afterId = 0;
    while ($totals['videos'] < $limit && ($ids = $repairer->candidates($afterId, 200)) !== []) {
        foreach ($ids as $fileId) {
            $process($fileId);
            $afterId = $fileId;
            if ($totals['videos'] >= $limit) {
                break;
            }
        }
        echo sprintf("  ...through file #%d: %d videos so far\n", $afterId, $totals['videos']);
    }
}

echo sprintf(
    "%s %d videos: %d speakers %s to someone in office, %d %s.\n",
    $apply ? 'Repaired' : 'Would repair',
    $totals['videos'],
    $totals['relinked'],
    $apply ? 'relinked' : 'to relink',
    $totals['unlinked'],
    $apply ? 'unlinked' : 'to unlink'
);
