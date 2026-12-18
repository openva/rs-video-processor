<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Voice;

use RuntimeException;

/**
 * Runs bin/voice_windows.py, the stage's only Python: SpeechBrain's ECAPA model
 * and Silero VAD, on the CPU.
 */
final class PythonVoiceWindowComputer implements VoiceWindowComputer
{
    public function __construct(
        private string $script = __DIR__ . '/../../../bin/voice_windows.py',
        private string $python = 'python3'
    ) {
    }

    public function compute(string $audioPath): string
    {
        $out = tempnam(sys_get_temp_dir(), 'voice_') . '.bin';
        $errors = tempnam(sys_get_temp_dir(), 'voice_err_');
        try {
            $cmd = sprintf(
                '%s %s %s %s 2>%s',
                escapeshellarg($this->python),
                escapeshellarg($this->script),
                escapeshellarg($audioPath),
                escapeshellarg($out),
                escapeshellarg($errors)
            );
            exec($cmd, $output, $status);
            if ($status !== 0 || !is_file($out)) {
                $reason = trim((string) @file_get_contents($errors));
                throw new RuntimeException('Could not compute voice windows: ' . ($reason !== '' ? substr($reason, -1000) : "exit {$status}"));
            }

            return (string) file_get_contents($out);
        } finally {
            @unlink($out);
            @unlink($errors);
        }
    }
}
