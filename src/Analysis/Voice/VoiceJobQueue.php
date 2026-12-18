<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Voice;

use PDO;
use RichmondSunlight\VideoProcessor\Fetcher\VideoDownloadQueue;
use RichmondSunlight\VideoProcessor\Jobs\JobLedger;

/**
 * Videos whose voices are to be matched: our copy exists, it's in the years
 * the pipeline downloads, and the speaker stage has run (any legislator row,
 * the '/none' sentinel included). A video stays done until something asks for
 * it again (JobLedger::request()), as bin/build_voiceprints.php does after
 * rebuilding the voiceprints.
 */
class VoiceJobQueue
{
    public function __construct(private PDO $pdo)
    {
    }

    private function pendingWhere(): string
    {
        return "(f.path LIKE 'https://video.richmondsunlight.com/%' OR f.path LIKE 'https://archive.org/%')
            AND (f.date >= '" . VideoDownloadQueue::COMMITTEES_FROM . "'
                 OR (f.date >= '" . VideoDownloadQueue::FLOOR_FROM . "' AND f.video_index_cache LIKE '%\"event_type\": \"floor\"%'))
            AND EXISTS (SELECT 1 FROM video_index vi WHERE vi.file_id = f.id AND vi.type = 'legislator')
            AND NOT EXISTS (SELECT 1 FROM video_jobs vd
                            WHERE vd.file_id = f.id AND vd.stage = '" . JobLedger::STAGE_VOICE . "'
                              AND vd.status = '" . JobLedger::STATUS_DONE . "')
            AND " . JobLedger::eligibleSql(JobLedger::STAGE_VOICE);
    }

    public function countPending(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM files f WHERE ' . $this->pendingWhere()
            . ' AND ' . JobLedger::notWaitingSql(JobLedger::STAGE_VOICE));
        foreach (JobLedger::eligibleParams() as $name => $value) {
            $stmt->bindValue($name, $value);
        }
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /**
     * @param bool $rematchOnly only videos matched before and asked for again,
     *     whose voice numbers are already in the bucket: no audio to read
     * @return list<int> file IDs, newest first, each claimed
     */
    public function fetch(int $limit = 1, bool $rematchOnly = false): array
    {
        $where = $this->pendingWhere();
        if ($rematchOnly) {
            $where .= " AND EXISTS (SELECT 1 FROM video_jobs vr WHERE vr.file_id = f.id
                AND vr.stage = '" . JobLedger::STAGE_VOICE . "' AND vr.status = '" . JobLedger::STATUS_PENDING . "')";
        }
        $sql = 'SELECT f.id FROM files f WHERE ' . $where . ' ORDER BY f.date DESC, f.id DESC LIMIT :limit';

        $locking = in_array($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME), ['mysql', 'pgsql'], true);
        if ($locking) {
            $sql .= ' FOR UPDATE SKIP LOCKED';
            $this->pdo->beginTransaction();
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        foreach (JobLedger::eligibleParams() as $name => $value) {
            $stmt->bindValue($name, $value);
        }
        $stmt->execute();
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        $ledger = new JobLedger($this->pdo);
        foreach ($ids as $id) {
            $ledger->claim($id, JobLedger::STAGE_VOICE);
        }

        if ($locking) {
            $this->pdo->commit();
        }

        return $ids;
    }
}
