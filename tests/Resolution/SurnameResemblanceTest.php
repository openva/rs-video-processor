<?php

namespace RichmondSunlight\VideoProcessor\Tests\Resolution;

use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Resolution\SurnameResemblance;

/**
 * Whether text could name someone at all: a word resembling their surname, misread or not.
 */
class SurnameResemblanceTest extends TestCase
{
    public function testAcceptsTheSurname(): void
    {
        $this->assertTrue(SurnameResemblance::names('WILLIAMS GRAVES', 'Graves, Angelia Williams'));
        $this->assertTrue(SurnameResemblance::names('Delegate Cole', 'Cole, Josh'));
    }

    public function testAcceptsAnOcrMisreading(): void
    {
        $this->assertTrue(SurnameResemblance::names('Senator McD0ugIe (R) Hanover', 'McDougle, Ryan'));
        $this->assertTrue(SurnameResemblance::names('Senator Ncrment (R) James City', 'Norment, Tommy'));
        $this->assertTrue(SurnameResemblance::names('Del. Eileen Fi||er-Corn Fairfax', 'Filler-Corn, Eileen'));
    }

    public function testAcceptsWordsRunTogetherAtAPeriod(): void
    {
        $this->assertTrue(SurnameResemblance::names('CHRISTOPHERT.HEAD', 'Head, Christopher'));
    }

    public function testAcceptsAnAlternateSurname(): void
    {
        $jordan = [
            'name' => 'Jordan, Emily',
            'alternate_names' => '[{"name": "Brewer, Emily", "date_ended": "2023-04-12"}]',
        ];
        $this->assertTrue(SurnameResemblance::namesPerson('Del. Emily M. Brewer', $jordan));
        $this->assertTrue(SurnameResemblance::namesPerson('Senator Jordan', $jordan));
        $this->assertFalse(SurnameResemblance::namesPerson('Paules', $jordan));
        // Without the column, only the name.
        $this->assertFalse(SurnameResemblance::namesPerson('Del. Emily M. Brewer', ['name' => 'Jordan, Emily']));
    }

    public function testRefusesSomeoneElsesName(): void
    {
        $this->assertFalse(SurnameResemblance::names('Paules', 'Williams, Wren'));
        $this->assertFalse(SurnameResemblance::names('Hatcher', 'Watts, Vivian'));
        $this->assertFalse(SurnameResemblance::names('Senator Mcwaters (R) Virginia Beach', 'Wagner, Frank'));
    }
}
