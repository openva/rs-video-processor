<?php

namespace RichmondSunlight\VideoProcessor\Fetcher;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\Each;
use GuzzleHttp\Promise\PromiseInterface;
use RuntimeException;
use Throwable;

/**
 * Downloads a large file as several byte ranges at once, then joins them.
 *
 * The Internet Archive gives each connection about 300 KB/s (measured from
 * Waldo's Mac in December 2026, on two of its servers), and more connections
 * add up to about 1.2 MB/s in all, the same with four connections or eight,
 * from one of the item's two servers or both, on a 150 Mbps line: a limit on
 * the client, so more connections only add to the archive's load. One
 * connection also stalled there at 8 KB/s for an hour. So a piece
 * that falls below LOW_SPEED_BYTES a second for LOW_SPEED_SECONDS is cut off
 * and asked for again from where it stopped.
 *
 * The file is cut into pieces of about PIECE_BYTES, many more than there are
 * connections, so that all of them stay busy until the end: cut into exactly
 * as many pieces as connections, the last few minutes ran on one or two.
 */
final class ParallelDownloader
{
    public const LOW_SPEED_BYTES = 20000;
    public const LOW_SPEED_SECONDS = 60;
    public const PIECE_BYTES = 16_000_000;
    private const REPORT_EVERY_SECONDS = 15;

    /** @var callable(string):void */
    private $progress;

    /**
     * @param int[] $retryDelays seconds to wait before each retry of a piece;
     *        the number of entries is the number of retries
     * @param callable(string):void|null $progress told how the download is going
     */
    public function __construct(
        private ?Client $http = null,
        private int $connections = 4,
        private array $retryDelays = [5, 15, 30],
        ?callable $progress = null,
        private int $pieceBytes = self::PIECE_BYTES
    ) {
        $this->http ??= new Client(['connect_timeout' => 30]);
        $this->progress = $progress ?? static function (string $message): void {
        };
    }

    public function download(string $url, string $destination): void
    {
        $probe = $destination . '.part-probe';
        try {
            $response = $this->http->get($url, ['headers' => ['Range' => 'bytes=0-0'], 'sink' => $probe] + $this->stallLimits());
            if ($response->getStatusCode() === 200) {
                // The server ignores ranges and sent the whole file.
                rename($probe, $destination);
                return;
            }
            if (
                $response->getStatusCode() !== 206
                || !preg_match('#/(\d+)$#', $response->getHeaderLine('Content-Range'), $m)
            ) {
                throw new RuntimeException(sprintf('Unexpected answer to a range request (HTTP %d) for %s', $response->getStatusCode(), $url));
            }
        } finally {
            @unlink($probe);
        }

        $size = (int) $m[1];
        $count = max(1, min($size, max($this->connections, (int) ceil($size / $this->pieceBytes))));
        $length = (int) ceil($size / $count);
        $ranges = [];
        for ($start = 0; $start < $size; $start += $length) {
            $ranges[] = [$start, min($start + $length, $size) - 1];
        }

        ($this->progress)(sprintf('%.1f MB, in %d pieces, %d at a time', $size / 1e6, count($ranges), min($this->connections, count($ranges))));
        $received = array_fill(0, count($ranges), 0);
        $reporter = $this->reporter($size, $received);

        $parts = [];
        foreach (array_keys($ranges) as $i) {
            $parts[$i] = $destination . '.part' . $i;
            @unlink($parts[$i]);
        }
        $failures = [];
        // Started only as a connection comes free; each piece's retries
        // happen within its own promise, so it holds its connection meanwhile.
        $pieces = (function () use ($url, $ranges, $parts, &$received, $reporter, &$failures) {
            foreach ($ranges as $i => [$start, $end]) {
                yield $i => $this->fetchPiece($url, $parts[$i], $start, $end, 0, function (int $bytes) use ($i, &$received, $reporter): void {
                    $received[$i] = $bytes;
                    $reporter();
                })->then(null, function ($reason) use ($i, &$failures): void {
                    $failures[] = 'piece ' . ($i + 1) . ': ' . ($reason instanceof Throwable ? $reason->getMessage() : (string) $reason);
                });
            }
        })();

        try {
            Each::ofLimit($pieces, $this->connections)->wait();
            if ($failures !== []) {
                throw new RuntimeException('Download failed for ' . $url . ': ' . implode('; ', $failures));
            }
            $this->join($parts, $destination, $size);
        } finally {
            foreach ($parts as $part) {
                @unlink($part);
            }
        }
    }

    /**
     * Fetch what is missing of one piece into $part, appending to whatever an
     * earlier attempt left there.
     *
     * @param callable(int):void $onBytes told how many bytes of the piece are in hand
     */
    private function fetchPiece(string $url, string $part, int $start, int $end, int $attempt, callable $onBytes): PromiseInterface
    {
        $have = is_file($part) ? (int) filesize($part) : 0;
        $sink = fopen($part, 'ab');
        if ($sink === false) {
            throw new RuntimeException('Unable to write ' . $part);
        }
        $options = [
            'headers' => ['Range' => sprintf('bytes=%d-%d', $start + $have, $end)],
            'sink' => $sink,
            'progress' => static function ($total, $now) use ($have, $onBytes): void {
                $onBytes($have + (int) $now);
            },
        ] + $this->stallLimits();
        if ($attempt > 0) {
            $options['delay'] = 1000 * ($this->retryDelays[$attempt - 1] ?? 0);
        }

        $settle = function ($response) use ($url, $part, $start, $end, $attempt, $onBytes, $sink) {
            if (is_resource($sink)) {
                fclose($sink);
            }
            clearstatcache(true, $part);
            $have = is_file($part) ? (int) filesize($part) : 0;
            $onBytes($have);
            $status = is_object($response) && method_exists($response, 'getStatusCode') ? $response->getStatusCode() : null;
            if ($status !== null && $status !== 206) {
                throw new RuntimeException(sprintf('HTTP %d for bytes %d-%d', $status, $start, $end));
            }
            if ($have >= $end - $start + 1) {
                return $have;
            }
            if ($attempt >= count($this->retryDelays)) {
                $why = $response instanceof Throwable ? $response->getMessage() : sprintf('stopped after %d of %d bytes', $have, $end - $start + 1);
                throw new RuntimeException($why);
            }
            return $this->fetchPiece($url, $part, $start, $end, $attempt + 1, $onBytes);
        };

        return $this->http->getAsync($url, $options)->then($settle, $settle);
    }

    /**
     * Cut a transfer that has crawled for a minute, so it is retried rather
     * than left to run for an hour. Only curl understands these.
     *
     * @return array<string,mixed>
     */
    private function stallLimits(): array
    {
        if (!defined('CURLOPT_LOW_SPEED_LIMIT')) {
            return [];
        }
        return ['curl' => [CURLOPT_LOW_SPEED_LIMIT => self::LOW_SPEED_BYTES, CURLOPT_LOW_SPEED_TIME => self::LOW_SPEED_SECONDS]];
    }

    /**
     * @param int[] $received bytes in hand of each piece, kept up to date by the caller
     * @return callable():void reports progress, at most every REPORT_EVERY_SECONDS
     */
    private function reporter(int $size, array &$received): callable
    {
        $started = microtime(true);
        $last = $started;
        return function () use ($size, &$received, $started, &$last): void {
            $now = microtime(true);
            if ($now - $last < self::REPORT_EVERY_SECONDS) {
                return;
            }
            $last = $now;
            $bytes = array_sum($received);
            ($this->progress)(sprintf(
                '%.1f of %.1f MB (%d%%), %.1f MB/s',
                $bytes / 1e6,
                $size / 1e6,
                (int) (100 * $bytes / max(1, $size)),
                $bytes / 1e6 / max(1.0, $now - $started)
            ));
        };
    }

    /** @param array<int,string> $parts */
    private function join(array $parts, string $destination, int $size): void
    {
        $out = fopen($destination, 'wb');
        if ($out === false) {
            throw new RuntimeException('Unable to write ' . $destination);
        }
        try {
            foreach ($parts as $part) {
                $in = fopen($part, 'rb');
                if ($in === false) {
                    throw new RuntimeException('Unable to read ' . $part);
                }
                stream_copy_to_stream($in, $out);
                fclose($in);
            }
        } finally {
            fclose($out);
        }
        clearstatcache(true, $destination);
        if (filesize($destination) !== $size) {
            throw new RuntimeException(sprintf('The download came to %d bytes, not %d.', filesize($destination), $size));
        }
    }
}
