<?php

namespace RichmondSunlight\VideoProcessor\Fetcher;

use PDO;

/**
 * The YouTube videos still without a copy of our own, for
 * scripts/fetch_youtube_uploads.sh to download and stage by hand
 * (bin/generate_upload_manifest.php publishes them): the Senate's, and since
 * the House left Sliq in December 2026, the House's.
 */
class UploadManifest
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Floor sessions first, then committees, then subcommittees; newest first within each.
     *
     * The years are VideoDownloadQueue's. A YouTube player in files.html does
     * not count as a copy: the download stage stores one when yt-dlp fails,
     * so the site has something to play. Until 2026-12 those videos were left
     * out here, and so were never downloaded, screenshotted or read for bills
     * and speakers.
     *
     * @return list<array{file_id:int, chamber:string, youtube_id:string, youtube_url:string, title:string, date:string, event_type:string}>
     */
    public function videos(): array
    {
        $stmt = $this->pdo->query("
            SELECT id, chamber, title, date, video_index_cache
            FROM files
            WHERE (path IS NULL OR path = '' OR (
                    path NOT LIKE 'https://video.richmondsunlight.com/%'
                    AND path NOT LIKE 'https://archive.org/%'
              ))
              AND video_index_cache IS NOT NULL
              AND video_index_cache LIKE '%\"youtube_id\": \"%'
              AND (date >= '" . VideoDownloadQueue::COMMITTEES_FROM . "'
                   OR (date >= '" . VideoDownloadQueue::FLOOR_FROM . "' AND video_index_cache LIKE '%\"event_type\": \"floor\"%'))
            ORDER BY date DESC
        ");

        $videos = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $cache = json_decode((string) $row['video_index_cache'], true);
            if (!is_array($cache)) {
                continue;
            }
            $youtubeId = $cache['youtube_id'] ?? null;
            $youtubeUrl = $cache['youtube_url'] ?? $cache['video_url'] ?? null;
            if (!$youtubeId || !$youtubeUrl) {
                continue;
            }
            $videos[] = [
                'file_id' => (int) $row['id'],
                'chamber' => (string) $row['chamber'],
                'youtube_id' => (string) $youtubeId,
                'youtube_url' => (string) $youtubeUrl,
                'title' => (string) $row['title'],
                'date' => (string) $row['date'],
                'event_type' => (string) ($cache['event_type'] ?? 'committee'),
            ];
        }

        $typePriority = ['floor' => 0, 'committee' => 1, 'subcommittee' => 2];
        usort($videos, static function (array $a, array $b) use ($typePriority): int {
            $pa = $typePriority[$a['event_type']] ?? 3;
            $pb = $typePriority[$b['event_type']] ?? 3;
            if ($pa !== $pb) {
                return $pa - $pb;
            }
            return strcmp($b['date'], $a['date']);
        });

        return $videos;
    }
}
