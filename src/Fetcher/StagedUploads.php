<?php

namespace RichmondSunlight\VideoProcessor\Fetcher;

use Aws\S3\S3Client;
use PDO;

/**
 * The videos scripts/fetch_youtube_uploads.sh has staged in uploads/, named by
 * YouTube ID, for bin/process_uploads.php to give their files rows.
 *
 * PendingWork counts those it can process, so rs-machine starts the instance
 * for them: before December 2026 an upload waited until something else did.
 * Only an upload with a files row still waiting for a copy counts; and one
 * that fails validation is moved to REJECTED_PREFIX, since otherwise it would
 * start the instance again on every check.
 */
final class StagedUploads
{
    public const BUCKET = 'video.richmondsunlight.com';
    public const PREFIX = 'uploads/';
    public const REJECTED_PREFIX = 'uploads/rejected/';

    public function __construct(private S3Client $s3, private PDO $pdo, private string $bucket = self::BUCKET)
    {
    }

    /**
     * The staged videos, directly in uploads/ (not in rejected/).
     *
     * @return list<array{key:string, youtube_id:string}>
     */
    public function videos(): array
    {
        $videos = [];
        $pages = $this->s3->getPaginator('ListObjectsV2', ['Bucket' => $this->bucket, 'Prefix' => self::PREFIX, 'Delimiter' => '/']);
        foreach ($pages as $page) {
            foreach ($page['Contents'] ?? [] as $object) {
                $key = (string) $object['Key'];
                if (str_ends_with($key, '.mp4')) {
                    $videos[] = ['key' => $key, 'youtube_id' => basename($key, '.mp4')];
                }
            }
        }

        return $videos;
    }

    /**
     * The files row a staged video belongs to: one with this YouTube ID and
     * no copy of our own yet. Null if there is none, as for a video already
     * processed or never imported.
     *
     * @return array{id:int|string, chamber:string, committee_id:mixed, date:string, video_index_cache:string}|null
     */
    public function recordFor(string $youtubeId): ?array
    {
        $stmt = $this->pdo->prepare("
            SELECT id, chamber, committee_id, date, video_index_cache
            FROM files
            WHERE video_index_cache LIKE :pattern
              AND (path IS NULL OR path = '' OR (
                    path NOT LIKE 'https://video.richmondsunlight.com/%'
                    AND path NOT LIKE 'https://archive.org/%'
              ))
            LIMIT 1
        ");
        // video_index_cache is stored with JSON_PRETTY_PRINT: a space after the colon.
        $stmt->execute([':pattern' => '%"youtube_id": "' . $youtubeId . '"%']);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** How many staged videos bin/process_uploads.php would process now. */
    public function countPending(): int
    {
        $count = 0;
        foreach ($this->videos() as $video) {
            if ($this->recordFor($video['youtube_id']) !== null) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Move a staged video that isn't a usable video, and its captions, to
     * REJECTED_PREFIX, where a person can look at it and nothing counts it.
     *
     * @return string the video's new key
     */
    public function reject(string $youtubeId): string
    {
        $moved = self::REJECTED_PREFIX . $youtubeId . '.mp4';
        foreach ([$youtubeId . '.mp4', $youtubeId . '.en.vtt'] as $name) {
            $from = self::PREFIX . $name;
            if (!$this->s3->doesObjectExistV2($this->bucket, $from)) {
                continue;
            }
            $this->s3->copyObject([
                'Bucket' => $this->bucket,
                'Key' => self::REJECTED_PREFIX . $name,
                // YouTube IDs are letters, digits, - and _: nothing to encode.
                'CopySource' => $this->bucket . '/' . $from,
            ]);
            $this->s3->deleteObject(['Bucket' => $this->bucket, 'Key' => $from]);
        }

        return $moved;
    }
}
