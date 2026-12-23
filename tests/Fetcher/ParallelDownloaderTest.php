<?php

namespace RichmondSunlight\VideoProcessor\Tests\Fetcher;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use RichmondSunlight\VideoProcessor\Fetcher\ParallelDownloader;
use RuntimeException;

class ParallelDownloaderTest extends TestCase
{
    private string $dest;

    protected function setUp(): void
    {
        $this->dest = tempnam(sys_get_temp_dir(), 'parallel_test_');
    }

    protected function tearDown(): void
    {
        @unlink($this->dest);
        foreach (glob($this->dest . '.part*') ?: [] as $part) {
            @unlink($part);
        }
    }

    /**
     * A server that answers each Range request from $body. $failures lists,
     * by the range's last byte (a resumed request keeps it), how many times a
     * request for that piece fails
     * partway: it sends half the bytes asked for, then drops the connection.
     *
     * @param array<int,int> $failures
     * @param array<int,string> $ranges filled with each Range header asked for
     */
    private function client(string $body, array $failures, array &$ranges, bool $honoursRanges = true): Client
    {
        $mock = new MockHandler();
        $answer = function (RequestInterface $request) use ($body, &$failures, &$ranges, $honoursRanges) {
            $range = $request->getHeaderLine('Range');
            $ranges[] = $range;
            if (!$honoursRanges || !preg_match('/^bytes=(\d+)-(\d+)$/', $range, $m)) {
                return new Response(200, ['Content-Length' => (string) strlen($body)], $body);
            }
            [$start, $end] = [(int) $m[1], min((int) $m[2], strlen($body) - 1)];
            $slice = substr($body, $start, $end - $start + 1);
            if (($failures[$end] ?? 0) > 0) {
                $failures[$end]--;
                // Half arrives, then the transfer stalls and is cut off.
                return new Response(206, ['Content-Range' => "bytes {$start}-" . ($start + intdiv(strlen($slice), 2) - 1) . '/' . strlen($body)], substr($slice, 0, intdiv(strlen($slice), 2)));
            }
            return new Response(206, ['Content-Range' => "bytes {$start}-{$end}/" . strlen($body)], $slice);
        };
        for ($i = 0; $i < 100; $i++) {
            $mock->append($answer);
        }

        return new Client(['handler' => HandlerStack::create($mock)]);
    }

    private function body(int $length): string
    {
        $body = '';
        for ($i = 0; strlen($body) < $length; $i++) {
            $body .= sprintf('%08d', $i);
        }
        return substr($body, 0, $length);
    }

    public function testDownloadsInRangesAndJoinsThem(): void
    {
        $body = $this->body(1000);
        $ranges = [];
        $downloader = new ParallelDownloader($this->client($body, [], $ranges), 4);

        $downloader->download('https://archive.org/download/x/x.mp4', $this->dest);

        $this->assertSame($body, file_get_contents($this->dest));
        // One request to learn the size, then one per piece.
        $this->assertSame(['bytes=0-0', 'bytes=0-249', 'bytes=250-499', 'bytes=500-749', 'bytes=750-999'], $this->sorted($ranges));
        $this->assertSame([], glob($this->dest . '.part*'));
    }

    /**
     * Many more pieces than connections, so that every connection stays busy
     * until the end.
     */
    public function testCutsALargeFileIntoManySmallPieces(): void
    {
        $body = $this->body(1000);
        $ranges = [];
        $downloader = new ParallelDownloader($this->client($body, [499 => 1], $ranges), 2, [0], null, 100);

        $downloader->download('https://archive.org/download/x/x.mp4', $this->dest);

        $this->assertSame($body, file_get_contents($this->dest));
        // The size, ten pieces, and the one piece resumed.
        $this->assertCount(12, $ranges);
        $this->assertContains('bytes=450-499', $ranges);
    }

    /**
     * A piece that stalls is asked for again from where it stopped, not from
     * its start, and the other pieces are not fetched twice.
     */
    public function testResumesAPieceThatStalled(): void
    {
        $body = $this->body(1000);
        $ranges = [];
        $downloader = new ParallelDownloader($this->client($body, [499 => 1], $ranges), 4, [0]);

        $downloader->download('https://archive.org/download/x/x.mp4', $this->dest);

        $this->assertSame($body, file_get_contents($this->dest));
        $this->assertContains('bytes=375-499', $ranges);
        $this->assertCount(6, $ranges);
    }

    public function testGivesUpOnAPieceThatKeepsFailing(): void
    {
        $body = $this->body(1000);
        $ranges = [];
        $downloader = new ParallelDownloader($this->client($body, [499 => 99], $ranges), 4, [0, 0]);

        $this->expectException(RuntimeException::class);
        $downloader->download('https://archive.org/download/x/x.mp4', $this->dest);
    }

    public function testDownloadsWholeWhenTheServerIgnoresRanges(): void
    {
        $body = $this->body(1000);
        $ranges = [];
        $downloader = new ParallelDownloader($this->client($body, [], $ranges, false), 4);

        $downloader->download('https://archive.org/download/x/x.mp4', $this->dest);

        $this->assertSame($body, file_get_contents($this->dest));
    }

    public function testRetriesAConnectionThatFails(): void
    {
        $body = $this->body(100);
        $mock = new MockHandler([
            new Response(206, ['Content-Range' => 'bytes 0-0/100'], substr($body, 0, 1)),
            fn(RequestInterface $r) => new ConnectException('Connection refused', $r),
            new Response(206, ['Content-Range' => 'bytes 0-99/100'], $body),
        ]);
        $downloader = new ParallelDownloader(new Client(['handler' => HandlerStack::create($mock)]), 1, [0]);

        $downloader->download('https://archive.org/download/x/x.mp4', $this->dest);

        $this->assertSame($body, file_get_contents($this->dest));
    }

    public function testReportsProgress(): void
    {
        $body = $this->body(1000);
        $ranges = [];
        $said = [];
        $downloader = new ParallelDownloader($this->client($body, [], $ranges), 4, [0], function (string $m) use (&$said) {
            $said[] = $m;
        });

        $downloader->download('https://archive.org/download/x/x.mp4', $this->dest);

        $this->assertNotEmpty($said);
        $this->assertStringContainsString('4 pieces', $said[0]);
    }

    /** @param string[] $ranges */
    private function sorted(array $ranges): array
    {
        usort($ranges, function (string $a, string $b): int {
            preg_match('/(\d+)-(\d+)/', $a, $ma);
            preg_match('/(\d+)-(\d+)/', $b, $mb);
            return [(int) $ma[1], (int) $ma[2]] <=> [(int) $mb[1], (int) $mb[2]];
        });
        return $ranges;
    }
}
