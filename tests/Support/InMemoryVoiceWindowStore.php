<?php

namespace RichmondSunlight\VideoProcessor\Tests\Support;

use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceWindowStorage;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceWindows;

class InMemoryVoiceWindowStore implements VoiceWindowStorage
{
    /** @var array<int,string> */
    public array $files = [];

    public function get(int $fileId): ?VoiceWindows
    {
        return isset($this->files[$fileId]) ? VoiceWindows::fromBytes($this->files[$fileId]) : null;
    }

    public function put(int $fileId, string $bytes): void
    {
        $this->files[$fileId] = $bytes;
    }

    public function fileIds(): array
    {
        $ids = array_keys($this->files);
        sort($ids);

        return $ids;
    }
}
