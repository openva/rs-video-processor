<?php

// Stands in for `bin/transcribe_backlog.php --fetch` in AudioPrefetchTest:
// "extracts" two pieces of audio, or fails if the URL says to.

require __DIR__ . '/../../../includes/vendor/autoload.php';

$options = getopt('', ['id:', 'url:', 'dir:']);
if ($options['url'] === 'fail') {
    fwrite(STDERR, "archive.org said no\n");
    exit(1);
}
$made = $options['dir'] . '/transcript_chunks_' . uniqid('', true);
mkdir($made);
$chunks = [];
foreach ([0, 1] as $i) {
    file_put_contents($made . "/chunk_0000{$i}.mp3", "audio {$i}");
    $chunks[] = ['path' => $made . "/chunk_0000{$i}.mp3", 'offset' => (float) ($i * 1200)];
}
\RichmondSunlight\VideoProcessor\Transcripts\AudioPrefetch::store($options['dir'], (int) $options['id'], $chunks);
