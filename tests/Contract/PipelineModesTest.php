<?php

namespace RichmondSunlight\VideoProcessor\Tests\Contract;

use PHPUnit\Framework\TestCase;

/**
 * The pipeline has two modes: deploy/run-pipeline.sh's own sequential pass, and
 * bin/pipeline_parallel.sh, which production runs (--drain). A stage added to
 * only one is counted as pending work but never done, as happened to the voice
 * stage in December 2026.
 */
final class PipelineModesTest extends TestCase
{
    /** Scripts that belong to one mode on purpose. */
    private const DRAIN_ONLY = ['repair_archive_urls.php'];

    public function testBothModesRunTheSameScripts(): void
    {
        $sequential = array_unique($this->scripts('deploy/run-pipeline.sh'));
        $drain = array_diff(array_unique($this->scripts('bin/pipeline_parallel.sh')), self::DRAIN_ONLY);

        $this->assertNotEmpty($sequential);
        $this->assertEqualsCanonicalizing($sequential, $drain);
    }

    public function testBothModesRunTheVoiceStepsInTheSameOrder(): void
    {
        $expected = ['detect_voices.php', 'build_voiceprints.php', 'detect_voices.php --rematch'];

        foreach (['deploy/run-pipeline.sh', 'bin/pipeline_parallel.sh'] as $file) {
            $voice = array_values(array_filter(
                $this->scripts($file),
                static fn(string $script): bool => str_contains($script, 'voice')
            ));
            $this->assertSame($expected, $voice, $file);
        }
    }

    /** @return list<string> the PHP scripts a shell script runs, in order, comments aside */
    private function scripts(string $file): array
    {
        $shell = (string) file_get_contents(__DIR__ . '/../../' . $file);
        $code = (string) preg_replace('/^\s*#.*$/m', '', $shell);
        preg_match_all('~php (?:bin/|"\$SCRIPT_DIR/)([a-z_]+\.php)"?( --rematch)?~', $code, $matches, PREG_SET_ORDER);

        return array_map(static fn(array $m): string => $m[1] . ($m[2] ?? ''), $matches);
    }
}
