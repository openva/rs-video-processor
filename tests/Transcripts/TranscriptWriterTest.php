<?php

namespace RichmondSunlight\VideoProcessor\Tests\Transcripts;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Transcripts\TranscriptWriter;

class TranscriptWriterTest extends TestCase
{
    public function testInsertsSegments(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE video_transcript (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            file_id INTEGER,
            text TEXT,
            time_start TEXT,
            time_end TEXT,
            new_speaker TEXT,
            legislator_id INTEGER,
            date_created TEXT
        )');
        $pdo->exec('CREATE TABLE files (
            id INTEGER PRIMARY KEY AUTOINCREMENT, path TEXT,
            transcript TEXT,
            webvtt TEXT,
            date_modified TIMESTAMP
        )');
        $pdo->exec('INSERT INTO files (id) VALUES (1)');

        $writer = new TranscriptWriter($pdo);
        $writer->write(1, [
            ['start' => 1.0, 'end' => 2.5, 'text' => 'Hello'],
            ['start' => 2.5, 'end' => 4.0, 'text' => 'World'],
        ]);

        $count = $pdo->query('SELECT COUNT(*) FROM video_transcript')->fetchColumn();
        $this->assertSame(2, (int) $count);

        // Verify files table is updated
        $file = $pdo->query('SELECT transcript, webvtt FROM files WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('Hello World', $file['transcript']);
        $this->assertStringContainsString('WEBVTT', $file['webvtt']);
        $this->assertStringContainsString('00:00:01.000 --> 00:00:02.500', $file['webvtt']);
        $this->assertStringContainsString('Hello', $file['webvtt']);
    }

    public function testWriteTwiceDoesNotProduceDuplicates(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE video_transcript (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            file_id INTEGER,
            text TEXT,
            time_start TEXT,
            time_end TEXT,
            new_speaker TEXT,
            legislator_id INTEGER,
            date_created TEXT
        )');
        $pdo->exec('CREATE TABLE files (
            id INTEGER PRIMARY KEY AUTOINCREMENT, path TEXT,
            transcript TEXT,
            webvtt TEXT,
            date_modified TIMESTAMP
        )');
        $pdo->exec('INSERT INTO files (id) VALUES (1)');

        $writer = new TranscriptWriter($pdo);
        $segments = [
            ['start' => 1.0, 'end' => 2.5, 'text' => 'Hello'],
            ['start' => 2.5, 'end' => 4.0, 'text' => 'World'],
        ];
        $writer->write(1, $segments);
        $writer->write(1, $segments);

        $count = $pdo->query('SELECT COUNT(*) FROM video_transcript WHERE file_id = 1')->fetchColumn();
        $this->assertSame(2, (int) $count);
    }

    public function testStripsFourByteUnicodeAndNullBytes(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE video_transcript (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            file_id INTEGER,
            text TEXT,
            time_start TEXT,
            time_end TEXT,
            new_speaker TEXT,
            legislator_id INTEGER,
            date_created TEXT
        )');
        $pdo->exec('CREATE TABLE files (
            id INTEGER PRIMARY KEY AUTOINCREMENT, path TEXT,
            transcript TEXT,
            webvtt TEXT,
            date_modified TIMESTAMP
        )');
        $pdo->exec('INSERT INTO files (id) VALUES (1)');

        $writer = new TranscriptWriter($pdo);
        $writer->write(1, [
            ['start' => 0.0, 'end' => 2.0, 'text' => "Hello \u{1F600} world\0!"],
        ]);

        $text = $pdo->query('SELECT text FROM video_transcript WHERE file_id = 1')->fetchColumn();
        $this->assertStringNotContainsString("\u{1F600}", $text);
        $this->assertStringNotContainsString("\0", $text);
        $this->assertStringContainsString('Hello', $text);
        $this->assertStringContainsString('world', $text);

        $file = $pdo->query('SELECT transcript, webvtt FROM files WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertStringNotContainsString("\u{1F600}", $file['transcript']);
        $this->assertStringNotContainsString("\u{1F600}", $file['webvtt']);
    }

    public function testStripsEmojiEvenWhenTextContainsMalformedUtf8(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE video_transcript (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            file_id INTEGER,
            text TEXT,
            time_start TEXT,
            time_end TEXT,
            new_speaker TEXT,
            legislator_id INTEGER,
            date_created TEXT
        )');
        $pdo->exec('CREATE TABLE files (
            id INTEGER PRIMARY KEY AUTOINCREMENT, path TEXT,
            transcript TEXT,
            webvtt TEXT,
            date_modified TIMESTAMP
        )');
        $pdo->exec('INSERT INTO files (id) VALUES (1)');

        $writer = new TranscriptWriter($pdo);
        // \xC3\x28 is an invalid UTF-8 sequence; without repairing it first, the
        // /u regex returns null and the emoji would pass through unstripped.
        $writer->write(1, [
            ['start' => 0.0, 'end' => 2.0, 'text' => "Hello \xC3\x28 \u{1F600} world"],
        ]);

        $text = $pdo->query('SELECT text FROM video_transcript WHERE file_id = 1')->fetchColumn();
        $this->assertStringNotContainsString("\u{1F600}", $text);
        // Stored value must be valid UTF-8 (malformed bytes repaired).
        $this->assertSame($text, mb_convert_encoding($text, 'UTF-8', 'UTF-8'));
        $this->assertStringContainsString('Hello', $text);
        $this->assertStringContainsString('world', $text);
    }

    public function testPreservesMultibyteCharactersUpToThreeBytes(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE video_transcript (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            file_id INTEGER,
            text TEXT,
            time_start TEXT,
            time_end TEXT,
            new_speaker TEXT,
            legislator_id INTEGER,
            date_created TEXT
        )');
        $pdo->exec('CREATE TABLE files (
            id INTEGER PRIMARY KEY AUTOINCREMENT, path TEXT,
            transcript TEXT,
            webvtt TEXT,
            date_modified TIMESTAMP
        )');
        $pdo->exec('INSERT INTO files (id) VALUES (1)');

        $writer = new TranscriptWriter($pdo);
        $writer->write(1, [
            ['start' => 0.0, 'end' => 2.0, 'text' => "Café 你好世界"],
        ]);

        $text = $pdo->query('SELECT text FROM video_transcript WHERE file_id = 1')->fetchColumn();
        $this->assertStringContainsString('Café', $text);
        $this->assertStringContainsString('你好世界', $text);
    }

    /**
     * video_transcript.text is TINYTEXT (255 bytes) in production. A longer
     * segment must be cut on a character boundary, not rejected.
     */
    public function testLongSegmentIsCutToFitTheColumn(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE video_transcript (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            file_id INTEGER,
            text TEXT,
            time_start TEXT,
            time_end TEXT,
            new_speaker TEXT,
            legislator_id INTEGER,
            date_created TEXT
        )');
        $pdo->exec('CREATE TABLE files (
            id INTEGER PRIMARY KEY AUTOINCREMENT, path TEXT,
            transcript TEXT,
            webvtt TEXT,
            date_modified TIMESTAMP
        )');
        $pdo->exec('INSERT INTO files (id) VALUES (1)');

        $long = str_repeat('é', 300); // 600 bytes
        (new \RichmondSunlight\VideoProcessor\Transcripts\TranscriptWriter($pdo))->write(1, [
            ['start' => 0.0, 'end' => 1.0, 'text' => $long],
        ]);

        $stored = $pdo->query('SELECT text FROM video_transcript')->fetchColumn();
        $this->assertLessThanOrEqual(255, strlen($stored));
        $this->assertTrue(mb_check_encoding($stored, 'UTF-8'));

        $full = $pdo->query('SELECT transcript FROM files WHERE id = 1')->fetchColumn();
        $this->assertSame($long, $full, 'The full text is kept in files.transcript.');
    }

    /** A mis-heard vote tally is corrected everywhere the transcript is kept. */
    public function testCorrectsAMisheardVoteTally(): void
    {
        $pdo = $this->databaseWithPath('https://example.com/video.mp4');
        (new TranscriptWriter($pdo))->write(1, [['start' => 1.0, 'end' => 2.0, 'text' => 'Eyes 10 knows five.']]);

        $this->assertSame('Ayes 10, nos 5.', $pdo->query('SELECT text FROM video_transcript')->fetchColumn());
        $file = $pdo->query('SELECT transcript, webvtt FROM files WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('Ayes 10, nos 5.', $file['transcript']);
        $this->assertStringContainsString("\nAyes 10, nos 5.\n", $file['webvtt']);
    }

    private function databaseWithPath(string $path): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE video_transcript (
            id INTEGER PRIMARY KEY AUTOINCREMENT, file_id INTEGER, text TEXT, time_start TEXT,
            time_end TEXT, new_speaker TEXT, legislator_id INTEGER, date_created TEXT
        )');
        $pdo->exec('CREATE TABLE files (
            id INTEGER PRIMARY KEY AUTOINCREMENT, path TEXT, transcript TEXT, webvtt TEXT,
            caption_alignment TEXT, caption_offset REAL, date_modified TIMESTAMP
        )');
        \RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory::addPipelineTables($pdo);
        $pdo->prepare('INSERT INTO files (id, path) VALUES (1, :path)')->execute([':path' => $path]);
        return $pdo;
    }

    /** An archived video's Internet Archive item needs the new captions. */
    public function testWritingCaptionsForAnArchivedVideoAsksForThemToBeSent(): void
    {
        $pdo = $this->databaseWithPath('https://archive.org/download/va-house-20250101-1/va-house-20250101-1.mp4');

        (new TranscriptWriter($pdo))->write(1, [['start' => 1.0, 'end' => 2.0, 'text' => 'Hello']], 'aligned', 0.0);

        $status = $pdo->query("SELECT status FROM video_jobs WHERE file_id = 1 AND stage = 'archive_captions'")->fetchColumn();
        $this->assertSame('pending', $status);
    }

    public function testWritingCaptionsForAVideoOnS3AsksForNothing(): void
    {
        $pdo = $this->databaseWithPath('https://video.richmondsunlight.com/house/floor/20250101-1.mp4');

        (new TranscriptWriter($pdo))->write(1, [['start' => 1.0, 'end' => 2.0, 'text' => 'Hello']], 'aligned', 0.0);

        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM video_jobs')->fetchColumn());
    }
}
