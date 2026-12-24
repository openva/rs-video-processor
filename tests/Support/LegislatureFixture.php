<?php

namespace RichmondSunlight\VideoProcessor\Tests\Support;

use PDO;

/**
 * Sessions, bills and legislators shaped like production's, for the tests of everything that
 * links what a video shows to them: each regular session numbers its bills from 1, bills for
 * the next session are prefiled from November, special sessions may have no end date, and
 * people.name is "Last, First".
 *
 * Works on its own database or on one from TestDatabaseFactory.
 */
final class LegislatureFixture
{
    // Sessions. Before 2013 or so, regular sessions have a suffix too (2012's is 1).
    public const SESSION_2012 = 12;
    public const SPECIAL_2012 = 13;
    public const SESSION_2019 = 22;
    public const SESSION_2020 = 23;
    public const SPECIAL_2020 = 24;
    public const SESSION_2025 = 31;
    public const SESSION_2026 = 32;
    public const SPECIAL_2026 = 33;
    public const SESSION_2027 = 34;

    // Bills.
    public const HB1301_2012 = 24483;
    public const HB1301_SPECIAL_2012 = 24625;
    public const HB277_2019 = 100;
    public const HJ614_2019 = 101;
    public const HB1_2020 = 200;
    public const HB2_2020 = 201;
    public const HB1_SPECIAL_2020 = 240;
    public const HB5001_SPECIAL_2020 = 241;
    public const HB5_2025 = 310;
    public const HB277_2025 = 311;
    public const HB1_2026 = 320;
    public const HB5_2026 = 321;
    public const HB10_2026 = 322;
    public const HB20_2026 = 323;
    public const HB277_2026 = 324;
    public const HB1138_2026 = 325;
    public const HJ1138_2026 = 326;
    public const SB142_2026 = 327;
    public const HB2_2026 = 328;
    public const HB1_SPECIAL_2026 = 330;

    // People.
    public const GLENN_DAVIS = 384;
    public const WILL_DAVIS = 500;
    public const MARK_OBENSHAIN = 286;
    public const CHRIS_OBENSHAIN = 520;
    public const SCOTT_SUROVELL = 342;
    public const RICHARD_STUART = 343;
    // Ellen McLaughlin was Ellen Campbell while Jeff Campbell sat; Emily Jordan was Emily Brewer.
    public const ELLEN_MCLAUGHLIN = 491;
    public const JEFF_CAMPBELL = 382;
    public const EMILY_JORDAN = 435;

    public static function install(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS sessions (id INTEGER PRIMARY KEY, year INTEGER, suffix INTEGER,
            date_started TEXT, date_ended TEXT)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS bills (id INTEGER PRIMARY KEY, number TEXT, session_id INTEGER,
            chamber TEXT, date_introduced TEXT)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS people (id INTEGER PRIMARY KEY, name TEXT, name_formal TEXT, alternate_names TEXT)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS terms (person_id INTEGER, session_id INTEGER, chamber TEXT,
            party TEXT, district_id INTEGER, date_started TEXT, date_ended TEXT)');

        $sessions = [
            [self::SESSION_2012, 2012, 1, '2012-01-11', '2012-03-10'],
            [self::SPECIAL_2012, 2012, 2, '2012-03-10', '2012-04-18'],
            [self::SESSION_2019, 2019, null, '2019-01-09', '2019-02-24'],
            [self::SESSION_2020, 2020, null, '2020-01-08', '2020-03-12'],
            [self::SPECIAL_2020, 2020, 1, '2020-08-18', '2020-11-09'],
            [self::SESSION_2025, 2025, null, '2025-01-08', '2025-02-22'],
            [self::SESSION_2026, 2026, null, '2026-01-14', '2026-03-14'],
            [self::SPECIAL_2026, 2026, 1, '2026-04-23', null],
            [self::SESSION_2027, 2027, null, '2027-01-13', '2027-02-27'],
        ];
        foreach ($sessions as $row) {
            $pdo->prepare('INSERT INTO sessions (id, year, suffix, date_started, date_ended) VALUES (?, ?, ?, ?, ?)')
                ->execute($row);
        }

        $bills = [
            [self::HB1301_2012, 'hb1301', self::SESSION_2012, 'house', '2012-03-01'],
            [self::HB1301_SPECIAL_2012, 'hb1301', self::SPECIAL_2012, 'house', '2012-03-01'],
            [self::HB277_2019, 'hb277', self::SESSION_2019, 'house', '2018-12-01'],
            [self::HJ614_2019, 'hj614', self::SESSION_2019, 'house', '2019-01-02'],
            [self::HB1_2020, 'hb1', self::SESSION_2020, 'house', '2019-11-18'],
            [self::HB2_2020, 'hb2', self::SESSION_2020, 'house', '2019-11-18'],
            [self::HB1_SPECIAL_2020, 'hb1', self::SPECIAL_2020, 'house', '2020-08-18'],
            [self::HB5001_SPECIAL_2020, 'hb5001', self::SPECIAL_2020, 'house', '2020-08-18'],
            [self::HB5_2025, 'hb5', self::SESSION_2025, 'house', '2024-11-18'],
            [self::HB277_2025, 'hb277', self::SESSION_2025, 'house', '2025-01-08'],
            [self::HB1_2026, 'hb1', self::SESSION_2026, 'house', '2025-11-17'],
            [self::HB5_2026, 'hb5', self::SESSION_2026, 'house', '2025-11-17'],
            [self::HB10_2026, 'hb10', self::SESSION_2026, 'house', '2025-11-17'],
            [self::HB20_2026, 'hb20', self::SESSION_2026, 'house', '2025-12-20'],
            [self::HB277_2026, 'hb277', self::SESSION_2026, 'house', '2026-01-14'],
            [self::HB1138_2026, 'hb1138', self::SESSION_2026, 'house', '2026-01-14'],
            [self::HJ1138_2026, 'hj1138', self::SESSION_2026, 'house', '2026-01-14'],
            [self::SB142_2026, 'sb142', self::SESSION_2026, 'senate', '2026-01-14'],
            [self::HB2_2026, 'hb2', self::SESSION_2026, 'house', '2025-11-17'],
            [self::HB1_SPECIAL_2026, 'hb1', self::SPECIAL_2026, 'house', '2026-04-23'],
        ];
        foreach ($bills as $row) {
            $pdo->prepare('INSERT INTO bills (id, number, session_id, chamber, date_introduced) VALUES (?, ?, ?, ?, ?)')
                ->execute($row);
        }

        $people = [
            [self::GLENN_DAVIS, 'Davis, Glenn', 'Glenn R. Davis', 'house', 'R', '2014-01-08', '2024-01-10'],
            [self::WILL_DAVIS, 'Davis, Will', 'Will P. Davis', 'house', 'R', '2024-01-10', null],
            [self::MARK_OBENSHAIN, 'Obenshain, Mark', 'Mark D. Obenshain', 'senate', 'R', '2004-01-01', null],
            [self::CHRIS_OBENSHAIN, 'Obenshain, Chris', 'Joseph C. Obenshain', 'house', 'R', '2024-01-10', '2026-01-13'],
            [self::SCOTT_SUROVELL, 'Surovell, Scott', 'Scott A. Surovell', 'senate', 'D', '2010-01-13', null],
            [self::RICHARD_STUART, 'Stuart, Richard', 'Richard H. Stuart', 'senate', 'R', '2008-01-09', null],
            [self::ELLEN_MCLAUGHLIN, 'McLaughlin, Ellen', 'Ellen H. McLaughlin', 'house', 'R', '2023-01-11', null],
            [self::JEFF_CAMPBELL, 'Campbell, Jeff', 'Jeffrey L. Campbell', 'house', 'R', '2014-01-08', '2024-01-10'],
            [self::EMILY_JORDAN, 'Jordan, Emily', 'Emily M. Jordan', 'house', 'R', '2018-01-10', '2023-11-19'],
            [self::EMILY_JORDAN, 'Jordan, Emily', 'Emily M. Jordan', 'senate', 'R', '2024-01-10', null],
        ];
        $alternateNames = [
            self::ELLEN_MCLAUGHLIN => '[{"name": "Campbell, Ellen", "name_formal": "Ellen H. Campbell", "date_ended": "2023-04-12"}]',
            self::EMILY_JORDAN => '[{"name": "Brewer, Emily", "name_formal": "Emily M. Brewer", "date_ended": "2023-04-12"}]',
        ];
        $inserted = [];
        foreach ($people as [$id, $name, $formal, $chamber, $party, $started, $ended]) {
            if (!isset($inserted[$id])) {
                $pdo->prepare('INSERT INTO people (id, name, name_formal, alternate_names) VALUES (?, ?, ?, ?)')
                    ->execute([$id, $name, $formal, $alternateNames[$id] ?? null]);
                $inserted[$id] = true;
            }
            $pdo->prepare('INSERT INTO terms (person_id, chamber, party, date_started, date_ended) VALUES (?, ?, ?, ?, ?)')
                ->execute([$id, $chamber, $party, $started, $ended]);
        }
    }
}
