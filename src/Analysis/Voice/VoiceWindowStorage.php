<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Voice;

/**
 * Where each video's voice numbers are kept, so voiceprints can be rebuilt and
 * videos matched again without their audio.
 */
interface VoiceWindowStorage
{
    public function get(int $fileId): ?VoiceWindows;

    public function put(int $fileId, string $bytes): void;

    /** @return list<int> */
    public function fileIds(): array;
}
