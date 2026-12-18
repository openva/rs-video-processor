<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Voice;

use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use RichmondSunlight\VideoProcessor\Transcripts\TranscriptBacklog;

/**
 * Voice numbers in the bucket, at voice/windows/{file id}.bin (standard
 * storage: about 2-4 MB an hour of video).
 */
final class VoiceWindowStore implements VoiceWindowStorage
{
    public const PREFIX = 'voice/windows/';

    public function __construct(private S3Client $s3, private string $bucket = TranscriptBacklog::BUCKET)
    {
    }

    public function get(int $fileId): ?VoiceWindows
    {
        try {
            $result = $this->s3->getObject(['Bucket' => $this->bucket, 'Key' => $this->key($fileId)]);
        } catch (S3Exception $e) {
            if ($e->getAwsErrorCode() === 'NoSuchKey') {
                return null;
            }
            throw $e;
        }

        return VoiceWindows::fromBytes((string) $result['Body']);
    }

    public function put(int $fileId, string $bytes): void
    {
        $this->s3->putObject([
            'Bucket' => $this->bucket,
            'Key' => $this->key($fileId),
            'Body' => $bytes,
            'ContentType' => 'application/octet-stream',
        ]);
    }

    public function fileIds(): array
    {
        $ids = [];
        foreach ($this->s3->getPaginator('ListObjectsV2', ['Bucket' => $this->bucket, 'Prefix' => self::PREFIX]) as $page) {
            foreach ($page['Contents'] ?? [] as $object) {
                if (preg_match('#^' . preg_quote(self::PREFIX, '#') . '(\d+)\.bin$#', $object['Key'], $m)) {
                    $ids[] = (int) $m[1];
                }
            }
        }
        sort($ids);

        return $ids;
    }

    private function key(int $fileId): string
    {
        return self::PREFIX . $fileId . '.bin';
    }
}
