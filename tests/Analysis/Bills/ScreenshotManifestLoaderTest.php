<?php

namespace RichmondSunlight\VideoProcessor\Tests\Analysis\Bills;

use Aws\CommandInterface;
use Aws\MockHandler as AwsMockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Analysis\Bills\ScreenshotManifestLoader;

class ScreenshotManifestLoaderTest extends TestCase
{
    private const MANIFEST = '[{"timestamp":1,"full":"https://video.richmondsunlight.com/senate/floor/20240307-14776/00000001.jpg","thumb":null}]';

    /**
     * @param array<string,string> $objects key => contents; any other key is missing
     * @param string[] $requested filled with each bucket:key asked for
     */
    private function s3(array $objects, array &$requested): S3Client
    {
        $mock = new AwsMockHandler();
        $mock->append(function (CommandInterface $command) use ($objects, &$requested) {
            $requested[] = $command['Bucket'] . ':' . $command['Key'];
            if (!isset($objects[$command['Key']])) {
                return new S3Exception('NoSuchKey', $command);
            }
            return new Result(['Body' => Utils::streamFor($objects[$command['Key']])]);
        });

        return new S3Client([
            'region' => 'us-east-1',
            'version' => 'latest',
            'credentials' => ['key' => 'k', 'secret' => 's'],
            'handler' => $mock,
        ]);
    }

    private function http(MockHandler $mock): Client
    {
        return new Client(['handler' => HandlerStack::create($mock)]);
    }

    /**
     * Cloudflare, in front of video.richmondsunlight.com, answered 403 to every
     * .json from December 2026, so manifests are read from the bucket.
     */
    public function testReadsTheManifestFromS3(): void
    {
        $requested = [];
        $s3 = $this->s3(['senate/floor/20240307-14776/manifest.json' => self::MANIFEST], $requested);
        $loader = new ScreenshotManifestLoader($this->http(new MockHandler([])), $s3);

        $manifest = $loader->load('https://video.richmondsunlight.com/senate/floor/20240307-14776/manifest.json');

        $this->assertSame(['video.richmondsunlight.com:senate/floor/20240307-14776/manifest.json'], $requested);
        $this->assertCount(1, $manifest);
        $this->assertSame(1, $manifest[0]['timestamp']);
    }

    public function testReadsALegacyPathFromS3(): void
    {
        $requested = [];
        $s3 = $this->s3(['senate/floor/20240307-14776/manifest.json' => self::MANIFEST], $requested);
        $loader = new ScreenshotManifestLoader($this->http(new MockHandler([])), $s3);

        $loader->load('/video/senate/floor/20240307-14776/manifest.json');

        $this->assertSame(['video.richmondsunlight.com:senate/floor/20240307-14776/manifest.json'], $requested);
    }

    public function testFallsBackToHttpsWhenS3Fails(): void
    {
        $requested = [];
        $s3 = $this->s3([], $requested);
        $loader = new ScreenshotManifestLoader($this->http(new MockHandler([new Response(200, [], self::MANIFEST)])), $s3);

        $manifest = $loader->load('https://video.richmondsunlight.com/x/manifest.json');

        $this->assertCount(1, $requested);
        $this->assertCount(1, $manifest);
    }

    public function testUsesHttpsWithoutAnS3Client(): void
    {
        $loader = new ScreenshotManifestLoader($this->http(new MockHandler([new Response(200, [], self::MANIFEST)])));

        $this->assertCount(1, $loader->load('https://video.richmondsunlight.com/x/manifest.json'));
    }
}
