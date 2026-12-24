<?php

namespace RichmondSunlight\VideoProcessor\Resolution;

use PDO;
use RichmondSunlight\VideoProcessor\Resolution\FuzzyMatcher\NameMatcher;

/**
 * Resolves legislator names from raw text to people.id.
 *
 * Candidates are the people in office on the video's date. They were once the members of the
 * session containing it, so a video between sessions (every reconvened session and interim
 * meeting) matched no one, and someone whose term ended as a session began stayed a candidate
 * all session. Text that is plainly not a name ("Public Testimony") is never matched.
 */
class LegislatorResolver
{
    private NameMatcher $nameMatcher;
    private ContextAnalyzer $contextAnalyzer;

    /** @var array<string, array<int, array<string, mixed>>> Cached legislators by date */
    private array $legislatorCache = [];

    public function __construct(
        private PDO $pdo,
        ?NameMatcher $nameMatcher = null,
        ?ContextAnalyzer $contextAnalyzer = null
    ) {
        $this->nameMatcher = $nameMatcher ?? new NameMatcher();
        $this->contextAnalyzer = $contextAnalyzer ?? new ContextAnalyzer($pdo);
    }

    /**
     * Resolve a legislator name to a person ID.
     *
     * @param string $rawText Raw OCR text
     * @param array<string, mixed> $context Context including date (the video's, YYYY-MM-DD), file_id, screenshot
     * @param float $confidenceThreshold Minimum confidence score (0-100) required to match
     * @return array{id: int, name: string, confidence: float}|null Match result or null
     */
    public function resolve(string $rawText, array $context, float $confidenceThreshold = 75.0): ?array
    {
        // Extract clean name
        $extracted = $this->nameMatcher->extractLegislatorName($rawText);

        if (empty($extracted['cleaned'])) {
            return null;
        }

        // Get candidates
        if (NonNameText::matches($rawText)) {
            return null;
        }

        $date = $context['date'] ?? null;
        if ($date === null || $date === '') {
            return null;
        }

        $candidates = $this->loadLegislatorCandidates(substr((string) $date, 0, 10));

        if (empty($candidates)) {
            return null;
        }

        // Get temporal context
        $temporalContext = [];
        if (isset($context['file_id']) && isset($context['screenshot'])) {
            // Only the speakers around it: bills' linked_ids are bills, not people.
            $temporalContext = array_values(array_filter(
                $this->contextAnalyzer->getTemporalContext(
                    $context['file_id'],
                    $context['screenshot'],
                    5 // ±5 seconds
                ),
                fn($record) => ($record['type'] ?? null) === 'legislator'
            ));
        }

        // Get meeting context (speaker list)
        $meetingContext = $this->contextAnalyzer->extractMeetingContext($context);

        // Score all candidates
        $scored = [];
        foreach ($candidates as $legislator) {
            $score = $this->nameMatcher->calculateNameScore(
                $extracted['cleaned'],
                $legislator['name'],
                $extracted['tokens']
            );

            // Also try formal name, and any other name they went by then.
            $otherNames = [$legislator['name_formal'] ?? null];
            foreach (AlternateNames::usedOn($legislator, substr((string) $date, 0, 10)) as $alternate) {
                $otherNames[] = $alternate['name'];
                $otherNames[] = $alternate['name_formal'];
            }
            foreach (array_filter($otherNames) as $otherName) {
                $score = max($score, $this->nameMatcher->calculateNameScore(
                    $extracted['cleaned'],
                    $otherName,
                    $extracted['tokens']
                ));
            }

            // Context boosting
            if (!empty($temporalContext)) {
                $occurrences = $this->contextAnalyzer->countOccurrences($legislator['id'], $temporalContext);
                if ($occurrences > 0) {
                    // 5% boost per occurrence, up to 20%
                    $boost = min(0.20, $occurrences * 0.05);
                    $score = $score * (1.0 + $boost);
                }
            }

            // Speaker list boost
            if ($this->contextAnalyzer->inSpeakerList($legislator['id'], $meetingContext['speaker_ids'])) {
                $score *= 1.10; // 10% boost
            }

            // Party/district validation bonus
            if ($extracted['party'] && isset($legislator['party'])) {
                if (strtoupper($extracted['party']) === strtoupper($legislator['party'])) {
                    $score *= 1.05; // 5% boost for matching party
                }
            }

            $scored[] = [
                'id' => $legislator['id'],
                'name' => $legislator['name'],
                'confidence' => min($score, 100.0),
            ];
        }

        // Sort by confidence descending
        usort($scored, fn($a, $b) => $b['confidence'] <=> $a['confidence']);

        // Return best match if above threshold, unless someone else matches as well: a wrong
        // legislator is worse than none.
        if (!empty($scored) && $scored[0]['confidence'] >= $confidenceThreshold) {
            if (isset($scored[1]) && $scored[1]['confidence'] === $scored[0]['confidence']) {
                return null;
            }
            return $scored[0];
        }

        // Fallback: Use temporal consensus
        if (!empty($temporalContext)) {
            $consensusId = $this->contextAnalyzer->findConsensusMatch($temporalContext, 3);
            if ($consensusId !== null) {
                // Find this legislator in our candidates
                foreach ($candidates as $legislator) {
                    if ($legislator['id'] == $consensusId) {
                        return [
                            'id' => $legislator['id'],
                            'name' => $legislator['name'],
                            'confidence' => 70.0, // Lower confidence, but consensus-based
                        ];
                    }
                }
            }
        }

        return null;
    }

    /**
     * Load the legislators in office on a date. p.*, not the columns by name: people.alternate_names
     * may not be there yet.
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadLegislatorCandidates(string $date): array
    {
        if (isset($this->legislatorCache[$date])) {
            return $this->legislatorCache[$date];
        }

        $stmt = $this->pdo->prepare('
            SELECT DISTINCT
                p.*,
                t.party,
                t.district_id AS district
            FROM people p
            INNER JOIN terms t ON p.id = t.person_id
                AND t.date_started <= :started
                AND (t.date_ended IS NULL OR t.date_ended >= :ended)
        ');

        $stmt->execute([':started' => $date, ':ended' => $date]);
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->legislatorCache[$date] = $results;

        return $results;
    }
}
