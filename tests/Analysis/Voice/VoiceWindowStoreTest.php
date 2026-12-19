<?php

namespace RichmondSunlight\VideoProcessor\Tests\Analysis\Voice;

use Aws\Command;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceWindows;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceWindowStore;

class VoiceWindowStoreTest extends TestCase
{
    /** @var list<array{string,array<string,mixed>}> */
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

        return new S3Client(['region' => 'us-east-1', 'version' => '2006-03-01',
            'credentials' => ['key' => 'k', 'secret' => 's'], 'handler' => $mock]);
    }

    public function testMissingIsNull(): void
    {
        $store = new VoiceWindowStore($this->s3([new S3Exception('NoSuchKey', new Command('GetObject'), ['code' => 'NoSuchKey'])]));
        $this->assertNull($store->get(18633));
        $this->assertSame('voice/windows/18633.bin', $this->calls[0][1]['Key']);
    }

    public function testPutThenGet(): void
    {
        $bytes = (new VoiceWindows("\1\1\1", [0.0], [array_fill(0, 192, 0.5)]))->toBytes();
        $store = new VoiceWindowStore($this->s3([new Result([]), new Result(['Body' => $bytes])]));
        $store->put(7, $bytes);
        $this->assertSame(
            ['PutObject', 'voice/windows/7.bin', 'video.richmondsunlight.com'],
            [$this->calls[0][0], $this->calls[0][1]['Key'], $this->calls[0][1]['Bucket']]
        );
        $this->assertSame([0.0], $store->get(7)->starts);
    }

    public function testListsTheVideosStored(): void
    {
        $store = new VoiceWindowStore($this->s3([new Result(['Contents' => [
            ['Key' => 'voice/windows/7.bin'], ['Key' => 'voice/windows/18633.bin'], ['Key' => 'voice/windows/notes.txt'],
        ]])]));
        $this->assertSame([7, 18633], $store->fileIds());
    }
}
