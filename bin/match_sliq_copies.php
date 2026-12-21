#!/usr/bin/env php
<?php

/**
 * Match House videos never downloaded from Sliq, which went away in December
 * 2026, to the House's YouTube copies (SliqCopyFinder), and with --apply point
 * them at those copies. scripts/fetch_youtube_uploads.sh then copies them, as
 * it does the Senate's videos.
 *
 * Without --apply it changes nothing: it lists each video, the copy it would
 * use, and why. Videos it can't match with confidence are only listed.
 *
 * --wrong-copies takes House videos that were downloaded from Sliq but whose
 * copy is another meeting's (bin/find_mismatched_copies.php lists them; they
 * can't be requeued, since Sliq is gone). They are matched by the length in
 * Sliq's listing, and applying a match also discards their screenshots, bills,
 * speakers and transcript, which came from the other meeting.
 *
 * Usage:
 *   php bin/match_sliq_copies.php           # list the matches
 *   php bin/match_sliq_copies.php --apply   # and apply them
 *   php bin/match_sliq_copies.php --wrong-copies=18899,18898 [--apply]
 */

declare(strict_types=1);

use GuzzleHttp\Client;
use RichmondSunlight\VideoProcessor\Maintenance\SliqCopyFinder;
use RichmondSunlight\VideoProcessor\Scraper\House\HouseVideoSiteScraper;
use RichmondSunlight\VideoProcessor\Scraper\Http\GuzzleHttpClient;
use RichmondSunlight\VideoProcessor\Scraper\Http\RateLimitedHttpClient;

$app = require __DIR__ . '/bootstrap.php';
$options = getopt('', ['apply', 'wrong-copies:']);
$apply = isset($options['apply']);
$wrongCopies = array_values(array_filter(array_map('intval', explode(',', (string) ($options['wrong-copies'] ?? '')))));

$http = new RateLimitedHttpClient(new GuzzleHttpClient(new Client([
    'timeout' => 60,
    'connect_timeout' => 10,
    'headers' => ['User-Agent' => 'RS-Video-Processor (+https://richmondsunlight.com/)'],
])), 1.0, 3, 5.0);
$finder = new SliqCopyFinder($app->pdo, new HouseVideoSiteScraper($http));

$counts = ['matched' => 0, 'ambiguous' => 0, 'none' => 0];
foreach ($finder->find($wrongCopies) as $finding) {
    $counts[$finding['status']]++;
    printf(
        "#%d%s %s %s: %s%s (%s)\n",
        $finding['file_id'],
        $finding['wrong_copy'] ? ' (wrong copy)' : '',
        $finding['date'],
        $finding['title'],
        $finding['status'],
        $finding['youtube_id'] ? ' → ' . $finding['youtube_id'] . ' "' . $finding['youtube_title'] . '"' : '',
        $finding['reason']
    );
    if ($apply && $finding['status'] === 'matched') {
        $finder->apply($finding);
    }
}

printf(
    "\n%d matched%s, %d ambiguous, %d unmatched.\n",
    $counts['matched'],
    $apply ? ' and applied' : ' (run with --apply to apply them)',
    $counts['ambiguous'],
    $counts['none']
);
