<?php

namespace RichmondSunlight\VideoProcessor\Maintenance;

use PDO;

/**
 * Signs that videos are being read wrongly, which need a person to judge (unlike LinkAudit's
 * impossible links): bin/audit_data.php prints them.
 *
 *  - timesPastEnd(): index or transcript times past the end of the video, so either the
 *    video's length is wrong or the times come from another recording;
 *  - coverage(): for each month, chamber, and kind of meeting, the share of videos with bills,
 *    speakers and a transcript. A parser that stops working shows as a fall in one row: when
 *    the bill parser dropped every "S.B. 956", the Senate floor's bills went to nothing.
 */
class IndexReport
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @return array{counts: array{index_rows:int, index_videos:int, transcript_rows:int, transcript_videos:int}, videos: list<int>}
     */
    public function timesPastEnd(): array
    {
        $index = $this->pdo->query("SELECT vi.file_id, COUNT(*) AS n
            FROM video_index vi
            INNER JOIN files f ON f.id = vi.file_id
            WHERE vi.ignored != 'y' AND f.length IS NOT NULL AND f.length > '00:00:00' AND vi.time > f.length
            GROUP BY vi.file_id")->fetchAll(PDO::FETCH_KEY_PAIR);
        $transcript = $this->pdo->query("SELECT vt.file_id, COUNT(*) AS n
            FROM video_transcript vt
            INNER JOIN files f ON f.id = vt.file_id
            WHERE f.length IS NOT NULL AND f.length > '00:00:00' AND vt.time_start > f.length
            GROUP BY vt.file_id")->fetchAll(PDO::FETCH_KEY_PAIR);

        $videos = array_map('intval', array_unique(array_merge(array_keys($index), array_keys($transcript))));
        sort($videos);
        return [
            'counts' => [
                'index_rows' => (int) array_sum($index),
                'index_videos' => count($index),
                'transcript_rows' => (int) array_sum($transcript),
                'transcript_videos' => count($transcript),
            ],
            'videos' => $videos,
        ];
    }

    /**
     * @return list<array{month:string, chamber:string, kind:string, videos:int, bills:int, speakers:int, transcripts:int}>
     *         percentages, rounded
     */
    public function coverage(string $since): array
    {
        $stmt = $this->pdo->prepare("SELECT f.date, f.chamber, f.committee_id,
                CASE WHEN f.webvtt IS NOT NULL AND f.webvtt != '' THEN 1 ELSE 0 END AS transcript,
                CASE WHEN EXISTS (SELECT 1 FROM video_index v WHERE v.file_id = f.id AND v.type = 'bill'
                    AND v.linked_id IS NOT NULL AND v.ignored != 'y') THEN 1 ELSE 0 END AS bills,
                CASE WHEN EXISTS (SELECT 1 FROM video_index v WHERE v.file_id = f.id AND v.type = 'legislator'
                    AND v.linked_id IS NOT NULL AND v.ignored != 'y') THEN 1 ELSE 0 END AS speakers
            FROM files f
            WHERE f.date >= :since");
        $stmt->execute([':since' => $since]);

        $groups = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = substr((string) $row['date'], 0, 7) . '|' . $row['chamber'] . '|'
                . ($row['committee_id'] === null ? 'no committee' : 'committee');
            $groups[$key] ??= ['videos' => 0, 'bills' => 0, 'speakers' => 0, 'transcripts' => 0];
            $groups[$key]['videos']++;
            $groups[$key]['bills'] += (int) $row['bills'];
            $groups[$key]['speakers'] += (int) $row['speakers'];
            $groups[$key]['transcripts'] += (int) $row['transcript'];
        }
        ksort($groups);

        $rows = [];
        foreach ($groups as $key => $counts) {
            [$month, $chamber, $kind] = explode('|', $key);
            $percent = fn(int $n) => (int) round(100 * $n / $counts['videos']);
            $rows[] = [
                'month' => $month,
                'chamber' => $chamber,
                'kind' => $kind,
                'videos' => $counts['videos'],
                'bills' => $percent($counts['bills']),
                'speakers' => $percent($counts['speakers']),
                'transcripts' => $percent($counts['transcripts']),
            ];
        }
        return $rows;
    }
}
