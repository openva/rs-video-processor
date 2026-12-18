<?php

namespace RichmondSunlight\VideoProcessor\Tests\Analysis\Voice;

use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Analysis\Voice\Officials;

class OfficialsTest extends TestCase
{
    public function testKnowsOfficialsByTheirChyrons(): void
    {
        $this->assertSame(Officials::LIEUTENANT_GOVERNOR, Officials::idFor('LIEUTENANT GOVERNOR WINSOME SEARS'));
        $this->assertSame(Officials::DEPUTY_CLERK, Officials::idFor('Chief Deputy Clerk'));
        $this->assertSame(Officials::CLERK, Officials::idFor('Clerk of the Senate'));
        $this->assertNull(Officials::idFor('Senator Lucas'));
    }
}
