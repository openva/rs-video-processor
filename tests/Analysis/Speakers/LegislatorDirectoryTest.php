<?php

namespace RichmondSunlight\VideoProcessor\Tests\Analysis\Speakers;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Analysis\Speakers\LegislatorDirectory;
use RichmondSunlight\VideoProcessor\Tests\Support\LegislatureFixture as L;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;

/**
 * Names and terms as they are in production: people.name is "Last, First",
 * people.name_formal is how chyrons write it.
 */
class LegislatorDirectoryTest extends TestCase
{
    private const GLENN_DAVIS = 384;
    private const WILL_DAVIS = 500;
    private const MARK_OBENSHAIN = 286;
    private const CHRIS_OBENSHAIN = 520;
    private const RICHARD_STUART = 343;

    private LegislatorDirectory $directory;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE people (id INTEGER PRIMARY KEY, name TEXT, name_formal TEXT)');
        $pdo->exec('CREATE TABLE terms (person_id INTEGER, chamber TEXT, date_started TEXT, date_ended TEXT)');

        $people = [
            [self::GLENN_DAVIS, 'Davis, Glenn', 'Glenn R. Davis', 'house', '2014-01-08', '2024-01-10'],
            [self::WILL_DAVIS, 'Davis, Will', 'Will P. Davis', 'house', '2024-01-10', null],
            [self::MARK_OBENSHAIN, 'Obenshain, Mark', 'Mark D. Obenshain', 'senate', '2004-01-01', null],
            [self::CHRIS_OBENSHAIN, 'Obenshain, Chris', 'Joseph C. Obenshain', 'house', '2024-01-10', '2026-01-13'],
            [self::RICHARD_STUART, 'Stuart, Richard', 'Richard H. Stuart', 'senate', '2008-01-09', null],
            [285, 'Norment, Tommy', ' Thomas K. Norment, Jr.', 'senate', '1992-01-01', '2024-01-10'],
            [334, 'Garrett, Scott', 'Dr. T. Scott Garrett', 'house', '2010-01-13', '2020-01-07'],
            [82, 'Scott, Ed', 'Edward T. Scott', 'house', '2004-01-01', '2016-01-12'],
            [80, 'Rust, Tom', 'Thomas Davis Rust', 'house', '2002-01-01', '2016-01-12'],
            [33, 'Gear, Tom', 'Thomas D. Gear', 'house', '2002-01-01', '2010-12-30'],
            [278, 'Locke, Mamie', 'Mamie E. Locke', 'senate', '2004-01-01', null],
            [376, 'Favola, Barbara', 'Barbara A. Favola', 'senate', '2012-01-11', null],
            [403, 'McPike, Jeremy', 'Jeremy S. McPike', 'senate', '2016-01-13', null],
            [419, 'Hayes, Cliff', 'Clifton Eugene Hayes, Jr.', 'house', '2017-01-11', null],
            [450, 'Helmer, Dan', 'Dan I. Helmer', 'house', '2019-11-16', null],
            [541, 'Singh, JJ', 'JJ Singh', 'house', '2025-01-07', null],
            // A former legislator with no term in the period.
            [303, 'Williams, Martin', 'Martin E. Williams', 'senate', '1996-01-01', '2008-01-08'],
        ];
        $person = $pdo->prepare('INSERT INTO people (id, name, name_formal) VALUES (?, ?, ?)');
        $term = $pdo->prepare('INSERT INTO terms (person_id, chamber, date_started, date_ended) VALUES (?, ?, ?, ?)');
        foreach ($people as [$id, $name, $formal, $chamber, $started, $ended]) {
            $person->execute([$id, $name, $formal]);
            $term->execute([$id, $chamber, $started, $ended]);
        }

        $this->directory = new LegislatorDirectory($pdo);
    }

    public function testMatchesTheNameAsChyronsWriteIt(): void
    {
        $this->assertSame(self::RICHARD_STUART, $this->directory->matchId('Richard H. Stuart', '2025-02-01', 'senate'));
    }

    public function testMatchesFirstAndLastName(): void
    {
        $this->assertSame(self::GLENN_DAVIS, $this->directory->matchId('Glenn Davis', '2020-02-01', 'house'));
    }

    public function testMatchesAnAlternateNameOnlyWhileItWasInUse(): void
    {
        $directory = $this->withAlternateNames();
        $this->assertSame(L::ELLEN_MCLAUGHLIN, $directory->matchId('Ellen H. Campbell', '2023-04-12', 'house'));
        $this->assertSame(L::EMILY_JORDAN, $directory->matchId('Emily M. Brewer', '2023-02-01', 'house'));
        $this->assertNull($directory->matchId('Ellen H. Campbell', '2023-04-13', 'house'));
        $this->assertSame(L::ELLEN_MCLAUGHLIN, $directory->matchId('Ellen H. McLaughlin', '2023-02-01', 'house'));
    }

    public function testAnAlternateSurnameTiesWithWhoeverHadItToo(): void
    {
        $directory = $this->withAlternateNames();
        $this->assertSame([L::JEFF_CAMPBELL, L::ELLEN_MCLAUGHLIN], $directory->matchIds('Delegate Campbell', '2023-02-01', 'house'));
        $this->assertSame([L::JEFF_CAMPBELL], $directory->matchIds('Delegate Campbell', '2023-06-01', 'house'));
    }

    /** setUp()'s people table has no alternate_names, as production's hasn't until it's added. */
    private function withAlternateNames(): LegislatorDirectory
    {
        $pdo = TestDatabaseFactory::create();
        L::install($pdo);
        return new LegislatorDirectory($pdo);
    }

    public function testDoesNotMatchSomeoneOutOfOffice(): void
    {
        $this->assertNull($this->directory->matchId('Glenn R. Davis', '2025-12-05', 'house'));
    }

    public function testDoesNotMatchAnotherNameThatLooksAlike(): void
    {
        // File 5167: a chyron read "DAVID LEVY", which was taken for Glenn Davis.
        $this->assertNull($this->directory->matchId('DAVID LEVY', '2023-07-22', 'senate'));
        // Chyrons of Sen. William M. Stanley were taken for Martin Williams, out of office since 2008.
        $this->assertNull($this->directory->matchId('WILLIAM M. STANLEY', '2025-07-22', 'senate'));
    }

    public function testMatchesALastNameToWhoeverHeldOffice(): void
    {
        // File 5136: "Delegate Davis" in December 2025 is Will Davis.
        $this->assertSame(self::WILL_DAVIS, $this->directory->matchId('Delegate Davis', '2025-12-05', 'house'));
    }

    public function testPrefersTheVideosChamberWhenNamesTie(): void
    {
        $this->assertSame(self::MARK_OBENSHAIN, $this->directory->matchId('Obenshain', '2025-12-05', 'senate'));
        $this->assertSame(self::CHRIS_OBENSHAIN, $this->directory->matchId('Obenshain', '2025-12-05', 'house'));
    }

    public function testMatchesLegislatorsFromTheOtherChamber(): void
    {
        // Legislators testify on their bills before the other chamber's committees.
        $this->assertSame(self::MARK_OBENSHAIN, $this->directory->matchId('Senator Obenshain', '2025-12-05', 'house'));
        $this->assertSame(self::CHRIS_OBENSHAIN, $this->directory->matchId('Delegate Obenshain', '2025-12-05', 'senate'));
        $this->assertSame(self::RICHARD_STUART, $this->directory->matchId('STUART', '2025-02-01', 'house'));
    }

    public function testMatchesTheNameLineOfATwoLineChyron(): void
    {
        // Chyrons before 2020 put the place and party on a second line.
        $this->assertSame(285, $this->directory->matchId("Senator Norment\n(R) James City", '2010-02-01', 'senate'));
        $this->assertSame(334, $this->directory->matchId("Del. T. Scott Garrett\nLynchburg (R23)", '2010-02-01', 'house'));
        $this->assertSame(80, $this->directory->matchId("Del. Thomas D. Rust\nFairfax (R86)", '2010-02-01', 'house'));
        // The same chyron, read as one line.
        $this->assertSame(285, $this->directory->matchId('Senator Norment (R) James City', '2010-02-01', 'senate'));
    }

    public function testMatchesInitialsWithoutASpaceAfterThem(): void
    {
        $this->assertSame(403, $this->directory->matchId('JEREMY S.MCPIKE', '2025-02-01', 'senate'));
    }

    public function testMatchesANicknameInParentheses(): void
    {
        $this->assertSame(419, $this->directory->matchId('Del. C. E. (Cliff) Hayes', '2025-02-01', 'house'));
    }

    public function testIgnoresOcrNoiseAfterTheName(): void
    {
        $this->assertSame(278, $this->directory->matchId('LOCKE -', '2025-02-01', 'senate'));
        $this->assertSame(376, $this->directory->matchId('FAVOLA a', '2025-02-01', 'senate'));
    }

    public function testMatchesTheSurnameAndFirstInitial(): void
    {
        $this->assertSame(450, $this->directory->matchId('Del. Daniel I. Helmer', '2025-02-01', 'house'));
        $this->assertSame(541, $this->directory->matchId('Del. J J Singh', '2025-02-01', 'house'));
        // The surname alone, with another first initial, is not enough.
        $this->assertNull($this->directory->matchId('Robert Helmer', '2025-02-01', 'house'));
    }

    public function testAGarbledSurnameNeedsATitleAndPartyBehindIt(): void
    {
        $this->assertSame(285, $this->directory->matchId("Senator Ncrmcnt\n(R) James City", '2011-02-23', 'senate'));
        // Staff and witnesses have neither.
        $this->assertNull($this->directory->matchId('Ncrmcnt', '2011-02-23', 'senate'));
        $this->assertNull($this->directory->matchId('Senator Ncrmcnt', '2011-02-23', 'senate'));
    }

    public function testAGarbledSurnameIsMatchedOnlyInTheTitlesChamber(): void
    {
        $this->assertNull($this->directory->matchId("Del. Ncrmcnt\n(R) James City", '2011-02-23', 'house'));
    }

    public function testAFirstNameThatIsSomeoneElsesIsNotOverlooked(): void
    {
        $this->assertNull($this->directory->matchId("Del. Robert Haves. Jr.\nNorfolk (D90)", '2025-02-01', 'house'));
    }

    public function testAFirstNameAloneDoesNotMatchAnUnrelatedSurname(): void
    {
        $this->assertNull($this->directory->matchId("Del. Cliff Jackson\nNorfolk (D90)", '2025-02-01', 'house'));
        $this->assertNull($this->directory->matchId('Del. Cliff Harrison', '2025-02-01', 'house'));
    }

    public function testDoesNotMatchOcrNoise(): void
    {
        $this->assertNull($this->directory->matchId('a oe', '2025-02-01', 'house'));
        $this->assertNull($this->directory->matchId('ay ae', '2025-02-01', 'house'));
    }

    /**
     * matchIds() says why matchId() found no one: nobody, or more than one equally.
     */
    public function testListsEveryoneATieIsBetween(): void
    {
        $this->assertSame([self::WILL_DAVIS], $this->directory->matchIds('Delegate Davis', '2025-12-05', 'house'));
        $this->assertSame([], $this->directory->matchIds('Someone Unknown', '2025-12-05', 'house'));

        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE people (id INTEGER PRIMARY KEY, name TEXT, name_formal TEXT)');
        $pdo->exec('CREATE TABLE terms (person_id INTEGER, chamber TEXT, date_started TEXT, date_ended TEXT)');
        $pdo->exec("INSERT INTO people VALUES (449, 'Cole, Josh', 'Joshua G. Cole'), (554, 'Cole, Nicole', 'Nicole Tarlton Cole')");
        $pdo->exec("INSERT INTO terms VALUES (449, 'house', '2020-01-08', NULL), (554, 'house', '2026-01-14', NULL)");
        $coles = new LegislatorDirectory($pdo);

        $this->assertSame([449, 554], $coles->matchIds('Delegate Cole', '2026-02-03', 'house'));
        $this->assertNull($coles->matchId('Delegate Cole', '2026-02-03', 'house'));
    }
}
