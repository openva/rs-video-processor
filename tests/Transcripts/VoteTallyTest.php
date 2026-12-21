<?php

namespace RichmondSunlight\VideoProcessor\Tests\Transcripts;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Transcripts\VoteTally;

/**
 * Lines are from production transcripts (December 2026).
 */
class VoteTallyTest extends TestCase
{
    /**
     * @return array<string,array{string,string}>
     */
    public static function misheard(): array
    {
        return [
            'eyes and knows' => ['Eyes 10 knows five', 'Ayes 10, nos 5'],
            'with a period' => [
                'Eyes. 39 knows zero Senate adopts the Conference committee',
                'Ayes 39, nos 0 Senate adopts the Conference committee',
            ],
            'as and noes' => [
                'Unknown: As 12 noes, three. Thank you. Senator Lucas.',
                'Unknown: Ayes 12, nos 3. Thank you. Senator Lucas.',
            ],
            'nose' => ['the eyes 95. Nose two', 'the ayes 95, nos 2'],
            'I and knows' => ['name. I five knows nine one', 'name. Ayes 5, nos 9 one'],
            "as and no's" => [
                "clerk will close the roll. >> As 40 no's zero. Ayes 40.",
                'clerk will close the roll. >> Ayes 40, nos 0. Ayes 40.',
            ],
            "aye's and no's" => ["Aye's 40, no's 0.", 'Ayes 40, nos 0.'],
            "i's" => ["I's 18 no's 19. Rule 36", 'Ayes 18, nos 19. Rule 36'],
            'capitals' => ['EYES 40, NOS 0.', 'AYES 40, NOS 0.'],
            'capital I' => ['I 30 NOS 10 the bill passes', 'AYES 30, NOS 10 the bill passes'],
            'was' => ['role. Was 20 knows 18.', 'role. Ayes 20, nos 18.'],
            'us' => ['The clerk will close the roll. US 29 noes 11.', 'The clerk will close the roll. Ayes 29, nos 11.'],
            'uh' => ['clerk close the role uh 31 knows nine', 'clerk close the role ayes 31, nos 9'],
            'two-word number' => ['eyes twenty-one knows nineteen', 'ayes 21, nos 19'],
            'two numbers in words' => ['Eyes thirty eight, knows two', 'Ayes 38, nos 2'],
            'curly apostrophe' => ['Aye’s 40, no’s 0.', 'Ayes 40, nos 0.'],
            'two tallies' => ['Eyes 39 knows zero. Eyes 40 knows zero.', 'Ayes 39, nos 0. Ayes 40, nos 0.'],
            'I was' => ['the role. I was 35 nose 4 35', 'the role. Ayes 35, nos 4 35'],
            'I mid-sentence' => ['role I 21 knows 19 I 21 knows 19', 'role ayes 21, nos 19 ayes 21, nos 19'],
            'I after a sentence' => ['roll. I 21 knows 19', 'roll. Ayes 21, nos 19'],
            'ayes with a misheard nos' => ['Clerk: AYES 35, KNOWS FOUR.', 'Clerk: AYES 35, NOS 4.'],
        ];
    }

    #[DataProvider('misheard')]
    public function testFixesAMisheardTally(string $text, string $fixed): void
    {
        $this->assertSame($fixed, VoteTally::fix($text));
    }

    /**
     * @return array<string,array{string}>
     */
    public static function leftAlone(): array
    {
        return [
            'already right' => ['AYES 91, NOS 7.'],
            'noes is a spelling' => ['AYES 90, NOES, 3.'],
            'numbers in words' => ['AYES 97, NOS ONE, THE BILL'],
            'yeas and nays' => ['>> yeas, 11. Nays, 0. >> Chairman: senator'],
            'was with nays' => ['the vote was 20 nays 18'],
            'garbled numbers' => ['noes 3562 noes 35.'],
            'four digits' => ['Eyes 8710 knows 3'],
            'only the nos half' => ['Nose two'],
            'no ayes word' => ['the role. 28 knows 10'],
            'ordinary eyes' => ['keep your eyes on the road'],
            'knows as a verb' => ['he knows 5 people'],
            'inside a word' => ['Thomas 12 knows 3'],
        ];
    }

    #[DataProvider('leftAlone')]
    public function testLeavesOtherTextAlone(string $text): void
    {
        $this->assertSame($text, VoteTally::fix($text));
    }
}
