<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Voice;

use InvalidArgumentException;

/**
 * One video's voice numbers, as bin/voice_windows.py writes them: whether each
 * second is speech, and the voice numbers (unit vectors) of each 3-second
 * window that is mostly speech, with the second it starts on.
 */
final class VoiceWindows
{
    public const MAGIC = "RSVW1\n";

    /**
     * @param string $speech one byte per second, "\1" for speech, "\0" otherwise
     * @param list<float> $starts
     * @param list<list<float>> $vectors
     */
    public function __construct(
        public readonly string $speech,
        public readonly array $starts,
        public readonly array $vectors
    ) {
    }

    public static function fromBytes(string $bytes): self
    {
        $magic = strlen(self::MAGIC);
        if (strlen($bytes) < $magic + 4 || substr($bytes, 0, $magic) !== self::MAGIC) {
            throw new InvalidArgumentException('Not a voice-window file.');
        }
        $length = unpack('V', substr($bytes, $magic, 4))[1];
        $header = json_decode(substr($bytes, $magic + 4, $length), true);
        if (!is_array($header) || !isset($header['seconds'], $header['count'], $header['dims'])) {
            throw new InvalidArgumentException('Voice-window file has no readable header.');
        }
        $seconds = (int) $header['seconds'];
        $count = (int) $header['count'];
        $dims = (int) $header['dims'];
        $at = $magic + 4 + $length;
        if (strlen($bytes) !== $at + $seconds + 4 * $count + 4 * $count * $dims) {
            throw new InvalidArgumentException('Voice-window file is the wrong length.');
        }
        $speech = substr($bytes, $at, $seconds);
        $at += $seconds;
        $starts = $count ? array_values(unpack('g*', substr($bytes, $at, 4 * $count))) : [];
        $at += 4 * $count;
        $vectors = [];
        for ($i = 0; $i < $count; $i++) {
            $vectors[] = array_values(unpack('g*', substr($bytes, $at + 4 * $dims * $i, 4 * $dims)));
        }

        return new self($speech, $starts, $vectors);
    }

    public function toBytes(): string
    {
        $dims = $this->vectors ? count($this->vectors[0]) : 192;
        $header = json_encode([
            'dims' => $dims, 'window' => VoiceMatcher::WINDOW, 'hop' => 1,
            'count' => count($this->starts), 'seconds' => strlen($this->speech),
        ]);
        $out = self::MAGIC . pack('V', strlen($header)) . $header . $this->speech;
        $out .= $this->starts ? pack('g*', ...$this->starts) : '';
        foreach ($this->vectors as $v) {
            $out .= pack('g*', ...$v);
        }

        return $out;
    }

    public function seconds(): int
    {
        return strlen($this->speech);
    }
}
