<?php

namespace RichmondSunlight\VideoProcessor\Tests\Maintenance;

use PDO;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Maintenance\VoteTallyRepairer;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;

class VoteTallyRepairerTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = TestDatabaseFactory::create();
        // Archived, so its captions on the Internet Archive need replacing too.
        $this->store(1, 'https://archive.org/download/a/a.mp4', ['The clerk will close the roll.', 'Eyes 39 knows zero.']);
        $this->store(2, 'https://video.richmondsunlight.com/senate/floor/20260302-2.mp4', ['AYES 91, NOS 7.']);
    }

    /**
     * Rows as they were stored before TranscriptWriter corrected tallies.
     *
     * @param list<string> $lines
     */
    private function store(int $fileId, string $path, array $lines): void
    {
        $this->pdo->prepare("INSERT INTO files (id, chamber, type, date, path, caption_alignment) VALUES (:id, 'senate', 'video', '2026-03-02', :path, 'aligned')")
            ->execute([':id' => $fileId, ':path' => $path]);
        $insert = $this->pdo->prepare("INSERT INTO video_transcript (file_id, text, time_start, time_end, new_speaker, legislator_id, date_created)
                                       VALUES (:id, :text, :start, :end, 'y', 42, '2026-03-02 00:00:00')");
        $vtt = "WEBVTT\n\n";
        foreach ($lines as $i => $line) {
            $insert->execute([':id' => $fileId, ':text' => $line, ':start' => sprintf('00:00:%02d', $i), ':end' => sprintf('00:00:%02d', $i + 1)]);
            $vtt .= sprintf("00:00:%02d.000 --> 00:00:%02d.000\n%s\n\n", $i, $i + 1, $line);
        }
        $this->pdo->prepare('UPDATE files SET transcript = :transcript, webvtt = :webvtt WHERE id = :id')
            ->execute([':transcript' => implode(' ', $lines), ':webvtt' => $vtt, ':id' => $fileId]);
    }

    public function testInspectChangesNothing(): void
    {
        $before = $this->pdo->query('SELECT text FROM video_transcript ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);

        $this->assertSame(1, (new VoteTallyRepairer($this->pdo))->inspect(1));
        $this->assertSame($before, $this->pdo->query('SELECT text FROM video_transcript ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testRepairCorrectsTheRowsTranscriptAndCaptions(): void
    {
        $this->assertSame(1, (new VoteTallyRepairer($this->pdo))->repair(1));

        $rows = $this->pdo->query('SELECT text, legislator_id, new_speaker FROM video_transcript WHERE file_id = 1 ORDER BY id')
            ->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame([
            ['text' => 'The clerk will close the roll.', 'legislator_id' => 42, 'new_speaker' => 'y'],
            ['text' => 'Ayes 39, nos 0.', 'legislator_id' => 42, 'new_speaker' => 'y'],
        ], $rows);

        $file = $this->pdo->query('SELECT transcript, webvtt FROM files WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('The clerk will close the roll. Ayes 39, nos 0.', $file['transcript']);
        $this->assertSame(
            "WEBVTT\n\n00:00:00.000 --> 00:00:01.000\nThe clerk will close the roll.\n\n"
            . "00:00:01.000 --> 00:00:02.000\nAyes 39, nos 0.\n\n",
            $file['webvtt']
        );
    }

    public function testRepairAsksForAnArchivedVideosCaptionsToBeSent(): void
    {
        (new VoteTallyRepairer($this->pdo))->repair(1);

        $this->assertSame(
            ['1:archive_captions:pending'],
            $this->pdo->query("SELECT file_id || ':' || stage || ':' || status FROM video_jobs")->fetchAll(PDO::FETCH_COLUMN)
        );
    }

    public function testACorrectTallyIsLeftAlone(): void
    {
        $repairer = new VoteTallyRepairer($this->pdo);

        $this->assertSame(0, $repairer->repair(2));
        $this->assertSame([], $this->pdo->query('SELECT file_id FROM video_jobs')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testCandidatesAreVideosWithATranscriptInIdOrder(): void
    {
        $repairer = new VoteTallyRepairer($this->pdo);

        $this->assertSame([1, 2], $repairer->candidates(0, 10));
        $this->assertSame([2], $repairer->candidates(1, 10));
    }
}
