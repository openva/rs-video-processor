<?php

namespace RichmondSunlight\VideoProcessor\Tests\Transcripts;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use PDO;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;
use RichmondSunlight\VideoProcessor\Transcripts\OpenAIBudget;
use RichmondSunlight\VideoProcessor\Transcripts\OpenAIQuotaExceeded;
use RichmondSunlight\VideoProcessor\Transcripts\OpenAITranscriber;

class OpenAITranscriberTest extends TestCase
{
    public function testAsksForWordTimestamps(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode(['text' => 'Good morning', 'words' => [
                ['word' => 'Good', 'start' => 0.5, 'end' => 0.8],
                ['word' => 'morning', 'start' => 0.8, 'end' => 1.3],
            ]])),
        ]));
        $stack->push(Middleware::history($history));
        $audio = tempnam(sys_get_temp_dir(), 'audio_');

        $words = (new OpenAITranscriber(new Client(['handler' => $stack]), 'key'))->transcribeWords($audio);
        @unlink($audio);

        $this->assertSame([
            ['word' => 'Good', 'start' => 0.5, 'end' => 0.8],
            ['word' => 'morning', 'start' => 0.8, 'end' => 1.3],
        ], $words);
        $body = (string) $history[0]['request']->getBody();
        $this->assertMatchesRegularExpression('/name="timestamp_granularities\[\]"\s+word/', $body);
        $this->assertMatchesRegularExpression('/name="response_format"\s+verbose_json/', $body);
    }

    /** Recognised even by a client that throws on error replies, as the pipeline's does. */
    public function testASpentCapIsRecognised(): void
    {
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(429, [], OpenAIResponseTest::QUOTA_REPLY),
            new Response(429, [], OpenAIResponseTest::QUOTA_REPLY),
        ])), 'http_errors' => true]);
        $transcriber = new OpenAITranscriber($client, 'key');
        $audio = tempnam(sys_get_temp_dir(), 'audio_');

        try {
            foreach (['transcribe', 'transcribeWords'] as $method) {
                try {
                    $transcriber->$method($audio);
                    $this->fail($method . ' should have thrown OpenAIQuotaExceeded.');
                } catch (OpenAIQuotaExceeded $e) {
                    $this->assertTrue($e->everyJobWaits);
                }
            }
        } finally {
            @unlink($audio);
        }
    }

    /** OpenAI bills for the audio's length, which verbose_json gives as "duration". */
    public function testRecordsTheAudioEachRequestSends(): void
    {
        $pdo = new PDO('sqlite::memory:');
        TestDatabaseFactory::addPipelineTables($pdo);
        $budget = new OpenAIBudget($pdo, 20.0);
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode(['duration' => 120.5, 'segments' => [
                ['start' => 0.0, 'end' => 110.0, 'text' => 'Hello'],
            ]])),
            // Without a duration, the last thing heard.
            new Response(200, [], json_encode(['words' => [
                ['word' => 'Hello', 'start' => 0.5, 'end' => 59.5],
            ]])),
        ]))]);
        $audio = tempnam(sys_get_temp_dir(), 'audio_');

        $transcriber = new OpenAITranscriber($client, 'key', $budget);
        $transcriber->transcribe($audio);
        $transcriber->transcribeWords($audio);
        @unlink($audio);

        $this->assertSame([120.5, 59.5], array_map('floatval', $pdo->query('SELECT seconds FROM openai_usage ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)));
        $this->assertEqualsWithDelta((120.5 + 59.5) * 0.0001, $budget->spentThisMonth(), 0.0001);
    }

    /** A refused request is not billed. */
    public function testRecordsNothingForARefusedRequest(): void
    {
        $pdo = new PDO('sqlite::memory:');
        TestDatabaseFactory::addPipelineTables($pdo);
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(429, [], OpenAIResponseTest::QUOTA_REPLY),
        ]))]);
        $audio = tempnam(sys_get_temp_dir(), 'audio_');

        try {
            (new OpenAITranscriber($client, 'key', new OpenAIBudget($pdo)))->transcribe($audio);
            $this->fail('should have thrown OpenAIQuotaExceeded.');
        } catch (OpenAIQuotaExceeded) {
        } finally {
            @unlink($audio);
        }

        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM openai_usage')->fetchColumn());
    }
}
