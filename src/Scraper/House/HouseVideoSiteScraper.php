<?php

namespace RichmondSunlight\VideoProcessor\Scraper\House;

use DateTimeImmutable;
use DateTimeInterface;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Log;
use RichmondSunlight\VideoProcessor\Scraper\Http\HttpClientInterface;
use RichmondSunlight\VideoProcessor\Scraper\VideoSourceScraperInterface;

/**
 * The House's video site, video.house.virginia.gov, which replaced Sliq in
 * December 2026. Its videos are on the House's YouTube channel, so they are
 * downloaded as the Senate's are (UploadManifest, scripts/fetch_youtube_uploads.sh).
 *
 * The listing (/videos, newest first, 20 to a page) gives each meeting's date,
 * title, length in whole minutes, category and room. Each meeting's page adds
 * when it started and ended, and its timeline: speakers and bills, at seconds
 * into the video. Pages made from about mid-2026 on mark each tag as a speaker
 * (data-tag-type); older ones list "chapters" of speakers, bills and headings
 * together.
 */
class HouseVideoSiteScraper implements VideoSourceScraperInterface
{
    public const SOURCE = 'house-youtube';
    private const DEFAULT_BASE = 'https://video.house.virginia.gov';

    /** A bill tag: "HB 746", "HJ 12", "SB1", "HJR 317" (HJ 317). */
    private const BILL = '/^[HS](B|JR?|R)\s*\d{1,4}$/i';

    /**
     * Timeline headings that are neither people nor bills ("Memorial Resolutions",
     * "HB 3rd Uncontested", "Morning Hour"), from 91 floor sessions of 2025 and
     * 2026. Headings without lowercase letters ("JOINT ASSEMBLY", "HPR25") are
     * caught by that, and a tag with a comma always names a person
     * ("HAC Analyst, Andrea Peeks"); see isHeading().
     */
    private const HEADING = '/\b(resolutions?|calendar|reading|prayer|pledge|announcements?|adjourn\w*|recess'
        . '|orders?|business|communications?|reports?|motions?|bills|roll\s+call|journal|introductions?'
        . '|uncontested|morning\s+hour|personal\s+privilege|joint\s+assembly|amendments?|recommendations?)\b/i';

    public function __construct(
        private HttpClientInterface $client,
        private ?Log $logger = null,
        private int $maxRecords = 50,
        private string $baseUrl = self::DEFAULT_BASE
    ) {
    }

    public function scrape(): array
    {
        echo "  Fetching House video listing...\n";
        $records = [];
        $tried = 0;
        $failures = [];

        for ($page = 1; $tried < $this->maxRecords; $page++) {
            $cards = $this->listing($page);
            if ($cards === []) {
                break;
            }
            foreach ($cards as $card) {
                if ($tried >= $this->maxRecords) {
                    break;
                }
                $tried++;
                echo "  [{$tried}] Processing: {$card['title']} ({$card['date']})\n";
                try {
                    $records[] = $this->record($card, $this->client->get($this->detailUrl($card['id'])));
                } catch (\Throwable $e) {
                    $failures[] = $card['id'] . ': ' . $e->getMessage();
                }
            }
        }

        if ($failures !== [] && $records === []) {
            throw new \RuntimeException('No House meeting page could be read. First failure: ' . $failures[0]);
        }
        if ($failures !== []) {
            $this->logger?->put(sprintf(
                'Skipped %d House meeting(s) whose page could not be read. First: %s',
                count($failures),
                $failures[0]
            ), 4);
        }
        $this->logger?->put(sprintf('House video site scraper gathered %d videos', count($records)), 3);

        return $records;
    }

    /**
     * The meetings on one page of the listing.
     *
     * @return list<array{id:string,title:string,date:string,minutes:?int,category:?string,room:?string}>
     */
    private function listing(int $page): array
    {
        $cards = self::cards($this->client->get($this->baseUrl . '/videos?page=' . $page));
        if ($cards === [] && $page === 1) {
            throw new \RuntimeException('The House video listing lists no meetings; has the site changed?');
        }

        return $cards;
    }

    /**
     * The meetings the site lists for one day, as the listing gives them.
     *
     * @return list<array{id:string,title:string,date:string,minutes:?int,category:?string,room:?string}>
     */
    public function meetingsOn(string $date): array
    {
        return self::cards($this->client->get($this->baseUrl . '/videos/search_tags?date=' . rawurlencode($date)));
    }

    /**
     * @return list<array{id:string,title:string,date:string,minutes:?int,category:?string,room:?string}>
     */
    private static function cards(string $html): array
    {
        $xpath = self::xpath($html);

        $cards = [];
        foreach ($xpath->query('//article[@data-bulk-move-video-id]') as $article) {
            $link = $xpath->query('.//h2//a[starts-with(@href, "/videos/")]', $article)->item(0);
            if (!$link instanceof DOMElement) {
                continue;
            }
            $id = substr($link->getAttribute('href'), strlen('/videos/'));
            if (!preg_match('/^[\w-]{11}$/', $id)) {
                continue; // not a YouTube video
            }
            $date = null;
            $minutes = null;
            foreach ($xpath->query('.//p', $article) as $p) {
                $text = self::text($p);
                if ($date === null && ($parsed = DateTimeImmutable::createFromFormat('!F j, Y', $text))) {
                    $date = $parsed->format('Y-m-d');
                } elseif ($minutes === null && preg_match('/^(\d+)\s+min$/', $text, $m)) {
                    $minutes = (int) $m[1];
                }
            }
            if ($date === null) {
                continue;
            }
            $category = $xpath->query('.//span[contains(@class, "uppercase")]', $article)->item(0);
            $room = $xpath->query('.//span[contains(@class, "video-room-badge")]', $article)->item(0);
            // The heading shortens floor sessions' titles ("Special Session 1"); the
            // card's label has the whole title ("June 29, 2026 - Special Session 1").
            $label = $xpath->query('.//a[@aria-label][@href="/videos/' . $id . '"]', $article)->item(0);
            $title = $label instanceof DOMElement ? trim($label->getAttribute('aria-label')) : '';
            $cards[] = [
                'id' => $id,
                'title' => $title !== '' ? $title : self::text($link),
                'date' => $date,
                'minutes' => $minutes,
                'category' => $category ? self::text($category) : null,
                'room' => $room ? self::text($room) : null,
            ];
        }

        return $cards;
    }

    private function detailUrl(string $id): string
    {
        return $this->baseUrl . '/videos/' . $id;
    }

    /**
     * @param array{id:string,title:string,date:string,minutes:?int,category:?string,room:?string} $card
     * @return array<string,mixed>
     */
    private function record(array $card, string $html): array
    {
        $xpath = self::xpath($html);
        if ($xpath->query('//*[@data-video-id]')->length === 0) {
            throw new \RuntimeException('not a meeting page');
        }

        $times = [];
        foreach ($xpath->query('//dl//dt') as $dt) {
            $dd = $dt->nextSibling;
            while ($dd !== null && !($dd instanceof DOMElement)) {
                $dd = $dd->nextSibling;
            }
            if ($dd instanceof DOMElement) {
                $times[strtolower(self::text($dt))] = self::text($dd);
            }
        }

        [$speakers, $agenda] = $this->timeline($xpath);

        $eventType = $this->eventType($card['title'], $card['category']);
        $youtube = 'https://www.youtube.com/watch?v=' . $card['id'];

        return [
            'source' => self::SOURCE,
            'chamber' => 'house',
            'youtube_id' => $card['id'],
            // How rs-machine and bin/pipeline.php tell records already seen.
            'video_id' => $card['id'],
            'title' => $card['title'],
            'description' => '',
            'committee_name' => $eventType === 'floor' ? null : $card['title'],
            'event_type' => $eventType,
            'category' => $card['category'],
            'location' => $card['room'],
            'meeting_date' => $card['date'],
            'actual_start' => self::at($card['date'], $times['actual start'] ?? null),
            'actual_end' => self::at($card['date'], $times['actual end'] ?? null),
            'duration_seconds' => $card['minutes'] !== null ? $card['minutes'] * 60 : null,
            'video_url' => $youtube,
            'youtube_url' => $youtube,
            'embed_url' => 'https://www.youtube.com/embed/' . $card['id'],
            'detail_url' => $this->detailUrl($card['id']),
            'speakers' => $speakers,
            'agenda' => $agenda,
            'scraped_at' => (new DateTimeImmutable('now'))->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * The meeting's tags, as speakers and bills, in the page's order.
     *
     * @return array{0: list<array{name:string,start_time:string}>, 1: list<array{text:string,start_time:string}>}
     */
    private function timeline(DOMXPath $xpath): array
    {
        $tags = [];
        // Newer pages: one element per tag, marked with its type.
        foreach ($xpath->query('//*[@data-tag-type]') as $tag) {
            $link = $xpath->query('.//a[@data-seconds]', $tag)->item(0);
            $name = $xpath->query('.//*[@data-live-tag-name]', $tag)->item(0);
            if ($link instanceof DOMElement && $name !== null) {
                $tags[] = [self::text($name), (int) $link->getAttribute('data-seconds'), $tag->getAttribute('data-tag-type')];
            }
        }
        // Older pages: chapters, whose first link is the tag's text; the second is its time.
        foreach ($xpath->query('//*[starts-with(@id, "vote-preview-chapter-")]') as $chapter) {
            $link = $xpath->query('.//a[@data-seconds]', $chapter)->item(0);
            if ($link instanceof DOMElement) {
                $tags[] = [self::text($link), (int) $link->getAttribute('data-seconds'), null];
            }
        }

        $speakers = [];
        $agenda = [];
        foreach ($tags as [$text, $seconds, $type]) {
            if ($text === '') {
                continue;
            }
            $time = gmdate('H:i:s', $seconds);
            // Headings ("Memorial Resolutions") go in the agenda with the bills:
            // they end the bill before them (AgendaExtractor).
            if (preg_match(self::BILL, $text) || ($type === null && self::isHeading($text))) {
                $agenda[] = ['text' => $text, 'start_time' => $time];
            } elseif ($type === 'speaker' || $type === null) {
                $speakers[] = ['name' => $text, 'start_time' => $time];
            }
        }

        return [$speakers, $agenda];
    }

    /** Whether an untyped timeline tag is a heading rather than a person. */
    private static function isHeading(string $text): bool
    {
        if (str_contains($text, ',')) {
            return false;
        }
        return preg_match(self::HEADING, $text) === 1 || preg_match('/\p{Ll}/u', $text) !== 1;
    }

    private function eventType(string $title, ?string $category): string
    {
        if (stripos($title, 'subcommittee') !== false) {
            return 'subcommittee';
        }
        if (
            ($category !== null && stripos($category, 'floor') !== false)
            || preg_match('/\b(House|Floor|Regular|Special|Veto|Reconvened)\s+Session\b/i', $title)
        ) {
            return 'floor';
        }

        return 'committee';
    }

    /** "2026-12-17T09:16:00" from the date and "9:16 AM", local time as the site gives it. */
    private static function at(string $date, ?string $time): ?string
    {
        if ($time === null) {
            return null;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d g:i A', $date . ' ' . strtoupper($time));

        return $parsed ? $parsed->format('Y-m-d\TH:i:s') : null;
    }

    private static function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private static function text(\DOMNode $node): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $node->textContent));
    }
}
