<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Bills;

use Aws\S3\S3Client;
use GuzzleHttp\Client;
use RichmondSunlight\VideoProcessor\Fetcher\BucketReader;
use RuntimeException;

class ScreenshotManifestLoader
{
    private const BUCKET = 'video.richmondsunlight.com';

    private Client $http;

    /**
     * @param S3Client|null $s3 read manifests straight from the bucket rather
     *        than over HTTPS through Cloudflare, which from December 2026
     *        answered 403 to every .json there, and through CloudFront, which
     *        bills for every byte. HTTPS is tried only if S3 fails.
     */
    public function __construct(?Client $http = null, private ?S3Client $s3 = null, private string $bucket = self::BUCKET)
    {
        $this->http = $http ?? new Client(['timeout' => 120]);
    }

    /**
     * @return array<int,array{timestamp:int,full:string,thumb:?string}>
     */
    public function load(string $manifestUrl): array
    {
        if (str_starts_with($manifestUrl, 'file://')) {
            $contents = file_get_contents(substr($manifestUrl, 7));
        } elseif (($contents = $this->fromS3($this->normalizeUrl($manifestUrl))) === null) {
            $url = $this->normalizeUrl($manifestUrl);
            $response = $this->http->get($url);
            if ($response->getStatusCode() >= 400) {
                throw new RuntimeException('Unable to download screenshot manifest.');
            }
            $contents = (string) $response->getBody();
        }

        $data = json_decode($contents, true);
        if (!is_array($data)) {
            throw new RuntimeException('Screenshot manifest is malformed.');
        }
        $manifest = [];
        foreach ($data as $item) {
            $manifest[] = [
                'timestamp' => (int) ($item['timestamp'] ?? 0),
                'full' => (string) ($item['full'] ?? ''),
                'thumb' => $item['thumb'] ?? null,
            ];
        }
        return $manifest;
    }

    /** The manifest's contents from the bucket, or null to try HTTPS instead. */
    private function fromS3(string $url): ?string
    {
        $key = $this->s3 !== null ? BucketReader::keyOf($url) : null;
        if ($key === null) {
            return null;
        }
        try {
            return (string) $this->s3->getObject(['Bucket' => $this->bucket, 'Key' => $key])['Body'];
        } catch (\Aws\Exception\AwsException) {
            return null;
        }
    }

    private function normalizeUrl(string $url): string
    {
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }
        // Strip leading /video from legacy paths
        $path = preg_replace('#^/video/#', '/', $url);
        // Ensure leading slash
        if (!str_starts_with($path, '/')) {
            $path = '/' . $path;
        }
        return 'https://video.richmondsunlight.com' . $path;
    }
}
