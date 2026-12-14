#!/usr/bin/env php
<?php

/**
 * Recompute the times of House speaker markers taken from the House site's
 * speaker list.
 *
 * Until 2026-10, those times were measured from the first speaker rather than
 * from the start of the recording, so every speaker in a video that opened with
 * a recess or "at ease" card was placed too early by the length of that card.
 * Until 2026-12, a list that opened with an entry made before the recording
 * began had its recorded start thrown out, which put its speakers late, often
 * past the end of the video (see SpeakerTimeline::recordingStart()).
 * Names already matched to legislators keep their match.
 *
 * Usage:
 *   php bin/reindex_speaker_times.php                 # list the videos whose markers would change
 *   php bin/reindex_speaker_times.php --apply         # re-index them
 *   php bin/reindex_speaker_times.php --id=18897      # one video only (with or without --apply)
 */

declare(strict_types=1);

use RichmondSunlight\VideoProcessor\Analysis\Metadata\MetadataIndexer;

$app = require __DIR__ . '/bootstrap.php';
$pdo = $app->pdo;

$options = getopt('', ['apply', 'id:']);
$apply = isset($options['apply']);

$sql = "SELECT id, date, title, video_index_cache FROM files
        WHERE chamber = 'house' AND video_index_cache LIKE '%\"speakers\": [%'";
$params = [];
if (isset($options['id'])) {
    $sql .= ' AND id = :id';
    $params[':id'] = (int) $options['id'];
}
$stmt = $pdo->prepare($sql . ' ORDER BY date DESC');
$stmt->execute($params);

$indexer = new MetadataIndexer($pdo);
$stored = $pdo->prepare("SELECT raw_text, time FROM video_index WHERE file_id = :id AND type = 'legislator' ORDER BY time, raw_text");
$moved = 0;
$unchanged = 0;

foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $metadata = json_decode((string) $row['video_index_cache'], true);
    if (!is_array($metadata) || empty($metadata['speakers'])) {
        continue;
    }

    // Index into a scratch table to see what the indexer would write now.
    $scratch = new PDO('sqlite::memory:');
    $scratch->exec('CREATE TABLE video_index (id INTEGER PRIMARY KEY, file_id INTEGER, time TEXT, screenshot TEXT,
        raw_text TEXT, type TEXT, linked_id INTEGER, ignored TEXT, date_created TEXT)');
    (new MetadataIndexer($scratch))->index((int) $row['id'], $metadata);
    $wanted = $scratch->query('SELECT raw_text, time FROM video_index ORDER BY time, raw_text')->fetchAll(PDO::FETCH_ASSOC);

    $stored->execute([':id' => (int) $row['id']]);
    $current = $stored->fetchAll(PDO::FETCH_ASSOC);
    if ($current == $wanted) {
        $unchanged++;
        continue;
    }

    $first = static fn(array $rows): string => $rows[0]['time'] ?? '-';
    echo sprintf(
        "#%-6d %s  %d markers, first at %s; would be %d, first at %s  %s\n",
        (int) $row['id'],
        $row['date'],
        count($current),
        $first($current),
        count($wanted),
        $first($wanted),
        $row['title']
    );
    $moved++;

    if ($apply) {
        $indexer->index((int) $row['id'], $metadata);
    }
}

echo sprintf(
    "\n%d video(s) %s, %d already right.%s\n",
    $moved,
    $apply ? 're-indexed' : 'would be re-indexed',
    $unchanged,
    $apply ? '' : ' Nothing was changed; add --apply to re-index.'
);
