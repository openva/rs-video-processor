<?php

namespace RichmondSunlight\VideoProcessor\Resolution;

use RichmondSunlight\VideoProcessor\Resolution\FuzzyMatcher\BillNumberMatcher;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Text that recurs where a speaker's name plate or a bill number appears on
 * screen, but is neither: config/chyron_ignore.yaml. NonNameText applies the
 * speaker list; ignoresBill() is for bill text.
 */
final class ChyronIgnoreList
{
    private static ?self $default = null;

    private ?BillNumberMatcher $billMatcher = null;

    /**
     * @param string[] $speakers
     * @param string[] $bills
     */
    private function __construct(private string $speakerPattern, private string $billPattern)
    {
    }

    public static function default(): self
    {
        return self::$default ??= self::fromFile(__DIR__ . '/../../config/chyron_ignore.yaml');
    }

    public static function fromFile(string $path): self
    {
        if (!is_readable($path)) {
            throw new RuntimeException('Cannot read the chyron ignore list at ' . $path);
        }
        $config = Yaml::parseFile($path);
        $list = static fn(string $key): array => array_values(array_filter(
            array_map('strval', (array) ($config[$key] ?? [])),
            static fn(string $entry) => self::normalize($entry) !== ''
        ));

        return new self(self::pattern($list('speakers')), self::pattern($list('bills')));
    }

    public function ignoresSpeaker(string $text): bool
    {
        return $this->speakerPattern !== '' && preg_match($this->speakerPattern, self::normalize($text)) === 1;
    }

    /** A calendar heading or the like; never text that reads as a bill number. */
    public function ignoresBill(string $text): bool
    {
        if ($this->billPattern === '' || preg_match($this->billPattern, self::normalize($text)) !== 1) {
            return false;
        }
        $this->billMatcher ??= new BillNumberMatcher();
        return $this->billMatcher->parseBillNumber($text) === null;
    }

    /** Capitals, with anything but letters, digits and apostrophes read as a space. */
    private static function normalize(string $text): string
    {
        $text = strtoupper(str_replace("'", '', $text));
        return trim((string) preg_replace('/[^A-Z0-9]+/', ' ', $text));
    }

    /**
     * Whole words, with the spaces between an entry's words optional.
     *
     * @param string[] $entries
     */
    private static function pattern(array $entries): string
    {
        if ($entries === []) {
            return '';
        }
        $alternatives = array_map(
            static fn(string $entry) => implode(' ?', array_map(
                static fn(string $word) => preg_quote($word, '/'),
                explode(' ', self::normalize($entry))
            )),
            $entries
        );
        usort($alternatives, static fn($a, $b) => strlen($b) - strlen($a));

        return '/\b(?:' . implode('|', $alternatives) . ')\b/';
    }
}
