<?php

namespace RichmondSunlight\VideoProcessor\Jobs;

use Aws\S3\S3Client;
use PDO;
use RichmondSunlight\VideoProcessor\Analysis\Bills\BillDetectionJobQueue;
use RichmondSunlight\VideoProcessor\Analysis\Speakers\SpeakerJobQueue;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceJobQueue;
use RichmondSunlight\VideoProcessor\Archive\ArchiveCaptionQueue;
use RichmondSunlight\VideoProcessor\Archive\ArchiveJobQueue;
use RichmondSunlight\VideoProcessor\Fetcher\StagedUploads;
use RichmondSunlight\VideoProcessor\Fetcher\VideoDownloadQueue;
use RichmondSunlight\VideoProcessor\Screenshots\ScreenshotJobQueue;
use RichmondSunlight\VideoProcessor\Transcripts\OpenAIBudget;
use RichmondSunlight\VideoProcessor\Transcripts\TranscriptJobQueue;

/**
 * How much work each stage could do right now.
 *
 * The counts come from the queue classes themselves, so "pending" here always
 * means exactly what the workers would fetch. Videos that are claimed, waiting
 * to be retried, or given up on are not counted.
 *
 * Given the S3 client, it also counts the videos staged in uploads/ that
 * bin/process_uploads.php would process (StagedUploads), under UPLOADS, which
 * is not a stage of the ledger. Without the client, UPLOADS is left out.
 */
class PendingWork
{
    public const UPLOADS = 'uploads';

    public function __construct(private PDO $pdo, private ?S3Client $s3 = null)
    {
    }

    /**
     * @return array<string,int> stage name (or UPLOADS) => count, in pipeline order
     */
    public function counts(): array
    {
        $uploads = [];
        if ($this->s3 !== null) {
            try {
                $uploads[self::UPLOADS] = (new StagedUploads($this->s3, $this->pdo))->countPending();
            } catch (\Aws\Exception\AwsException $e) {
                // The rest can still start the instance.
                error_log('Could not count the videos staged in uploads/: ' . $e->getMessage());
            }
        }

        return $uploads + [
            JobLedger::STAGE_DOWNLOAD => (new VideoDownloadQueue($this->pdo))->countPending(),
            JobLedger::STAGE_SCREENSHOTS => (new ScreenshotJobQueue($this->pdo))->countPending(),
            JobLedger::STAGE_TRANSCRIPT => TranscriptJobQueue::stage($this->pdo, OpenAIBudget::configured($this->pdo))->countPending(),
            JobLedger::STAGE_BILLS => (new BillDetectionJobQueue($this->pdo))->countPending(),
            JobLedger::STAGE_SPEAKERS => (new SpeakerJobQueue($this->pdo))->countPending(),
            JobLedger::STAGE_VOICE => (new VoiceJobQueue($this->pdo))->countPending(),
            JobLedger::STAGE_ARCHIVE => (new ArchiveJobQueue($this->pdo))->countPending(),
            JobLedger::STAGE_ARCHIVE_CAPTIONS => (new ArchiveCaptionQueue($this->pdo))->countPending(),
        ];
    }

    public function total(): int
    {
        return array_sum($this->counts());
    }

    /**
     * Unix time a worker last claimed, finished or failed a job; null if never.
     */
    public function lastActivity(): ?int
    {
        return (new JobLedger($this->pdo))->lastActivity();
    }
}
