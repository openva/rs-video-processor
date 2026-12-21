<?php

namespace RichmondSunlight\VideoProcessor\Tests\Scraper;

use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Scraper\SourceScrapes;
use RichmondSunlight\VideoProcessor\Scraper\VideoSourceScraperInterface;
use RichmondSunlight\VideoProcessor\Tests\Support\TestLogger;

class SourceScrapesTest extends TestCase
{
    /**
     * @param list<array<string,mixed>>|\Throwable $outcome
     */
    private function source(array|\Throwable $outcome): VideoSourceScraperInterface
    {
        return new class ($outcome) implements VideoSourceScraperInterface {
            public function __construct(private array|\Throwable $outcome)
            {
            }

            public function scrape(): array
            {
                if ($this->outcome instanceof \Throwable) {
                    throw $this->outcome;
                }
                return $this->outcome;
            }
        };
    }

    public function testEverySourcesRecordsAreGathered(): void
    {
        $logger = new TestLogger();

        $records = (new SourceScrapes($logger))->gather([
            'House' => $this->source([['content_id' => 1]]),
            'Senate' => $this->source([['clip_id' => 2], ['clip_id' => 3]]),
        ]);

        $this->assertSame([['content_id' => 1], ['clip_id' => 2], ['clip_id' => 3]], $records);
        $this->assertSame([], $logger->entries);
    }

    /** In December 2026 the House's site went away, and its 404 stopped Senate imports too. */
    public function testASourceThatFailsDoesNotStopTheOthers(): void
    {
        $logger = new TestLogger();

        $records = (new SourceScrapes($logger))->gather([
            'House' => $this->source(new \RuntimeException('404 Not Found')),
            'Senate' => $this->source([['clip_id' => 2]]),
        ]);

        $this->assertSame([['clip_id' => 2]], $records);
        $this->assertCount(1, $logger->entries);
        // Level 5 and above go to Slack.
        $this->assertSame(5, $logger->entries[0]['level']);
        $this->assertStringContainsString('House', $logger->entries[0]['message']);
        $this->assertStringContainsString('404 Not Found', $logger->entries[0]['message']);
    }

    /** A changed page can break parsing with an Error, not only an Exception. */
    public function testAnErrorIsContainedToo(): void
    {
        $records = (new SourceScrapes())->gather([
            'House' => $this->source(new \TypeError('null given')),
            'Senate' => $this->source([['clip_id' => 2]]),
        ]);

        $this->assertSame([['clip_id' => 2]], $records);
    }
}
