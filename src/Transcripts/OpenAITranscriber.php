<?php

namespace RichmondSunlight\VideoProcessor\Transcripts;

use GuzzleHttp\ClientInterface;
use RuntimeException;

class OpenAITranscriber implements WordTranscriber, SegmentTranscriber
{
    /**
     * @param ?OpenAIBudget $budget records the audio each request sends, which
     *        is what OpenAI bills for
     */
    public function __construct(private ClientInterface $client, private string $apiKey, private ?OpenAIBudget $budget = null)
    {
    }

    /**
     * @return array<int,array{start:float,end:float,text:string}>
     * @throws OpenAIQuotaExceeded when OpenAI's spending cap has been reached
     */
    public function transcribe(string $audioPath): array
    {
        $response = $this->client->request('POST', 'https://api.openai.com/v1/audio/transcriptions', [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->apiKey,
            ],
            // Error replies are read, so a spent cap is recognised (OpenAIResponse).
            'http_errors' => false,
            'multipart' => [
                ['name' => 'model', 'contents' => 'whisper-1'],
                ['name' => 'response_format', 'contents' => 'verbose_json'],
                ['name' => 'file', 'contents' => fopen($audioPath, 'r'), 'filename' => basename($audioPath)],
            ],
        ]);

        $payload = OpenAIResponse::json($response);
        if (!isset($payload['segments'])) {
            throw new RuntimeException('Unexpected response from OpenAI.');
        }

        $segments = [];
        foreach ($payload['segments'] as $segment) {
            $segments[] = [
                'start' => (float) $segment['start'],
                'end' => (float) $segment['end'],
                'text' => trim((string) $segment['text']),
            ];
        }
        $this->recordUsage($payload, $segments);

        return $segments;
    }

    /**
     * Each word with its own start and end time, which segments are too coarse
     * to give.
     *
     * @return list<array{word:string,start:float,end:float}>
     * @throws OpenAIQuotaExceeded when OpenAI's spending cap has been reached
     */
    public function transcribeWords(string $audioPath): array
    {
        $response = $this->client->request('POST', 'https://api.openai.com/v1/audio/transcriptions', [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->apiKey,
            ],
            // Error replies are read, so a spent cap is recognised (OpenAIResponse).
            'http_errors' => false,
            'multipart' => [
                ['name' => 'model', 'contents' => 'whisper-1'],
                ['name' => 'response_format', 'contents' => 'verbose_json'],
                ['name' => 'timestamp_granularities[]', 'contents' => 'word'],
                ['name' => 'file', 'contents' => fopen($audioPath, 'r'), 'filename' => basename($audioPath)],
            ],
        ]);

        $payload = OpenAIResponse::json($response);
        if (!isset($payload['words']) || !is_array($payload['words'])) {
            throw new RuntimeException('Unexpected response from OpenAI: no word timestamps.');
        }

        $words = [];
        foreach ($payload['words'] as $word) {
            $words[] = [
                'word' => (string) $word['word'],
                'start' => (float) $word['start'],
                'end' => (float) $word['end'],
            ];
        }
        $this->recordUsage($payload, $words);

        return $words;
    }

    /**
     * OpenAI bills for the length of the audio, which verbose_json gives as
     * "duration". Without it, the last thing heard is the nearest measure.
     *
     * @param array<string,mixed> $payload
     * @param list<array{end:float}>|array<int,array{end:float}> $items
     */
    private function recordUsage(array $payload, array $items): void
    {
        if ($this->budget === null) {
            return;
        }
        $seconds = is_numeric($payload['duration'] ?? null)
            ? (float) $payload['duration']
            : ($items === [] ? 0.0 : (float) end($items)['end']);
        $this->budget->record($seconds);
    }
}
