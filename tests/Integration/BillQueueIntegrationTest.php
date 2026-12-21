<?php

namespace RichmondSunlight\VideoProcessor\Tests\Integration;

use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Analysis\Bills\BillDetectionJob;
use RichmondSunlight\VideoProcessor\Analysis\Bills\BillDetectionJobPayloadMapper;
use RichmondSunlight\VideoProcessor\Queue\InMemoryQueue;
use RichmondSunlight\VideoProcessor\Queue\JobDispatcher;

class BillQueueIntegrationTest extends TestCase
{
    public function testDispatchAndReceiveBillDetectionJob(): void
    {
        // What AgendaExtractor reads from a scraped record.
        $metadata = [
            'actual_start' => '2026-02-10T09:00:00',
            'duration_seconds' => 7200,
            'agenda' => [
                ['text' => 'HB 1234', 'start_time' => '00:13:54'],
                ['text' => 'SB 5678', 'start_time' => '00:25:42'],
            ],
            'speakers' => [['name' => 'Delegate Henson', 'start_time' => '00:13:48']],
        ];
        $job = new BillDetectionJob(5, 'house', 3, 'floor', 'house/floor/20250101', 'https://example.com/manifest.json', $metadata + ['captions' => str_repeat('x', 1000)], '2026-02-10');
        $mapper = new BillDetectionJobPayloadMapper();
        $dispatcher = new JobDispatcher(new InMemoryQueue());

        $dispatcher->dispatch($mapper->toPayload($job));
        $messages = $dispatcher->receive();
        $this->assertCount(1, $messages);

        $restored = $mapper->fromPayload($messages[0]->payload);
        $this->assertSame($job->fileId, $restored->fileId);
        $this->assertSame($job->chamber, $restored->chamber);
        $this->assertSame($job->committeeId, $restored->committeeId);
        $this->assertSame($job->eventType, $restored->eventType);
        $this->assertSame($job->captureDirectory, $restored->captureDirectory);
        $this->assertSame($job->date, $restored->date);
        // Only what AgendaExtractor reads is carried, to keep the payload small.
        $this->assertSame($metadata, $restored->metadata);
    }
}
