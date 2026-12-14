<?php

namespace RichmondSunlight\VideoProcessor\Maintenance;

use PDO;
use RichmondSunlight\VideoProcessor\Resolution\FuzzyMatcher\BillNumberMatcher;
use RichmondSunlight\VideoProcessor\Resolution\ChyronIgnoreList;
use RichmondSunlight\VideoProcessor\Resolution\NonNameText;
use RichmondSunlight\VideoProcessor\Resolution\SessionCalendar;

/**
 * Finds video_index links that cannot be true, whatever the video shows:
 *
 *  - speaker_out_of_office: a speaker linked to someone who held no office on the video's date
 *    (a 2025 name plate taken for Glenn Davis, who left the House in 2024);
 *  - speaker_not_a_name: a speaker linked from text that names no one ("Public Testimony");
 *  - bill_out_of_play: a bill that a video that day can't show (SessionCalendar): another
 *    session's (reconvened sessions matched to 2019's bills) or one not yet introduced;
 *  - bill_wrong_type: a bill of another type than the chyron reads (HB 1138 taken for HJ 1138);
 *  - bill_not_a_bill: a bill linked from a calendar heading or the like (config/chyron_ignore.yaml).
 *
 * Each was found in production in December 2026, thousands of times. bin/audit_data.php reports
 * them; IndexLinkRepairer unlinks them and resolves the rows again.
 */
class LinkAudit
{
    /** @var array<string, bool> */
    private array $inOffice = [];

    /** @var array<int, ?string> */
    private array $billNumbers = [];

    private SessionCalendar $calendar;
    private BillNumberMatcher $billMatcher;

    public function __construct(
        private PDO $pdo,
        ?SessionCalendar $calendar = null,
        ?BillNumberMatcher $billMatcher = null
    ) {
        $this->calendar = $calendar ?? new SessionCalendar($pdo);
        $this->billMatcher = $billMatcher ?? new BillNumberMatcher();
    }

    /**
     * The next videos with linked rows, by file ID.
     *
     * @param string|null $since only videos recorded on or after this date
     * @return list<int>
     */
    public function videos(int $afterFileId, int $limit, ?string $since = null): array
    {
        $sql = 'SELECT DISTINCT vi.file_id
            FROM video_index vi
            INNER JOIN files f ON f.id = vi.file_id
            WHERE vi.file_id > :after AND vi.linked_id IS NOT NULL AND vi.ignored != \'y\'';
        $params = [':after' => $afterFileId];
        if ($since !== null) {
            $sql .= ' AND f.date >= :since';
            $params[':since'] = $since;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY vi.file_id LIMIT ' . max(1, $limit));
        $stmt->execute($params);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @return list<array{id:int, file_id:int, check:string, type:string, raw_text:string, linked_id:int}>
     */
    public function findings(int $fileId): array
    {
        $stmt = $this->pdo->prepare('SELECT vi.id, vi.type, vi.raw_text, vi.linked_id, f.date
            FROM video_index vi
            INNER JOIN files f ON f.id = vi.file_id
            WHERE vi.file_id = :file_id AND vi.linked_id IS NOT NULL AND vi.ignored != \'y\'
            ORDER BY vi.id');
        $stmt->execute([':file_id' => $fileId]);

        $findings = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $check = $this->check($row['type'], (string) $row['raw_text'], (int) $row['linked_id'], substr((string) $row['date'], 0, 10));
            if ($check !== null) {
                $findings[] = [
                    'id' => (int) $row['id'],
                    'file_id' => $fileId,
                    'check' => $check,
                    'type' => (string) $row['type'],
                    'raw_text' => (string) $row['raw_text'],
                    'linked_id' => (int) $row['linked_id'],
                ];
            }
        }
        return $findings;
    }

    private function check(string $type, string $raw, int $linkedId, string $date): ?string
    {
        if ($type === 'legislator') {
            if (NonNameText::matches($raw)) {
                return 'speaker_not_a_name';
            }
            return $this->personInOffice($linkedId, $date) ? null : 'speaker_out_of_office';
        }
        if ($type === 'bill') {
            if (ChyronIgnoreList::default()->ignoresBill($raw)) {
                return 'bill_not_a_bill';
            }
            if (!$this->calendar->isInPlay($linkedId, $date)) {
                return 'bill_out_of_play';
            }
            $parsed = $this->billMatcher->parseBillNumber($raw);
            $number = $this->billNumber($linkedId);
            if ($parsed !== null && $number !== null) {
                $prefix = substr($this->billMatcher->databaseNumber($parsed['chamber'], $parsed['type'], '0'), 0, 2);
                if (!str_starts_with($number, $prefix)) {
                    return 'bill_wrong_type';
                }
            }
        }
        return null;
    }

    private function personInOffice(int $personId, string $date): bool
    {
        $key = $personId . '@' . $date;
        if (!isset($this->inOffice[$key])) {
            $stmt = $this->pdo->prepare('SELECT 1 FROM terms
                WHERE person_id = :id AND date_started <= :started
                  AND (date_ended IS NULL OR date_ended >= :ended)
                LIMIT 1');
            $stmt->execute([':id' => $personId, ':started' => $date, ':ended' => $date]);
            $this->inOffice[$key] = (bool) $stmt->fetchColumn();
        }
        return $this->inOffice[$key];
    }

    private function billNumber(int $billId): ?string
    {
        if (!array_key_exists($billId, $this->billNumbers)) {
            $stmt = $this->pdo->prepare('SELECT number FROM bills WHERE id = :id');
            $stmt->execute([':id' => $billId]);
            $number = $stmt->fetchColumn();
            $this->billNumbers[$billId] = $number === false ? null : strtolower((string) $number);
        }
        return $this->billNumbers[$billId];
    }
}
