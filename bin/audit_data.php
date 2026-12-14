#!/usr/bin/env php
<?php

/**
 * Check what the pipeline has stored about videos. Read-only.
 *
 * Impossible links (LinkAudit): speakers out of office or linked from text that is no name,
 * bills a video that day can't show or of another type than the chyron. Any found make the
 * exit status 1, and with --alert are logged at level 5 (so they reach Slack). Repair them
 * with bin/repair_index_links.php.
 *
 * Reported for a person to judge (IndexReport): times past the end of a video, and with
 * --coverage, the share of videos with bills, speakers and transcripts, by month.
 *
 * Usage:
 *   php bin/audit_data.php                       # every video
 *   php bin/audit_data.php --recent-days=30      # videos of the last 30 days (as the pipeline runs it)
 *   php bin/audit_data.php --file-id=18758       # one video
 *   php bin/audit_data.php --coverage            # and coverage by month, since 2024
 *   php bin/audit_data.php --coverage=2020-01-01 # since a date
 *   php bin/audit_data.php --verbose             # list every impossible link
 *   php bin/audit_data.php --alert               # log impossible links to Slack
 */

declare(strict_types=1);

use RichmondSunlight\VideoProcessor\Maintenance\IndexReport;
use RichmondSunlight\VideoProcessor\Maintenance\LinkAudit;

$app = require __DIR__ . '/bootstrap.php';
$pdo = $app->pdo;
$log = $app->log;

$options = getopt('', ['recent-days:', 'file-id:', 'coverage::', 'verbose', 'alert']);
$verbose = isset($options['verbose']) || isset($options['file-id']);
$since = isset($options['recent-days'])
    ? date('Y-m-d', strtotime('-' . max(1, (int) $options['recent-days']) . ' days'))
    : null;

$audit = new LinkAudit($pdo);
$totals = [];
$examples = [];
$videos = [];

$check = static function (int $fileId) use ($audit, $verbose, &$totals, &$examples, &$videos): void {
    foreach ($audit->findings($fileId) as $finding) {
        $totals[$finding['check']] = ($totals[$finding['check']] ?? 0) + 1;
        $videos[$finding['check']][$fileId] = true;
        $example = sprintf('file #%d "%s" -> %s #%d', $fileId, str_replace(["\r", "\n"], ' ', $finding['raw_text']), $finding['type'], $finding['linked_id']);
        if ($verbose) {
            echo '  ' . $finding['check'] . ': ' . $example . "\n";
        } elseif (count($examples[$finding['check']] ?? []) < 3 && !in_array($example, $examples[$finding['check']] ?? [], true)) {
            $examples[$finding['check']][] = $example;
        }
    }
};

if (isset($options['file-id'])) {
    $check((int) $options['file-id']);
} else {
    $afterId = 0;
    while (($ids = $audit->videos($afterId, 500, $since)) !== []) {
        foreach ($ids as $fileId) {
            $check($fileId);
            $afterId = $fileId;
        }
    }
}

echo "Impossible links" . ($since !== null ? " in videos since {$since}" : '') . ":\n";
if ($totals === []) {
    echo "  none\n";
} else {
    ksort($totals);
    foreach ($totals as $name => $count) {
        echo sprintf("  %s: %d rows in %d videos\n", $name, $count, count($videos[$name]));
        foreach ($examples[$name] ?? [] as $example) {
            echo "    e.g. {$example}\n";
        }
    }
    if (isset($options['alert'])) {
        $summary = implode(', ', array_map(fn($name, $count) => "{$name}: {$count}", array_keys($totals), $totals));
        $log->put('Data audit found impossible links (' . $summary . '). Run bin/repair_index_links.php.', 5);
    }
}

if (!isset($options['file-id'])) {
    $report = new IndexReport($pdo);
    $past = $report->timesPastEnd();
    echo sprintf(
        "Times past the end of the video: %d index rows in %d videos, %d transcript rows in %d videos.\n",
        $past['counts']['index_rows'],
        $past['counts']['index_videos'],
        $past['counts']['transcript_rows'],
        $past['counts']['transcript_videos']
    );
    if ($verbose && $past['videos'] !== []) {
        echo '  Videos: ' . implode(', ', $past['videos']) . "\n";
    }

    if (array_key_exists('coverage', $options)) {
        $from = is_string($options['coverage']) && $options['coverage'] !== '' ? $options['coverage'] : '2024-01-01';
        echo "\nShare of videos with linked bills, linked speakers and a transcript, since {$from}:\n";
        echo sprintf("  %-7s  %-6s  %-12s  %6s  %5s  %8s  %11s\n", 'month', 'chamber', 'kind', 'videos', 'bills', 'speakers', 'transcripts');
        foreach ($report->coverage($from) as $row) {
            echo sprintf(
                "  %-7s  %-6s  %-12s  %6d  %4d%%  %7d%%  %10d%%\n",
                $row['month'],
                $row['chamber'],
                $row['kind'],
                $row['videos'],
                $row['bills'],
                $row['speakers'],
                $row['transcripts']
            );
        }
    }
}

exit($totals === [] ? 0 : 1);
