<?php

namespace RichmondSunlight\VideoProcessor\Tests\Analysis\Voice;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceWindows;

class VoiceWindowsTest extends TestCase
{
    public function testReadsTheFileThePythonWrites(): void
    {
        $w = VoiceWindows::fromBytes((string) file_get_contents(__DIR__ . '/../../fixtures/voice/two-windows.bin'));
        $this->assertSame("\1\1\0\1", $w->speech);
        $this->assertSame([0.0, 1.0], $w->starts);
        $this->assertCount(2, $w->vectors);
        $this->assertCount(192, $w->vectors[0]);
        $this->assertSame(1.0, $w->vectors[0][0]);
        $this->assertSame(1.0, $w->vectors[1][1]);
        $this->assertSame(4, $w->seconds());
    }

    public function testRoundTrip(): void
    {
        $w = new VoiceWindows("\0\1\1", [0.0], [array_fill(0, 192, 0.5)]);
        $back = VoiceWindows::fromBytes($w->toBytes());
        $this->assertSame($w->speech, $back->speech);
        $this->assertSame($w->starts, $back->starts);
        $this->assertSame($w->vectors, $back->vectors);
    }

    public function testRejectsAnotherFile(): void
    {
        $this->expectException(InvalidArgumentException::class);
        VoiceWindows::fromBytes('nope');
    }

    public function testRejectsAShortFile(): void
    {
        $bytes = (new VoiceWindows("\1\1\1", [0.0], [array_fill(0, 192, 0.5)]))->toBytes();
        $this->expectException(InvalidArgumentException::class);
        VoiceWindows::fromBytes(substr($bytes, 0, -10));
    }
}
