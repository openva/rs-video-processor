<?php

namespace RichmondSunlight\VideoProcessor\Tests\Resolution;

use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Resolution\NonNameText;

class NonNameTextTest extends TestCase
{
    /**
     * @dataProvider notNames
     */
    public function testRecognizesTextThatIsNotAName(string $text): void
    {
        $this->assertTrue(NonNameText::matches($text));
    }

    public static function notNames(): array
    {
        // All of these were linked to legislators in production.
        return [
            ['Public Testimony'],
            ['HAC Analyst'],
            ['Staff Attorney'],
            ['G. Paul Nardo Clerk of the House of Delegates'],
            ['G. Paul Nardo Clerk 0! the House of Dele'],
            ['KIMBERLY POPE ADAMS CHAIR'],
            ['TYLER WILLIAMS STAFF'],
            ['Judicial Candidate'],
        ];
    }

    /**
     * @dataProvider names
     */
    public function testAcceptsNames(string $text): void
    {
        $this->assertFalse(NonNameText::matches($text));
    }

    public static function names(): array
    {
        return [
            ['Scott A. Surovell'],
            ['Delegate Davis'],
            // Places on older plates hold the words as parts of others.
            ['Senator Stuart (R) Stafford'],
            ['Del. L. Mark Dudenhefer Stafford (R-2)'],
            ['MCQUINN'],
            // A title before the name is the name plate's, not a caption.
            ['Chair Surovell'],
            ['Vice Chair Deeds'],
        ];
    }
}
