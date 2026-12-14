<?php

namespace RichmondSunlight\VideoProcessor\Resolution;

use PDO;
use RichmondSunlight\VideoProcessor\Resolution\FuzzyMatcher\BillNumberMatcher;

/**
 * Resolves bill numbers from raw text to bills.id.
 * Uses strict validation to prevent false matches (wrong bill is worse than no match).
 *
 * Which bills a video can show depends on its date, not on one session (see SessionCalendar),
 * and a bill's number includes its type: HB 1138 is not HJ 1138.
 */
class BillResolver
{
    private BillNumberMatcher $billMatcher;
    private ContextAnalyzer $contextAnalyzer;

    private SessionCalendar $calendar;

    public function __construct(
        private PDO $pdo,
        ?BillNumberMatcher $billMatcher = null,
        ?ContextAnalyzer $contextAnalyzer = null,
        ?SessionCalendar $calendar = null
    ) {
        $this->billMatcher = $billMatcher ?? new BillNumberMatcher();
        $this->contextAnalyzer = $contextAnalyzer ?? new ContextAnalyzer($pdo);
        $this->calendar = $calendar ?? new SessionCalendar($pdo);
    }

    /**
     * Resolve a bill number to a bills.id.
     *
     * @param string $rawText Raw OCR text
     * @param array<string, mixed> $context Context including date (the video's, YYYY-MM-DD), file_id, screenshot
     * @param float $confidenceThreshold Minimum confidence score (0-100) required to match
     * @return array{id: int, number: string, confidence: float}|null Match result or null
     */
    public function resolve(string $rawText, array $context, float $confidenceThreshold = 90.0): ?array
    {
        // Parse bill number
        $parsed = $this->billMatcher->parseBillNumber($rawText);

        if (!$parsed) {
            return null;
        }

        $date = $context['date'] ?? null;
        if ($date === null || $date === '') {
            return null;
        }
        $date = substr((string) $date, 0, 10);

        // Get temporal context
        $temporalContext = [];
        if (isset($context['file_id']) && isset($context['screenshot'])) {
            $temporalContext = $this->contextAnalyzer->getTemporalContext(
                $context['file_id'],
                $context['screenshot'],
                10 // ±10 seconds for bills (longer window)
            );
        }

        // Get meeting context (agenda)
        $meetingContext = $this->contextAnalyzer->extractMeetingContext($context);

        // Try exact match first
        $exactId = $this->findBill($date, $parsed, $parsed['number']);

        if ($exactId !== null) {
            $confidence = 100.0;

            // Validate against context for confidence boosting
            $inAgenda = $this->contextAnalyzer->inAgenda((int)$parsed['number'], $meetingContext['agenda_bills']);
            $inAdjacentFrames = !empty($temporalContext) &&
                $this->contextAnalyzer->inAdjacentFrames($exactId, $temporalContext);

            // Confidence levels based on validation
            if ($inAgenda) {
                $confidence = 100.0;
            } elseif ($inAdjacentFrames) {
                $confidence = 95.0;
            } else {
                // Exact bill number match should still be accepted with high confidence
                // Bill numbers are unique per session, so an exact match is reliable
                $confidence = 92.0;
            }

            if ($confidence >= $confidenceThreshold) {
                return [
                    'id' => $exactId,
                    'number' => $this->billMatcher->formatBillNumber(
                        $parsed['chamber'],
                        $parsed['type'],
                        $parsed['number']
                    ),
                    'confidence' => $confidence,
                ];
            }
        }

        // Try OCR error variations (only if in agenda)
        if (!empty($meetingContext['agenda_bills'])) {
            $variations = $this->billMatcher->generateNumberVariations($parsed['number']);

            foreach ($variations as $variant) {
                $candidateId = $this->findBill($date, $parsed, $variant);

                if ($candidateId !== null && $this->contextAnalyzer->inAgenda((int)$variant, $meetingContext['agenda_bills'])) {
                    return [
                        'id' => $candidateId,
                        'number' => $this->billMatcher->formatBillNumber(
                            $parsed['chamber'],
                            $parsed['type'],
                            $variant
                        ),
                        'confidence' => 92.0, // High confidence due to agenda validation
                    ];
                }
            }
        }

        // Fallback: Use temporal consensus (if very strong)
        if (!empty($temporalContext)) {
            // Only the bills around it vote: speakers' linked_ids are people, not bills.
            $nearbyBills = array_values(array_filter($temporalContext, fn($record) => ($record['type'] ?? null) === 'bill'));
            $consensusId = $this->contextAnalyzer->findConsensusMatch($nearbyBills, 5); // Require 5+ occurrences

            if ($consensusId !== null && $this->calendar->isInPlay($consensusId, $date)) {
                $bill = $this->findBillById($consensusId);
                $prefix = substr($this->billMatcher->databaseNumber($parsed['chamber'], $parsed['type'], '0'), 0, 2);

                // Of the same chamber and type as what was read.
                if ($bill && str_starts_with(strtolower((string) $bill['number']), $prefix)) {
                    return [
                        'id' => (int) $bill['id'],
                        'number' => $bill['number'],
                        'confidence' => 88.0, // Lower confidence, but strong temporal consensus
                    ];
                }
            }
        }

        return null; // No confident match - better safe than sorry
    }

    /**
     * The bill of this chamber, type and number that a video on this date shows.
     *
     * @param array{chamber:string, type:string} $parsed
     */
    private function findBill(string $date, array $parsed, string $number): ?int
    {
        return $this->calendar->findBill(
            $date,
            $this->billMatcher->databaseNumber($parsed['chamber'], $parsed['type'], $number)
        );
    }

    /**
     * Find a bill by ID.
     *
     * @return array<string, mixed>|null
     */
    private function findBillById(int $billId): ?array
    {
        $stmt = $this->pdo->prepare('
            SELECT id, session_id, number, chamber
            FROM bills
            WHERE id = :id
        ');

        $stmt->execute([':id' => $billId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return $result ?: null;
    }
}
