<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Voice;

/**
 * Turns an audio file into a voice-window file's bytes (see VoiceWindows).
 */
interface VoiceWindowComputer
{
    public function compute(string $audioPath): string;
}
