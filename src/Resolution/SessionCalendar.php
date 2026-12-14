<?php

namespace RichmondSunlight\VideoProcessor\Resolution;

use PDO;

/**
 * Which bills a video recorded on a given date can show.
 *
 * Bill numbers start again at 1 every regular session, so "HB 277" names a different bill each
 * year. Bills were once looked up only in the session whose dates contained the video's, which
 * left every reconvened session (in April, after the session's end) and every interim meeting
 * with no bills at all, while some reconvened sessions had their bills matched to 2019's.
 *
 * A bill can appear on a date when it had been introduced by then, and its session is, in order
 * of preference:
 *  1. a session under way that day (one with a known end date); else
 *  2. the latest session to have ended (for reconvened sessions and interim work on its bills),
 *     a session begun with no end date yet (as special sessions often are), or the next
 *     session (whose bills are prefiled from November); else
 *  3. the latest regular session, when a special session has come since.
 * Regular sessions are the ones begun in January: suffix can't tell them, as before 2013 or so
 * regular sessions have one too (2012's is 1, its special session's 2).
 * When two bills of the same number are equally likely, findBill() finds neither: a wrong bill
 * is worse than none.
 */
class SessionCalendar
{
    /** @var list<array{id:int, regular:bool, started:string, ended:?string}>|null */
    private ?array $sessions = null;

    /** @var array<string, list<list<int>>> Session IDs on each date, by preference */
    private array $tiers = [];

    /** @var array<int, array{session_id:int, introduced:?string}|null> */
    private array $bills = [];

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * The bills.id of a bill number ("hb277", "hj614", "sr142") on a date, or null if no bill or
     * more than one could be meant.
     */
    public function findBill(string $date, string $number): ?int
    {
        $tiers = $this->sessionsOn($date);
        $sessionIds = array_merge(...$tiers);
        if ($sessionIds === []) {
            return null;
        }

        $stmt = $this->pdo->prepare('SELECT id, session_id FROM bills
            WHERE number = ? AND session_id IN (' . implode(',', array_fill(0, count($sessionIds), '?')) . ')
              AND (date_introduced IS NULL OR date_introduced <= ?)');
        $stmt->execute(array_merge([strtolower($number)], $sessionIds, [$date]));
        $bills = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($tiers as $tier) {
            $found = array_values(array_filter(
                $bills,
                fn($bill) => in_array((int) $bill['session_id'], $tier, true)
            ));
            if (count($found) === 1) {
                return (int) $found[0]['id'];
            }
            if (count($found) > 1) {
                return null;
            }
        }
        return null;
    }

    /**
     * Whether a bill can appear in a video recorded on this date.
     */
    public function isInPlay(int $billId, string $date): bool
    {
        if (!array_key_exists($billId, $this->bills)) {
            $stmt = $this->pdo->prepare('SELECT session_id, date_introduced FROM bills WHERE id = ?');
            $stmt->execute([$billId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $this->bills[$billId] = $row ? [
                'session_id' => (int) $row['session_id'],
                'introduced' => $row['date_introduced'] !== null ? substr((string) $row['date_introduced'], 0, 10) : null,
            ] : null;
        }
        $bill = $this->bills[$billId];
        if ($bill === null || ($bill['introduced'] !== null && $bill['introduced'] > $date)) {
            return false;
        }
        return in_array($bill['session_id'], array_merge(...$this->sessionsOn($date)), true);
    }

    /**
     * @return list<list<int>> session IDs, most preferred first
     */
    private function sessionsOn(string $date): array
    {
        if (isset($this->tiers[$date])) {
            return $this->tiers[$date];
        }

        $underWay = [];
        $recent = [];
        $lastEnded = null;
        $latestRegular = null;
        $next = null;
        foreach ($this->sessions() as $session) {
            if ($session['started'] > $date) {
                if ($next === null || $session['started'] < $next['started']) {
                    $next = $session;
                }
                continue;
            }
            if ($session['ended'] === null) {
                $recent[] = $session['id'];
            } elseif ($date <= $session['ended']) {
                $underWay[] = $session['id'];
            } elseif ($lastEnded === null || $session['ended'] > $lastEnded['ended']) {
                $lastEnded = $session;
            }
            if ($session['regular'] && ($latestRegular === null || $session['started'] > $latestRegular['started'])) {
                $latestRegular = $session;
            }
        }
        foreach ([$lastEnded, $next] as $session) {
            if ($session !== null) {
                $recent[] = $session['id'];
            }
        }
        $recent = array_values(array_diff(array_unique($recent), $underWay));
        $older = $latestRegular !== null ? array_values(array_diff([$latestRegular['id']], $underWay, $recent)) : [];

        return $this->tiers[$date] = [$underWay, $recent, $older];
    }

    /**
     * @return list<array{id:int, regular:bool, started:string, ended:?string}>
     */
    private function sessions(): array
    {
        if ($this->sessions === null) {
            $this->sessions = [];
            foreach ($this->pdo->query('SELECT id, date_started, date_ended FROM sessions', PDO::FETCH_ASSOC) as $row) {
                $started = substr((string) $row['date_started'], 0, 10);
                $this->sessions[] = [
                    'id' => (int) $row['id'],
                    'regular' => substr($started, 5, 2) === '01',
                    'started' => $started,
                    'ended' => $row['date_ended'] !== null ? substr((string) $row['date_ended'], 0, 10) : null,
                ];
            }
        }
        return $this->sessions;
    }
}
