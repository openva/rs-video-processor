<?php

namespace RichmondSunlight\VideoProcessor\Scraper;

use Log;

/**
 * Scrapes each source of video, so that one failing doesn't stop the others.
 *
 * In December 2026 the House's site went away, and because it was scraped first, its 404
 * also stopped Senate videos from being imported.
 */
class SourceScrapes
{
    public function __construct(private ?Log $logger = null)
    {
    }

    /**
     * @param array<string,VideoSourceScraperInterface> $scrapers by the name to report failures under
     * @return list<array<string,mixed>> the records of every source that could be scraped
     */
    public function gather(array $scrapers): array
    {
        $records = [];
        foreach ($scrapers as $name => $scraper) {
            try {
                $records[] = $scraper->scrape();
            } catch (\Throwable $e) {
                $this->logger?->put(
                    sprintf('Could not scrape %s videos, continuing without them: %s', $name, $e->getMessage()),
                    5
                );
            }
        }

        return array_merge(...$records);
    }
}
