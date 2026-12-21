<?php

namespace RichmondSunlight\VideoProcessor\Maintenance;

use RichmondSunlight\VideoProcessor\Fetcher\VideoDownloadQueue;

/**
 * Decides what to do about a copy (files.path) that may be another meeting's
 * recording, given CopyDurationCheck's verdict on it.
 *
 * Until 2026-10 S3 keys had no file ID and archive identifiers ended in the
 * title, so one video's copy could overwrite or stand in for another's: in
 * December 2026, 64 videos from 2020 on played another meeting, and their
 * screenshots, bills, speakers and caption timing came from it.
 *
 * Requeueing (VideoRequeuer) discards all of that and downloads the video
 * again from its source, so it is done only when the copy is measured
 * against the source's own record of its length, and the pipeline will
 * download it again. Anything else is listed for a person to look at.
 */
class WrongCopyRepair
{
    /**
     * @param array{date:string, video_index_cache:?string} $file
     * @param array{status:string, from:string, reason:string} $check from CopyDurationCheck::check()
     * @return array{action:string, reason:string} action is 'requeue', 'check' (list for a person), or 'none'
     */
    public function decide(array $file, array $check): array
    {
        if ($check['status'] !== 'mismatch') {
            return ['action' => 'none', 'reason' => $check['reason']];
        }
        if (!str_starts_with($check['from'], 'source record')) {
            return ['action' => 'check', 'reason' => $check['reason'] . '; files.length may itself be wrong, so check by hand'];
        }

        return $this->requeueIfDownloadable($file, $check['reason']);
    }

    /**
     * The same, for a video whose bills and speakers were read from another
     * meeting's recording (CopiedIndexFinder), whatever its copy is now.
     *
     * @param array{date:string, video_index_cache:?string} $file
     * @return array{action:string, reason:string} action is 'requeue' or 'check'
     */
    public function decideCopiedIndex(array $file, string $reason): array
    {
        return $this->requeueIfDownloadable($file, $reason);
    }

    /**
     * @param array{date:string, video_index_cache:?string} $file
     * @return array{action:string, reason:string}
     */
    private function requeueIfDownloadable(array $file, string $reason): array
    {
        $cache = json_decode((string) ($file['video_index_cache'] ?? ''), true);
        $cache = is_array($cache) ? $cache : [];
        $url = $cache['video_url'] ?? null;
        if (!is_string($url) || $url === '') {
            return ['action' => 'check', 'reason' => $reason . '; there is no source URL to download it from again'];
        }
        // Sliq has answered nothing since December 2026: a requeue would leave the video
        // with no copy. Its House YouTube copy has to be found instead.
        if (str_contains((string) parse_url($url, PHP_URL_HOST), 'sliq.net')) {
            return ['action' => 'check', 'reason' => $reason . '; its source is Sliq, which is gone: '
                . 'php bin/match_sliq_copies.php --wrong-copies=<IDs> finds its YouTube copy'];
        }
        $eventType = is_string($cache['event_type'] ?? null) ? $cache['event_type'] : null;
        if (!VideoDownloadQueue::wants((string) $file['date'], $eventType)) {
            return ['action' => 'check', 'reason' => $reason . '; videos of its kind and year are not downloaded, so a requeue would leave it with no copy'];
        }

        $how = preg_match('#^https?://(www\.)?(youtube\.com|youtu\.be)/#', $url)
            ? 'it will be listed for scripts/fetch_youtube_uploads.sh'
            : 'the pipeline will download it from ' . $url;

        return ['action' => 'requeue', 'reason' => $reason . '; ' . $how];
    }
}
