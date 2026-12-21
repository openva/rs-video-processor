<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Bills;

use RichmondSunlight\VideoProcessor\Queue\JobPayload;
use RichmondSunlight\VideoProcessor\Queue\JobType;

class BillDetectionJobPayloadMapper
{
    /** The parts of a scraped record AgendaExtractor reads; the rest is left out to keep the payload small. */
    private const METADATA_KEYS = ['agenda', 'speakers', 'media_start', 'actual_start', 'duration_seconds'];

    public function toPayload(BillDetectionJob $job): JobPayload
    {
        $metadata = is_array($job->metadata)
            ? array_intersect_key($job->metadata, array_flip(self::METADATA_KEYS))
            : [];

        return new JobPayload(JobType::BILL_DETECTION, $job->fileId, [
            'chamber' => $job->chamber,
            'committee_id' => $job->committeeId,
            'event_type' => $job->eventType,
            'capture_directory' => $job->captureDirectory,
            'manifest_url' => $job->manifestUrl,
            'date' => $job->date,
            'metadata' => $metadata ?: null,
        ]);
    }

    public function fromPayload(JobPayload $payload): BillDetectionJob
    {
        $context = $payload->context;

        return new BillDetectionJob(
            $payload->fileId,
            (string) ($context['chamber'] ?? ''),
            isset($context['committee_id']) ? (int) $context['committee_id'] : null,
            (string) ($context['event_type'] ?? ''),
            (string) ($context['capture_directory'] ?? ''),
            $context['manifest_url'] ?? null,
            is_array($context['metadata'] ?? null) ? $context['metadata'] : null,
            (string) ($context['date'] ?? '2020-01-01')
        );
    }
}
