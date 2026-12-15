<?php

namespace RichmondSunlight\VideoProcessor\Tests\Resolution\FuzzyMatcher;

use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Resolution\FuzzyMatcher\BillNumberMatcher;

class BillNumberMatcherTest extends TestCase
{
    private BillNumberMatcher $matcher;

    protected function setUp(): void
    {
        $this->matcher = new BillNumberMatcher();
    }

    public function testParsesHouseBillStandardFormat(): void
    {
        $result = $this->matcher->parseBillNumber('HB1234');

        $this->assertSame('house', $result['chamber']);
        $this->assertSame('bill', $result['type']);
        $this->assertSame('1234', $result['number']);
    }

    public function testParsesSenateBillStandardFormat(): void
    {
        $result = $this->matcher->parseBillNumber('SB567');

        $this->assertSame('senate', $result['chamber']);
        $this->assertSame('bill', $result['type']);
        $this->assertSame('567', $result['number']);
    }

    public function testParsesHouseBillWithDots(): void
    {
        $result = $this->matcher->parseBillNumber('H.B. 1234');

        $this->assertSame('house', $result['chamber']);
        $this->assertSame('1234', $result['number']);
    }

    public function testParsesFullName(): void
    {
        $result = $this->matcher->parseBillNumber('House Bill 1234');

        $this->assertSame('house', $result['chamber']);
        $this->assertSame('bill', $result['type']);
        $this->assertSame('1234', $result['number']);
    }

    public function testParsesHouseJointResolution(): void
    {
        $result = $this->matcher->parseBillNumber('HJR42');

        $this->assertSame('house', $result['chamber']);
        $this->assertSame('joint_resolution', $result['type']);
        $this->assertSame('42', $result['number']);
    }

    public function testParsesSenateResolution(): void
    {
        $result = $this->matcher->parseBillNumber('SR99');

        $this->assertSame('senate', $result['chamber']);
        $this->assertSame('resolution', $result['type']);
        $this->assertSame('99', $result['number']);
    }

    public function testStripsLeadingZeros(): void
    {
        $result = $this->matcher->parseBillNumber('HB0123');

        $this->assertSame('123', $result['number']);
    }

    public function testHandlesZero(): void
    {
        $result = $this->matcher->parseBillNumber('HB0');

        $this->assertSame('0', $result['number']);
    }

    public function testReturnsNullForInvalidFormat(): void
    {
        $result = $this->matcher->parseBillNumber('XYZ123');

        $this->assertNull($result);
    }

    public function testReturnsNullForEmptyString(): void
    {
        $result = $this->matcher->parseBillNumber('');

        $this->assertNull($result);
    }

    public function testGeneratesNumberVariations(): void
    {
        $variations = $this->matcher->generateNumberVariations('101');

        // Should include variations like 181 (1→7), 10l (1→l), etc.
        $this->assertGreaterThan(0, count($variations));
        $this->assertContains('181', $variations); // 1→8 in first position
    }

    public function testVariationsAreConservative(): void
    {
        // Should only generate single-character substitutions
        $variations = $this->matcher->generateNumberVariations('123');

        // Check that we don't have multi-character substitutions
        foreach ($variations as $variant) {
            $this->assertSame(3, strlen($variant));
        }
    }

    public function testWritesNumbersAsTheBillsTableDoes(): void
    {
        $this->assertSame('hb1138', $this->matcher->databaseNumber('house', 'bill', '1138'));
        $this->assertSame('hj1138', $this->matcher->databaseNumber('house', 'joint_resolution', '1138'));
        $this->assertSame('hr12', $this->matcher->databaseNumber('house', 'resolution', '12'));
        $this->assertSame('sb142', $this->matcher->databaseNumber('senate', 'bill', '142'));
        $this->assertSame('sj3', $this->matcher->databaseNumber('senate', 'joint_resolution', '3'));
        $this->assertSame('sr142', $this->matcher->databaseNumber('senate', 'resolution', '142'));
    }

    public function testFormatsBillNumber(): void
    {
        $formatted = $this->matcher->formatBillNumber('house', 'bill', '1234');

        $this->assertSame('HB1234', $formatted);
    }

    public function testFormatsSenateBill(): void
    {
        $formatted = $this->matcher->formatBillNumber('senate', 'bill', '567');

        $this->assertSame('SB567', $formatted);
    }

    public function testFormatsJointResolution(): void
    {
        $formatted = $this->matcher->formatBillNumber('house', 'joint_resolution', '42');

        $this->assertSame('HJR42', $formatted);
    }

    public function testFormatsResolution(): void
    {
        $formatted = $this->matcher->formatBillNumber('senate', 'resolution', '99');

        $this->assertSame('SR99', $formatted);
    }

    public function testExtractsBillFromSentence(): void
    {
        $result = $this->matcher->parseBillNumber('The committee discussed HB1234 today.');

        $this->assertSame('1234', $result['number']);
        $this->assertSame('house', $result['chamber']);
    }

    public function testHandlesMultipleBillsInText(): void
    {
        // Should match first occurrence
        $result = $this->matcher->parseBillNumber('HB123 and SB456');

        $this->assertSame('house', $result['chamber']);
        $this->assertSame('123', $result['number']);
    }

    /**
     * @dataProvider correctlyReadNumbers
     */
    public function testLeavesACorrectlyReadNumberAlone(string $raw, string $chamber, string $type, string $number): void
    {
        // The prefix corrections once rewrote digits inside the number: "SB 131" became HB 1,
        // since "131" looked like "I3" (an OCR'd "HB") followed by a digit.
        $result = $this->matcher->parseBillNumber($raw);
        $this->assertSame([$chamber, $type, $number], [$result['chamber'], $result['type'], $result['number']]);
    }

    public static function correctlyReadNumbers(): array
    {
        // Each was parsed as another bill in production.
        return [
            ['SB 131', 'senate', 'bill', '131'],
            ['SB 1355', 'senate', 'bill', '1355'],
            ['HB 1301', 'house', 'bill', '1301'],
            ['HB 587', 'house', 'bill', '587'],
            ['HB 181', 'house', 'bill', '181'],
            ['SB 582', 'senate', 'bill', '582'],
            ['HB 189', 'house', 'bill', '189'],
            ['SB 1367', 'senate', 'bill', '1367'],
        ];
    }

    public function testDoesNotCorrectTextThatHasAPrefix(): void
    {
        // "SB 13 51" was read as HB 51: the "1 3 5" looked like an OCR'd "HB". With a prefix
        // already there, a correction can only make another bill of it.
        $this->assertNull($this->matcher->parseBillNumber('SB 13 51'));
    }

    public function testCorrectsOnlyThePrefix(): void
    {
        $result = $this->matcher->parseBillNumber('H8 131');
        $this->assertSame(['house', 'bill', '131'], [$result['chamber'], $result['type'], $result['number']]);
    }

    /**
     * @dataProvider prefixBeforeLookalikeDigits
     */
    public function testCorrectsThePrefixNotDigitsThatLookLikeOne(string $raw, string $chamber, string $number): void
    {
        // "S8 1311" (production, file 432) was read as HB 11: the "H3 → HB" correction, tried
        // first, rewrote the "131" inside the number. The prefix comes before the number.
        $result = $this->matcher->parseBillNumber($raw);
        $this->assertSame([$chamber, 'bill', $number], [$result['chamber'] ?? null, $result['type'] ?? null, $result['number'] ?? null]);
    }

    public static function prefixBeforeLookalikeDigits(): array
    {
        return [
            'S8 1311' => ['S8 1311', 'senate', '1311'],
            'S8 1811' => ['S8 1811', 'senate', '1811'],
            'SE 1311' => ['SE 1311', 'senate', '1311'],
            '58 1312' => ['58 1312', 'senate', '1312'],
            'H8 1311' => ['H8 1311', 'house', '1311'],
            // A prefix with a letter beats digits that look like one, even when they come first.
            'junk before H8' => ["1.131:\u{2014}\nH8 1600", 'house', '1600'],
        ];
    }

    public function testCorrectsPrefixOcrError_H8_to_HB(): void
    {
        // Real-world OCR error: "H8 2067" should match as "HB 2067"
        $result = $this->matcher->parseBillNumber('H8 2067');

        $this->assertNotNull($result);
        $this->assertSame('house', $result['chamber']);
        $this->assertSame('bill', $result['type']);
        $this->assertSame('2067', $result['number']);
    }

    public function testCorrectsPrefixOcrError_LH8_to_HB(): void
    {
        // Real-world OCR error: "L H8 2067" should match as "HB 2067"
        $result = $this->matcher->parseBillNumber('L H8 2067');

        $this->assertNotNull($result);
        $this->assertSame('house', $result['chamber']);
        $this->assertSame('bill', $result['type']);
        $this->assertSame('2067', $result['number']);
    }

    public function testCorrectsPrefixOcrError_1H8_to_HB(): void
    {
        // Real-world OCR error: "1 H8 2067" should match as "HB 2067"
        $result = $this->matcher->parseBillNumber('1 H8 2067');

        $this->assertNotNull($result);
        $this->assertSame('house', $result['chamber']);
        $this->assertSame('bill', $result['type']);
        $this->assertSame('2067', $result['number']);
    }

    public function testCorrectsPrefixOcrError_S8_to_SB(): void
    {
        // OCR error: "S8 456" should match as "SB 456"
        $result = $this->matcher->parseBillNumber('S8 456');

        $this->assertNotNull($result);
        $this->assertSame('senate', $result['chamber']);
        $this->assertSame('bill', $result['type']);
        $this->assertSame('456', $result['number']);
    }

    public function testCorrectsPrefixOcrError_1HB_to_HB(): void
    {
        // OCR error: "1HB 1234" should match as "HB 1234"
        $result = $this->matcher->parseBillNumber('1HB 1234');

        $this->assertNotNull($result);
        $this->assertSame('house', $result['chamber']);
        $this->assertSame('bill', $result['type']);
        $this->assertSame('1234', $result['number']);
    }

    public function testCorrectsPrefixOcrError_HJ8_to_HJR(): void
    {
        // OCR error: "HJ8 42" should match as "HJR 42"
        $result = $this->matcher->parseBillNumber('HJ8 42');

        $this->assertNotNull($result);
        $this->assertSame('house', $result['chamber']);
        $this->assertSame('joint_resolution', $result['type']);
        $this->assertSame('42', $result['number']);
    }
}
