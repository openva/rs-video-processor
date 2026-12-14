<?php

namespace RichmondSunlight\VideoProcessor\Tests\Resolution;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Resolution\LegislatorResolver;

class LegislatorResolverTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE people (id INTEGER PRIMARY KEY, name TEXT, name_formal TEXT)');
        $this->pdo->exec('CREATE TABLE terms (person_id INTEGER, chamber TEXT, party TEXT, district_id INTEGER,
            date_started TEXT, date_ended TEXT)');
        $this->pdo->exec('CREATE TABLE sessions (id INTEGER PRIMARY KEY, date_started TEXT, date_ended TEXT)');

        $this->pdo->exec("INSERT INTO sessions VALUES (30, '2024-01-10', '2024-03-09')");
        $this->pdo->exec("INSERT INTO sessions VALUES (33, '2026-04-23', NULL)");

        // Glenn Davis's term ended on the day the 2024 session began, when Will Davis's began.
        $this->pdo->exec("INSERT INTO people VALUES (384, 'Davis, Glenn', 'Glenn R. Davis')");
        $this->pdo->exec("INSERT INTO terms VALUES (384, 'house', 'R', 84, '2014-01-08', '2024-01-10')");
        $this->pdo->exec("INSERT INTO people VALUES (500, 'Davis, Will', 'Will P. Davis')");
        $this->pdo->exec("INSERT INTO terms VALUES (500, 'house', 'R', 84, '2024-01-10', NULL)");
    }

    public function testLeavesOutSomeoneWhoseTermEndedAsTheSessionBegan(): void
    {
        $result = (new LegislatorResolver($this->pdo))->resolve('Delegate Davis', ['session_id' => 30]);

        $this->assertSame(500, (int) $result['id']);
    }

    public function testIncludesLegislatorsInASessionStillUnderway(): void
    {
        $result = (new LegislatorResolver($this->pdo))->resolve('Delegate Davis', ['session_id' => 33]);

        $this->assertSame(500, (int) $result['id']);
    }
}
