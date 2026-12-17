<?php

namespace RichmondSunlight\VideoProcessor\Maintenance;

use PDO;

/**
 * Finds videos whose bills and speakers (video_index) were read from another
 * meeting's recording.
 *
 * Until 2026-10 one video's S3 copy could overwrite another's, and the video
 * was screenshotted and read from whatever was there. A later, correct copy
 * hides that from CopyDurationCheck, which measures only the copy there now:
 * 18633, the 2026-02-13 floor session, plays the right recording but lists the
 * bills and speakers of 16726, that day's 71-minute Rehabilitation and Social
 * Services meeting. In December 2026 about 25 videos from January to March
 * 2026 shared an index with another meeting that way.
 *
 * Videos are compared only with others of the same day. Each one's index is
 * summarised first (how many bills and speakers, the first and last time),
 * and only pairs whose summaries agree are compared row by row. A row matches
 * one in the other index with the same type and text, within 2 seconds:
 * separate OCR passes over the same frames differ by that much.
 */
class CopiedIndexFinder
{
    /** Fewer index rows than this between two videos proves nothing. */
    private const MIN_ROWS = 20;
    /** How far apart two summaries' counts may be: the smaller at least this share of the larger. */
    private const MIN_COUNT_RATIO = 0.8;
    /** How far apart two summaries' first and last times may be, in seconds. */
    private const SPAN_SLACK = 10;
    /** How far apart one row's times in the two indexes may be, in seconds. */
    private const ROW_SLACK = 2;
    /** The share of the smaller index that must be found in the other. */
    private const MIN_OVERLAP = 0.8;
    /** Recordings this close in length are taken to be the same one (CopyDurationCheck's tolerance). */
    private const SAME_LENGTH = 60;

    /** @var array<int, array<string, list<int>>> */
    private array $rows = [];

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @param string|null $since only videos on or after this date, YYYY-MM-DD
     * @return list<array{date:string, files:list<int>, kind:string, overlap:float, lengths:array<int, ?int>}>
     *   kind is 'copied' (recordings of different lengths sharing an index: at most one can be its own)
     *   or 'duplicate' (one recording stored twice)
     */
    public function find(?string $since = null): array
    {
        $summaries = $this->summaries($since);

        $byDate = [];
        foreach ($summaries as $id => $summary) {
            $byDate[$summary['date']][] = $id;
        }

        $groups = [];
        foreach ($byDate as $date => $ids) {
            sort($ids);
            $parent = array_combine($ids, $ids);
            $find = function (int $id) use (&$parent, &$find): int {
                return $parent[$id] === $id ? $id : ($parent[$id] = $find($parent[$id]));
            };
            $overlaps = [];
            foreach ($ids as $i => $a) {
                foreach (array_slice($ids, $i + 1) as $b) {
                    if (!$this->summariesAgree($summaries[$a], $summaries[$b])) {
                        continue;
                    }
                    $overlap = $this->overlap($a, $b);
                    if ($overlap < self::MIN_OVERLAP) {
                        continue;
                    }
                    $parent[$find($b)] = $find($a);
                    $overlaps[] = [$a, $overlap];
                }
            }
            $members = [];
            foreach ($ids as $id) {
                $members[$find($id)][] = $id;
            }
            foreach ($members as $root => $files) {
                if (count($files) < 2) {
                    continue;
                }
                $lengths = [];
                foreach ($files as $id) {
                    $lengths[$id] = $summaries[$id]['length'];
                }
                $groupOverlaps = array_column(array_filter($overlaps, fn($o) => $find($o[0]) === $root), 1);
                $groups[] = [
                    'date' => $date,
                    'files' => $files,
                    'kind' => $this->sameLength($lengths) ? 'duplicate' : 'copied',
                    'overlap' => round(min($groupOverlaps), 3),
                    'lengths' => $lengths,
                ];
            }
        }
        usort($groups, fn($a, $b) => [$a['date'], $a['files'][0]] <=> [$b['date'], $b['files'][0]]);
        return $groups;
    }

    /**
     * @return array<int, array{date:string, length:?int, types:array<string, array{n:int, first:int, last:int}>}>
     */
    private function summaries(?string $since): array
    {
        $sql = "SELECT vi.file_id, f.date, f.length, vi.type, COUNT(*) AS n, MIN(vi.time) AS first, MAX(vi.time) AS last
                FROM video_index vi
                INNER JOIN files f ON f.id = vi.file_id
                WHERE vi.ignored != 'y' AND vi.type IN ('bill', 'legislator')";
        $params = [];
        if ($since !== null) {
            $sql .= ' AND f.date >= :since';
            $params[':since'] = $since;
        }
        $stmt = $this->pdo->prepare($sql . ' GROUP BY vi.file_id, f.date, f.length, vi.type');
        $stmt->execute($params);

        $summaries = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['file_id'];
            $summaries[$id] ??= [
                'date' => substr((string) $row['date'], 0, 10),
                'length' => $row['length'] !== null && $row['length'] !== '' ? self::seconds((string) $row['length']) : null,
                'types' => [],
            ];
            $summaries[$id]['types'][$row['type']] = [
                'n' => (int) $row['n'],
                'first' => self::seconds((string) $row['first']),
                'last' => self::seconds((string) $row['last']),
            ];
        }
        return $summaries;
    }

    private function summariesAgree(array $a, array $b): bool
    {
        $rows = 0;
        foreach ($a['types'] as $type => $x) {
            $y = $b['types'][$type] ?? null;
            if ($y === null) {
                continue;
            }
            if (
                min($x['n'], $y['n']) >= self::MIN_COUNT_RATIO * max($x['n'], $y['n'])
                && abs($x['first'] - $y['first']) <= self::SPAN_SLACK
                && abs($x['last'] - $y['last']) <= self::SPAN_SLACK
            ) {
                $rows += min($x['n'], $y['n']);
            }
        }
        return $rows >= self::MIN_ROWS;
    }

    /**
     * The share of the smaller index's rows found in the other.
     */
    private function overlap(int $a, int $b): float
    {
        $rowsA = $this->rows($a);
        $rowsB = $this->rows($b);
        $sizeA = array_sum(array_map('count', $rowsA));
        $sizeB = array_sum(array_map('count', $rowsB));
        [$small, $large, $size] = $sizeA <= $sizeB ? [$rowsA, $rowsB, $sizeA] : [$rowsB, $rowsA, $sizeB];
        if ($size === 0) {
            return 0.0;
        }

        $found = 0;
        foreach ($small as $key => $times) {
            $others = $large[$key] ?? [];
            foreach ($times as $t) {
                foreach ($others as $u) {
                    if (abs($t - $u) <= self::ROW_SLACK) {
                        $found++;
                        break;
                    }
                }
            }
        }
        return $found / $size;
    }

    /**
     * @return array<string, list<int>> each type and text's times, in seconds
     */
    private function rows(int $fileId): array
    {
        if (!isset($this->rows[$fileId])) {
            $stmt = $this->pdo->prepare("SELECT type, raw_text, time FROM video_index
                                         WHERE file_id = :id AND ignored != 'y' AND type IN ('bill', 'legislator')");
            $stmt->execute([':id' => $fileId]);
            $rows = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $rows[$row['type'] . "\0" . $row['raw_text']][] = self::seconds((string) $row['time']);
            }
            $this->rows[$fileId] = $rows;
        }
        return $this->rows[$fileId];
    }

    /** @param array<int, ?int> $lengths */
    private function sameLength(array $lengths): bool
    {
        if (in_array(null, $lengths, true)) {
            return false;
        }
        return max($lengths) - min($lengths) <= self::SAME_LENGTH;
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
