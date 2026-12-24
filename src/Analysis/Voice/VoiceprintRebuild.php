<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Voice;

use PDO;
use RichmondSunlight\VideoProcessor\Jobs\JobLedger;

/**
 * Rebuilds every voiceprint from the voice numbers kept in the bucket and the
 * chyrons (or House speaker lists) of their videos, then asks for videos to be
 * matched again with them: those from the last RECENT_DAYS, and any with no
 * turns yet (matched before there were voiceprints). Matching every video
 * again each time would keep the instance busy for hours. But while the
 * voiceprints are still growing (more than GROWTH times as many people as the
 * last build, as in the first weeks, when the earliest were built from a
 * handful of videos), every video is matched again, or those matched early
 * would keep turns made without most legislators. No audio is read.
 */
class VoiceprintRebuild
{
    public function __construct(
        private PDO $pdo,
        private VoiceWindowStorage $store,
        private VoiceprintStore $prints,
        private JobLedger $ledger,
        private string $now
    ) {
    }

    public const REBUILD_HOURS = 168;
    public const RECENT_DAYS = 60;
    public const GROWTH = 1.1;

    /** Whether there are no voiceprints yet, or they were last built at least $minHours ago. */
    public function due(int $minHours = self::REBUILD_HOURS): bool
    {
        $last = $this->prints->lastBuilt();

        return $last === null || strtotime($this->now . ' UTC') - strtotime($last . ' UTC') >= $minHours * 3600;
    }

    /**
     * @return array{people:int, videos:int, requested:int}
     */
    public function run(): array
    {
        $builder = new VoiceprintBuilder();
        $file = $this->pdo->prepare('SELECT chamber, video_index_cache FROM files WHERE id = ?');
        $rows = $this->pdo->prepare("SELECT vi.time, vi.linked_id, vi.raw_text, p.*
            FROM video_index vi LEFT JOIN people p ON p.id = vi.linked_id
            WHERE vi.file_id = ? AND vi.type = 'legislator' AND vi.ignored != 'y'");

        $videos = 0;
        foreach ($this->store->fileIds() as $fileId) {
            $file->execute([$fileId]);
            $video = $file->fetch(PDO::FETCH_ASSOC);
            if (!$video) {
                continue; // deleted since
            }
            $windows = $this->store->get($fileId);
            if ($windows === null) {
                continue;
            }
            $cache = json_decode((string) ($video['video_index_cache'] ?? ''), true);
            $houseFloor = $video['chamber'] === 'house' && (($cache['event_type'] ?? null) === 'floor');

            $rows->execute([$fileId]);
            $marks = array_map(static fn(array $r): array => [
                'time' => self::seconds((string) $r['time']),
                'linked_id' => $r['linked_id'] !== null ? (int) $r['linked_id'] : null,
                'raw_text' => (string) $r['raw_text'],
                'name' => $r['name'] !== null ? (string) $r['name'] : null,
                'alternate_names' => $r['alternate_names'] ?? null,
            ], $rows->fetchAll(PDO::FETCH_ASSOC));

            $builder->add($fileId, $windows, EnrollmentTurns::from($marks, $houseFloor, $windows->seconds()));
            $videos++;
        }

        $built = $builder->build();
        $before = count($this->prints->load());
        $grew = count($built['prints']) > $before * self::GROWTH;
        $this->prints->replaceAll($built['prints'], $built['windows'], $built['videos'], $this->now);

        $params = [':stage' => JobLedger::STAGE_VOICE, ':done' => JobLedger::STATUS_DONE];
        $which = '';
        if (!$grew) {
            $which = ' AND (f.date >= :recent OR NOT EXISTS (SELECT 1 FROM voice_turns vt WHERE vt.file_id = vj.file_id))';
            $params[':recent'] = gmdate('Y-m-d', strtotime($this->now . ' UTC') - self::RECENT_DAYS * 86400);
        }
        $done = $this->pdo->prepare('SELECT vj.file_id FROM video_jobs vj JOIN files f ON f.id = vj.file_id
            WHERE vj.stage = :stage AND vj.status = :done' . $which);
        $done->execute($params);
        $requested = 0;
        foreach ($done->fetchAll(PDO::FETCH_COLUMN) as $fileId) {
            $this->ledger->request((int) $fileId, JobLedger::STAGE_VOICE);
            $requested++;
        }

        return ['people' => count($built['prints']), 'videos' => $videos, 'requested' => $requested];
    }

    private static function seconds(string $time): int
    {
        $parts = array_map('intval', explode(':', $time));
        while (count($parts) < 3) {
            array_unshift($parts, 0);
        }

        return $parts[0] * 3600 + $parts[1] * 60 + $parts[2];
    }
}
