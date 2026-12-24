<?php

namespace RichmondSunlight\VideoProcessor\Tests\Analysis\Speakers;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Analysis\Speakers\LegislatorDirectory;
use Symfony\Component\Yaml\Yaml;

/**
 * Speaker chyrons as OCR read them in production (tests/fixtures/chyron-names.yaml), matched
 * against production's roster (tests/fixtures/legislator-terms.csv), so a misreading is matched
 * among everyone in office that day, as in production, and a match to the wrong one shows.
 *
 * A case marked fails_today is one today's matcher gets wrong: it is reported as incomplete
 * until the matcher gets it right, and then fails until the mark is removed, so the fixture
 * keeps saying which cases are known to fail.
 */
class ChyronNameFixtureTest extends TestCase
{
    private const CASES = __DIR__ . '/../../fixtures/chyron-names.yaml';
    private const ROSTER = __DIR__ . '/../../fixtures/legislator-terms.csv';

    private static ?LegislatorDirectory $directory = null;

    /** @var array<int, string> people.id => people.name */
    private static array $names = [];

    #[DataProvider('labeled')]
    public function testMatchesWhomTheChyronNames(
        string $text,
        string $date,
        string $chamber,
        ?int $expected,
        ?string $failsToday
    ): void {
        $ids = self::directory()->matchIds($text, $date, $chamber);
        $found = count($ids) === 1 ? $ids[0] : null;
        $right = $found === $expected;

        if ($failsToday !== null) {
            $this->assertFalse(
                $right,
                'Now matched correctly: remove fails_today from this case in chyron-names.yaml.'
            );
            $this->markTestIncomplete('Known to fail: ' . $failsToday);
        }

        // A tie matches no one, as matchId() decides.
        $this->assertTrue($right, sprintf(
            '%s (%s, %s) should match %s, but matches %s.',
            json_encode($text, JSON_UNESCAPED_UNICODE),
            $date,
            $chamber,
            $this->describe($expected === null ? [] : [$expected]),
            $this->describe($ids)
        ));
    }

    public function testEveryCaseIsLabeled(): void
    {
        $unlabeled = array_filter(self::cases(), fn(array $case) => $case['names'] === '?');
        if ($unlabeled !== []) {
            $this->markTestIncomplete(count($unlabeled) . ' chyrons in chyron-names.yaml await labeling.');
        }
        $this->assertSame([], $unlabeled);
    }

    public function testEveryLabelIsSomeoneInTheRoster(): void
    {
        self::directory();
        foreach (self::cases() as $case) {
            if (is_int($case['names'])) {
                $this->assertArrayHasKey($case['names'], self::$names, $case['text']);
            }
        }
    }

    /** @return iterable<string, array{string, string, string, ?int, ?string}> */
    public static function labeled(): iterable
    {
        foreach (self::cases() as $i => $case) {
            if ($case['names'] === '?') {
                continue;
            }
            $label = sprintf('%d: %s', $i + 1, str_replace("\n", ' / ', $case['text']));
            yield $label => [
                $case['text'],
                (string) $case['date'],
                $case['chamber'],
                $case['names'],
                $case['fails_today'] ?? null,
            ];
        }
    }

    /** @return list<array<string, mixed>> */
    private static function cases(): array
    {
        return Yaml::parseFile(self::CASES);
    }

    private static function directory(): LegislatorDirectory
    {
        if (self::$directory === null) {
            $pdo = new PDO('sqlite::memory:');
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->exec('CREATE TABLE people (id INTEGER PRIMARY KEY, name TEXT, name_formal TEXT, alternate_names TEXT)');
            $pdo->exec('CREATE TABLE terms (person_id INTEGER, chamber TEXT, date_started TEXT, date_ended TEXT)');
            $person = $pdo->prepare('INSERT OR IGNORE INTO people (id, name, name_formal, alternate_names) VALUES (?, ?, ?, ?)');
            $term = $pdo->prepare('INSERT INTO terms (person_id, chamber, date_started, date_ended) VALUES (?, ?, ?, ?)');

            $csv = fopen(self::ROSTER, 'r');
            fgetcsv($csv, null, ',', '"', '');
            while (($row = fgetcsv($csv, null, ',', '"', '')) !== false) {
                [$id, $name, $formal, $chamber, $started, $ended, $alternates] = $row;
                $person->execute([(int) $id, $name, $formal === '' ? null : $formal, $alternates === '' ? null : $alternates]);
                $term->execute([(int) $id, $chamber, $started, $ended === '' ? null : $ended]);
                self::$names[(int) $id] = $name;
            }
            fclose($csv);

            self::$directory = new LegislatorDirectory($pdo);
        }
        return self::$directory;
    }

    /** "no one", a name, or the names of a tie. */
    private function describe(array $ids): string
    {
        if ($ids === []) {
            return 'no one';
        }
        return implode(' and ', array_map(fn($id) => sprintf('%s (%d)', self::$names[$id] ?? '?', $id), $ids));
    }
}
