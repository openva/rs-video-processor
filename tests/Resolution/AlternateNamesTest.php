<?php

namespace RichmondSunlight\VideoProcessor\Tests\Resolution;

use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Resolution\AlternateNames;

class AlternateNamesTest extends TestCase
{
    private const ELLEN = [
        'name' => 'McLaughlin, Ellen',
        'alternate_names' => '[{"name": "Campbell, Ellen", "name_formal": "Ellen H. Campbell", "date_ended": "2023-04-12"}]',
    ];

    public function testReadsAlternateNames(): void
    {
        $this->assertSame(
            [['name' => 'Campbell, Ellen', 'name_formal' => 'Ellen H. Campbell', 'date_started' => null, 'date_ended' => '2023-04-12']],
            AlternateNames::of(self::ELLEN)
        );
    }

    public function testANameIsUsedThroughTheDaysItBeganAndEnded(): void
    {
        $this->assertCount(1, AlternateNames::usedOn(self::ELLEN, '2023-04-12'));
        $this->assertSame([], AlternateNames::usedOn(self::ELLEN, '2023-04-13'));

        $later = ['alternate_names' => '[{"name": "Smith, Bobby", "date_started": "2020-01-08"}]'];
        $this->assertSame([], AlternateNames::usedOn($later, '2020-01-07'));
        $this->assertCount(1, AlternateNames::usedOn($later, '2020-01-08'));
    }

    public function testANameWithoutDatesIsUsedOnAnyDate(): void
    {
        $person = ['name' => 'Orrock, Robert', 'alternate_names' => '[{"name": "Orrock, Bobby"}]'];
        $this->assertSame(
            [['name' => 'Orrock, Bobby', 'name_formal' => null, 'date_started' => null, 'date_ended' => null]],
            AlternateNames::usedOn($person, '1990-01-01')
        );
    }

    public function testListsEveryName(): void
    {
        $this->assertSame(['McLaughlin, Ellen', 'Campbell, Ellen'], AlternateNames::allNames(self::ELLEN));
        $this->assertSame(['Davis, Will'], AlternateNames::allNames(['name' => 'Davis, Will']));
    }

    /**
     * A typo in the column must not stop matching: what can't be read is left out.
     */
    public function testSkipsWhatItCannotRead(): void
    {
        $this->assertSame([], AlternateNames::of(['name' => 'X, Y']));
        $this->assertSame([], AlternateNames::of(['alternate_names' => null]));
        $this->assertSame([], AlternateNames::of(['alternate_names' => 'Campbell, Ellen']));
        $this->assertSame([], AlternateNames::of(['alternate_names' => '{"name": "Campbell, Ellen"}']));
        $this->assertSame(
            [['name' => 'Brewer, Emily', 'name_formal' => null, 'date_started' => null, 'date_ended' => null]],
            AlternateNames::of(['alternate_names' => '[{"name": ""}, "Brewer", '
                . '{"name": "Campbell, Ellen", "date_ended": "April 2023"}, '
                . '{"name": "Campbell, Ellen", "date_started": "2023"}, {"name": "Brewer, Emily"}]'])
        );
    }
}
