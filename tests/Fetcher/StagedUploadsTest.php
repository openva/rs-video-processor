<?php

namespace RichmondSunlight\VideoProcessor\Tests\Fetcher;

use Aws\Command;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Response;
use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Fetcher\StagedUploads;
use RichmondSunlight\VideoProcessor\Jobs\PendingWork;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;

class StagedUploadsTest extends TestCase
{
    /** @var list<array{string,array<string,mixed>}> every S3 call made, name and arguments */
    private array $calls = [];

    private function s3(array $results): S3Client
    {
        $mock = new MockHandler();
        foreach ($results as $result) {
            $mock->append(function (CommandInterface $command) use ($result) {
                $this->calls[] = [$command->getName(), $command->toArray()];
                return $result;
            });
        }

        return new S3Client([
            'region' => 'us-east-1',
            'version' => '2006-03-01',
            'credentials' => ['key' => 'k', 'secret' => 's'],
            'handler' => $mock,
        ]);
    }

    private function listing(string ...$keys): Result
    {
        return new Result(['Contents' => array_map(static fn(string $key): array => ['Key' => $key], $keys)]);
    }

    private function database(): PDO
    {
        $pdo = TestDatabaseFactory::create();
        $add = $pdo->prepare("INSERT INTO files (chamber, title, date, path, video_index_cache, date_created)
            VALUES ('house', 'Meeting', '2026-02-04', :path, :cache, '2026-02-04 00:00:00')");
        // Waiting for its copy.
        $add->execute([':path' => '', ':cache' => json_encode(['youtube_id' => 'waiting1234'], JSON_PRETTY_PRINT)]);
        // Has its copy already.
        $add->execute([':path' => 'https://video.richmondsunlight.com/house/committee/20260204-2.mp4', ':cache' => json_encode(['youtube_id' => 'copied12345'], JSON_PRETTY_PRINT)]);

        return $pdo;
    }

    public function testListsTheVideosDirectlyInUploads(): void
    {
        $staged = new StagedUploads($this->s3([
            $this->listing('uploads/', 'uploads/abc.mp4', 'uploads/abc.en.vtt', 'uploads/manifest.json', 'uploads/def.mp4'),
        ]), new PDO('sqlite::memory:'));

        $this->assertSame([
            ['key' => 'uploads/abc.mp4', 'youtube_id' => 'abc'],
            ['key' => 'uploads/def.mp4', 'youtube_id' => 'def'],
        ], $staged->videos());
        // Not what has been moved to uploads/rejected/.
        $this->assertSame('/', $this->calls[0][1]['Delimiter']);
    }

    /** Only an upload process_uploads.php would process counts. */
    public function testCountsOnlyUploadsWaitingForACopy(): void
    {
        $staged = new StagedUploads($this->s3([
            $this->listing('uploads/waiting1234.mp4', 'uploads/copied12345.mp4', 'uploads/unknown1234.mp4'),
        ]), $this->database());

        $this->assertSame(1, $staged->countPending());
    }

    public function testPendingWorkCountsUploadsOnlyWhenGivenS3(): void
    {
        $pdo = $this->database();

        $this->assertArrayNotHasKey(PendingWork::UPLOADS, (new PendingWork($pdo))->counts());

        $counts = (new PendingWork($pdo, $this->s3([$this->listing('uploads/waiting1234.mp4')])))->counts();
        $this->assertSame(1, $counts[PendingWork::UPLOADS]);
    }

    /** Failing to list uploads/ must not keep the other work from starting the instance. */
    public function testPendingWorkGoesOnWithoutUploadsWhenS3Fails(): void
    {
        $log = ini_set('error_log', '/dev/null');
        try {
            $counts = (new PendingWork($this->database(), $this->s3([
                new S3Exception('Access Denied', new Command('ListObjectsV2'), ['response' => new Response(403), 'code' => 'AccessDenied']),
            ])))->counts();
        } finally {
            ini_set('error_log', (string) $log);
        }

        $this->assertArrayNotHasKey(PendingWork::UPLOADS, $counts);
        $this->assertArrayHasKey('download', $counts);
    }

    public function testRejectMovesTheVideoAndItsCaptions(): void
    {
        $notFound = new S3Exception('Not Found', new Command('HeadObject'), ['response' => new Response(404)]);
        $staged = new StagedUploads($this->s3([
            new Result([]), new Result([]), new Result([]),   // the video: exists, copied, deleted
            $notFound,                                       // no captions
        ]), new PDO('sqlite::memory:'));

        $this->assertSame('uploads/rejected/abc.mp4', $staged->reject('abc'));
        $this->assertSame(
            ['HeadObject uploads/abc.mp4', 'CopyObject uploads/rejected/abc.mp4', 'DeleteObject uploads/abc.mp4', 'HeadObject uploads/abc.en.vtt'],
            array_map(static fn(array $call): string => $call[0] . ' ' . $call[1]['Key'], $this->calls)
        );
        $this->assertSame('video.richmondsunlight.com/uploads/abc.mp4', $this->calls[1][1]['CopySource']);
    }
}
