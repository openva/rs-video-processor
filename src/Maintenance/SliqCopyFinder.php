<?php

namespace RichmondSunlight\VideoProcessor\Maintenance;

use PDO;
use RichmondSunlight\VideoProcessor\Scraper\House\HouseVideoSiteScraper;
use RichmondSunlight\VideoProcessor\Sync\VideoSourceRegistry;

/**
 * Finds the House's YouTube copies of House videos that were never downloaded
 * from Sliq, which went away in December 2026 (see CLAUDE.md), and points the
 * videos at them, so that scripts/fetch_youtube_uploads.sh copies them as it
 * does the Senate's.
 *
 * A video is matched to the meeting the House's site lists on its date at its
 * length: the site gives whole minutes, so within TOLERANCE_SECONDS. Titles
 * differ between the two sites ("CCT Subcommittee #1"), so a title only settles
 * between meetings of about the same length. Anything else, and two videos
 * claiming one copy, is left for a person.
 */
class SliqCopyFinder
{
    public const TOLERANCE_SECONDS = 90;

    public function __construct(
        private PDO $pdo,
        private HouseVideoSiteScraper $site
    ) {
    }

    /**
     * @param list<int> $wrongCopies House videos downloaded from Sliq whose copy is another
     *        meeting's (bin/find_mismatched_copies.php), to be matched too
     * @return list<array{file_id:int,date:string,title:string,status:string,youtube_id:?string,youtube_title:?string,reason:string,wrong_copy:bool}>
     *   status is 'matched', 'ambiguous' or 'none'
     */
    public function find(array $wrongCopies = []): array
    {
        $wrongCopies = array_values(array_unique(array_map('intval', $wrongCopies)));
        $named = $wrongCopies === [] ? '' : ' OR id IN (' . implode(',', $wrongCopies) . ')';
        $rows = $this->pdo->query(
            "SELECT id, date, title, length, path, video_index_cache FROM files
             WHERE chamber = 'house'
               AND ((path LIKE '%sliq.net%' AND (html IS NULL OR html = ''))$named)
             ORDER BY date, id"
        )->fetchAll(PDO::FETCH_ASSOC);

        $days = [];
        $findings = [];
        foreach ($rows as $row) {
            $row['wrong_copy'] = !str_contains((string) $row['path'], 'sliq.net');
            // Only Sliq's videos: one with a source that still answers can simply be requeued.
            if ($row['wrong_copy'] && !self::fromSliq($row)) {
                continue;
            }
            $date = (string) $row['date'];
            if (!array_key_exists($date, $days)) {
                try {
                    $days[$date] = $this->site->meetingsOn($date);
                } catch (\Throwable $e) {
                    $days[$date] = $e->getMessage();
                }
            }
            $findings[] = $this->decide($row, $days[$date]);
        }

        // One copy can't be two meetings.
        $claims = array_count_values(array_filter(array_column($findings, 'youtube_id')));
        foreach ($findings as &$finding) {
            if ($finding['youtube_id'] !== null && $claims[$finding['youtube_id']] > 1) {
                $finding['reason'] = sprintf('%s is the closest match for more than one video', $finding['youtube_id']);
                $finding['status'] = 'ambiguous';
                $finding['youtube_id'] = null;
                $finding['youtube_title'] = null;
            }
        }

        return $findings;
    }

    /**
     * Point a matched video at its YouTube copy, keeping everything else in its
     * metadata (the Sliq speakers and their times, for one). A wrong copy's
     * screenshots, bills, speakers and transcript, read from another meeting's
     * recording, are discarded (VideoRequeuer), so it goes through the pipeline
     * again once fetch_youtube_uploads.sh has copied the right one.
     *
     * @param array{file_id:int,status:string,youtube_id:?string,wrong_copy?:bool} $finding one of find()'s
     */
    public function apply(array $finding): void
    {
        if ($finding['status'] !== 'matched' || $finding['youtube_id'] === null) {
            throw new \InvalidArgumentException('Only a match can be applied.');
        }
        $id = $finding['youtube_id'];
        $youtube = 'https://www.youtube.com/watch?v=' . $id;

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('SELECT video_index_cache FROM files WHERE id = :id');
            $stmt->execute([':id' => $finding['file_id']]);
            $cache = json_decode((string) $stmt->fetchColumn(), true);
            $cache = is_array($cache) ? $cache : [];

            $cache['sliq_video_url'] = $cache['sliq_video_url'] ?? ($cache['video_url'] ?? null);
            $cache['youtube_id'] = $id;
            $cache['video_url'] = $youtube;
            $cache['youtube_url'] = $youtube;
            $cache['embed_url'] = 'https://www.youtube.com/embed/' . $id;
            $cache['detail_url'] = 'https://video.house.virginia.gov/videos/' . $id;

            $update = $this->pdo->prepare('UPDATE files SET path = :path, video_index_cache = :cache WHERE id = :id');
            $update->execute([
                ':path' => $youtube,
                ':cache' => json_encode($cache, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
                ':id' => $finding['file_id'],
            ]);

            if (!(new VideoSourceRegistry($this->pdo))->register($finding['file_id'], HouseVideoSiteScraper::SOURCE, $id)) {
                throw new \RuntimeException(sprintf('YouTube video %s already belongs to another video.', $id));
            }
            if ($finding['wrong_copy'] ?? false) {
                (new VideoRequeuer($this->pdo))->requeue($finding['file_id']);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * @param array<string,mixed> $row
     * @param list<array{id:string,title:string,minutes:?int}>|string $meetings the day's meetings, or why they couldn't be listed
     * @return array{file_id:int,date:string,title:string,status:string,youtube_id:?string,youtube_title:?string,reason:string}
     */
    private function decide(array $row, array|string $meetings): array
    {
        $cache = json_decode((string) $row['video_index_cache'], true);
        $cache = is_array($cache) ? $cache : [];
        $title = (string) ($cache['title'] ?? $cache['committee_name'] ?? $row['title']);
        $finding = [
            'wrong_copy' => (bool) $row['wrong_copy'],
            'file_id' => (int) $row['id'],
            'date' => (string) $row['date'],
            'title' => $title,
            'status' => 'none',
            'youtube_id' => null,
            'youtube_title' => null,
            'reason' => '',
        ];

        if (is_string($meetings)) {
            $finding['reason'] = 'the House site could not list the day: ' . $meetings;
            return $finding;
        }
        $seconds = self::seconds($row, $cache, !$row['wrong_copy']);
        if ($seconds === null) {
            $finding['reason'] = 'its length is unknown';
            return $finding;
        }

        $near = array_values(array_filter(
            $meetings,
            static fn(array $m) => $m['minutes'] !== null && abs($m['minutes'] * 60 - $seconds) <= self::TOLERANCE_SECONDS
        ));
        if (count($near) > 1) {
            $titled = array_values(array_filter($near, static fn(array $m) => self::sameTitle($m['title'], $title)));
            if (count($titled) !== 1) {
                $finding['status'] = 'ambiguous';
                $finding['reason'] = 'meetings of about its length: ' . implode(', ', array_map(
                    static fn(array $m) => sprintf('%s (%s, %d min)', $m['id'], $m['title'], $m['minutes']),
                    $near
                ));
                return $finding;
            }
            $near = $titled;
        }
        if ($near === []) {
            $finding['reason'] = sprintf('no meeting that day of about %d minutes', round($seconds / 60));
            return $finding;
        }

        $finding['status'] = 'matched';
        $finding['youtube_id'] = $near[0]['id'];
        $finding['youtube_title'] = $near[0]['title'];
        $finding['reason'] = sprintf('%d min, as listed', $near[0]['minutes']);
        return $finding;
    }

    /**
     * The recording's length: from Sliq's listing, else its file name (which
     * ends "_<seconds>_<content ID>_<room>.mp4"), else files.length, which for
     * a wrong copy is the other meeting's and so is not used.
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $cache
     */
    private static function seconds(array $row, array $cache, bool $useFileLength): ?int
    {
        if (is_numeric($cache['duration_seconds'] ?? null) && (int) $cache['duration_seconds'] > 0) {
            return (int) $cache['duration_seconds'];
        }
        if (preg_match('/_(\d+)_\d+_\d+\.mp4$/', (string) ($cache['video_url'] ?? ''), $m)) {
            return (int) $m[1];
        }
        if ($useFileLength && preg_match('/^(\d+):(\d{2}):(\d{2})$/', (string) ($row['length'] ?? ''), $m)) {
            return (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3];
        }
        return null;
    }

    /** @param array<string,mixed> $row */
    private static function fromSliq(array $row): bool
    {
        $cache = json_decode((string) $row['video_index_cache'], true);
        $url = is_array($cache) ? (string) ($cache['video_url'] ?? '') : '';
        return str_contains((string) parse_url($url, PHP_URL_HOST), 'sliq.net');
    }

    private static function sameTitle(string $a, string $b): bool
    {
        $normalize = static fn(string $s) => preg_replace('/[^a-z0-9#]+/', '', strtolower($s));
        return $normalize($a) === $normalize($b);
    }
}
