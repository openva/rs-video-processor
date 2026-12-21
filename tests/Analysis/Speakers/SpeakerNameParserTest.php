<?php

namespace RichmondSunlight\VideoProcessor\Tests\Analysis\Speakers;

use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Analysis\Speakers\SpeakerNameParser;

class SpeakerNameParserTest extends TestCase
{
    public function testReadsAChyron(): void
    {
        $parser = new SpeakerNameParser();
        $this->assertSame('JEREMY S. MCPIKE', $parser->parse("Senator JEREMY S. MCPIKE\n"));
        $this->assertSame('JENNIFER D. CARROLL FOY', $parser->parse('JENNIFER D. CARROLL FOY'));
    }

    /**
     * The House committee chyron is read with a little of the room beside it,
     * and the speaker icon before it, which Tesseract reads as a stray letter.
     * Read from the House's 2026 committee videos on YouTube.
     */
    public function testDropsAStrayLetterBesideTheName(): void
    {
        $parser = new SpeakerNameParser();
        $this->assertSame('Anthony', $parser->parse('Delegate Anthony i'));
        $this->assertSame("O'Quinn", $parser->parse("Delegate O'Quinn y"));
        $this->assertSame('Henson', $parser->parse('d Delegate Henson'));
        $this->assertSame('Cole. J.G.', $parser->parse('Delegate Cole. J.G.'));
        $this->assertSame('JENNIFER D. CARROLL FOY', $parser->parse('JENNIFER D. CARROLL FOY'));
    }

    /**
     * When a meeting shows a presentation, the speaker crop takes in a line of
     * the slide. This one, from file #17448 (2025-01-15, frame 940), was stored
     * as a speaker's name and was too long for video_index.raw_text.
     */
    public function testALineOfSlideTextIsNotAName(): void
    {
        $this->assertNull((new SpeakerNameParser())->parse(
            'blishing an External Affairs & Policy Division in the VGC to recommend gaming policy decisions to legislators'
        ));
    }
}
