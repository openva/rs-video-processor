# LLM Instructions

This file provides guidance to LLMs for working with code in this repository. `CLAUDE.md` records the pitfalls and design decisions learned in practice; read it too.

## About This Project

Richmond Sunlight Video Processor collects, processes and archives Virginia General Assembly video. It scrapes video metadata from the House and Senate, downloads videos to S3, makes screenshots, stores transcripts, reads bill numbers and speakers' names from the chyrons by OCR, matches voices to legislators, and uploads the videos to the Internet Archive.

It is one of the `richmondsunlight.com` repositories:
- `richmondsunlight.com` - Main website (source of the shared `includes/` directory and of the database schema)
- `rs-api` - Public JSON API
- `rs-machine` - Data ingestion and cron jobs, including the one that launches this pipeline
- `rs-video-processor` (this repo) - Video ingestion and analysis

## Common Development Commands

```bash
./docker-run.sh      # Build and start the Docker environment (PHP, ffmpeg, Tesseract, MariaDB)
./docker-stop.sh     # Stop it
./docker-tests.sh    # Run PHPUnit inside Docker (recommended)
./includes/vendor/bin/phpunit   # Run tests natively; tests skip themselves if ffmpeg, fixtures or keys are missing
php bin/fetch_test_fixtures.php # Download the sample MP4s the integration tests use
composer install     # Installs to includes/vendor/, not vendor/, as richmondsunlight.com does
```

The first `docker-run.sh` copies `deploy/settings-docker.inc.php` to `includes/settings.inc.php` if it doesn't exist.

### CLI scripts

All scripts bootstrap via `bin/bootstrap.php`. The stages, in pipeline order:

```bash
php bin/pipeline.php                 # Scrape the sources and import new videos
php bin/process_uploads.php          # Take in videos fetched on the Mac (see CLAUDE.md)
php bin/fetch_videos.php --limit=N   # Download non-YouTube videos to S3
php bin/generate_screenshots.php --limit=N
php bin/generate_transcripts.php --limit=N
php bin/detect_bills.php --limit=N
php bin/detect_speakers.php --limit=N
php bin/resolve_raw_text.php         # Link OCR text to bills and legislators
php bin/detect_voices.php --limit=N
php bin/upload_archive.php --limit=N
php bin/sync_archive_captions.php --limit=N
```

`deploy/run-pipeline.sh` runs them all in order (`bin/pipeline_parallel.sh` in drain mode, with several workers per stage).

For operations:

```bash
php bin/job_status.php          # Pending work, the month's OpenAI spending, and jobs given up on
php bin/reset_stale_claims.php  # Release claims left by interrupted jobs
php bin/requeue_video.php --id=N --apply   # Send a video through the whole pipeline again
php bin/audit_data.php --coverage          # Share of videos with bills, speakers and transcripts, by month
```

`bin/` also holds one-off repair scripts (`repair_*.php`, `find_*.php`); CLAUDE.md says when each is needed. Scripts that change data generally only count unless given `--apply`.

## Architecture Overview

### Where it runs

- **rs-machine** (always on) runs `cron/start_video_processor.php` three times a day. It scrapes the House and Senate listings, compares them with its last snapshot, and counts pending work with `PendingWork`. If there is a new video or pending work, it launches a fresh instance from this repository's launch template (`terraform/`), on Spot when it can, sized for the work (see CLAUDE.md, "The instance is not always four CPUs"). Once a day it warns if work is pending and no job has been touched for three days. `scripts/start_processor.sh` makes the same launch by hand.
- **The video processor instance** is disposable. It boots from a Packer image (`image/`), fetches the latest deploy bundle from S3 (`deploy/update-from-s3.sh`), and runs `deploy/run-pipeline.sh --drain`. That makes passes until nothing is pending, the 6-hour limit is reached, or the pending count stops dropping. Then it shuts down (`deploy/auto-shutdown.sh`), which terminates it, unless someone is logged in or a `bin/` script is running. `idle-shutdown.timer` repeats that check every 15 minutes while no pipeline is running. systemd stops a run still going after 8 hours (`TimeoutStartSec`). Everything, scraping included, runs here; nothing uses a GPU.

The services run only where `/home/ubuntu/video-processor.txt` exists; the image creates it. Worker counts for drain mode, and the switch for paid speaker diarization, are in `deploy/video-processor.env`. Pipeline output goes to CloudWatch Logs (`/rs-video-processor/pipeline`).

### Job state

The pipeline is database-driven. Each stage's `*JobQueue` class decides what is pending from the `files`, `video_index` and `video_transcript` tables, plus two tables only this repository uses:

- **`video_jobs`**: one row per video and stage, managed by `JobLedger`. Statuses: `running` (claimed; released after 3 hours), `retry` (failed; hidden until `next_attempt_at`), `waiting` (waiting on someone else; handed out but not counted as pending), `failed` (given up after 3 attempts; hidden until reset), `done`, and `pending` (for stages whose jobs exist only on request).
- **`video_sources`**: the upstream ID of each video, managed by `VideoSourceRegistry`. Imports dedupe on it.

Every queue appends `JobLedger::eligibleSql()` to its `WHERE` clause and exposes `countPending()`. `PendingWork` sums those counts. It is the only definition of "pending", used by `deploy/check-pending-work.sh` and by rs-machine.

Every worker script runs through `StageRunner`: fetch one job, count the attempt, do the work, record the outcome. A stage stops after three consecutive failures, so an outage does not spend an attempt on every pending video.

Two older claim markers remain alongside the ledger:

- **Screenshots:** claimed files get `capture_directory='/pending'`, `capture_rate=0`.
- **Bills/speakers:** a placeholder row in `video_index` with `ignored='y'`, `raw_text='/pending'`.

`bin/reset_stale_claims.php` releases those after `STALE_CLAIM_MAX_AGE_HOURS` (default 3). A row with `raw_text='/none'`, `ignored='y'` means "the stage ran and found nothing; do not retry."

`src/Queue/` (SQS and in-memory queues, `JobDispatcher`) is legacy. Only `bin/verify_classification.php` uses it; the pipeline doesn't.

### Directory structure

```
rs-video-processor/
├── bin/               # CLI entry points (bootstrap.php loads the app)
├── src/               # Application code, PSR-4: RichmondSunlight\VideoProcessor\ → src/
│   ├── Scraper/       # House site, Senate Granicus and Senate YouTube scrapers
│   ├── Sync/          # Importing scraped records into files and video_sources
│   ├── Fetcher/       # Downloading videos to S3
│   ├── Screenshots/   # Frame extraction
│   ├── Transcripts/   # Captions, Whisper, caption alignment, OpenAI budget
│   ├── Analysis/      # Bills, Speakers, Voice, Metadata, Classification
│   ├── Resolution/    # Linking OCR text to bills and legislators
│   ├── Archive/       # Internet Archive uploads
│   ├── Jobs/          # JobLedger, StageRunner, PendingWork
│   ├── Maintenance/   # Repairs and audits used by bin/ scripts
│   └── Queue/         # Legacy
├── config/            # chyron_regions.yaml (OCR crops), chyron_ignore.yaml
├── includes/          # Shared code from richmondsunlight.com; vendor/ holds Composer packages
├── tests/             # PHPUnit; fixtures/ holds HTML, JSON, frames and MP4s
├── deploy/            # Instance scripts, systemd services, provisioning, Docker
├── image/             # Packer image
├── terraform/         # Launch template, IAM, logs
├── scripts/           # Run on Waldo's Mac: YouTube fetches, transcription backlog, start_processor.sh
├── experiments/       # One-off measurements (OCR crops, voiceprint calibration)
└── storage/           # Local scraper snapshots and scratch files
```

### Data flow

```mermaid
flowchart TD
    House[House video site\nvideo.house.virginia.gov] --> Scrape
    Senate[Senate\nGranicus and YouTube] --> Scrape
    Scrape[Scrape and import] --> Download[Download to S3\nor fetch on the Mac]
    Download --> Screenshots
    Screenshots --> Archive[Internet Archive]
    Screenshots --> Bills[Bill OCR]
    Screenshots --> Speakers[Speaker OCR]
    Download --> Transcripts
    Download --> Voice[Voice matching]
    Bills --> Resolve[Resolve raw text]
    Speakers --> Resolve
    Transcripts --> Captions[Captions to the archive]
```

Videos are archived once downloaded and screenshotted, without waiting for anything else.

### Design patterns

- **Pluggable interfaces:** `HttpClientInterface`, `OcrEngineInterface`, `DiarizerInterface`, `SegmentTranscriber`, `StorageInterface`, `VideoSourceScraperInterface`.
- **Processors:** each stage has a `*JobQueue` (what is pending), a `*Processor` (the work) and a writer (what is stored).
- **Idempotency:** every stage is safe to run again. Queues select unfinished work each run, and claims keep two workers off one video.

### Database

The schema is the `richmondsunlight.com` repository's (`structure.sql`); this repository never creates tables, and `bin/check_schema.php` stops the pipeline if one it needs is missing. Key tables:

- `files`: one row per video (chamber, committee_id, date, path, length, fps, capture_directory, webvtt, slug)
- `video_index`: per-frame results (file_id, time, type `bill` or `legislator`, raw_text, linked_id, ignored)
- `video_transcript`: transcript segments
- `people`, `terms`, `committees`, `bills`, `sessions`: for matching
- Used only here: `video_jobs`, `video_sources`, `voice_turns`, `voiceprints`, `openai_usage`

New SQL in `src/` must run on SQLite as well as MariaDB, because the unit tests use SQLite.

## Configuration

Configuration is in `includes/settings.inc.php`, written at deploy by `deploy/config_variables.sh` from GitHub secrets. Key constants:

```php
PDO_DSN, PDO_USERNAME, PDO_PASSWORD
AWS_ACCESS_KEY, AWS_SECRET_KEY, AWS_REGION
OPENAI_KEY                    // Whisper and caption alignment
OPENAI_MONTHLY_BUDGET         // Optional; see CLAUDE.md
IA_ACCESS_KEY, IA_SECRET_KEY  // Internet Archive; deploy.sh writes them to ~/.config/internetarchive/ia.ini
YOUTUBE_API_KEY               // Senate YouTube scraper
VOICE_MIN_SIMILARITY          // Optional voice matching cutoff; VoiceMatcher::MIN_SIMILARITY without it
SLACK_WEBHOOK                 // Optional logging
VIDEO_SQS_URL                 // Legacy, unused
```

For Docker, `deploy/settings-docker.inc.php` is the template.

### S3 bucket

Everything is in the `video.richmondsunlight.com` bucket:

```
house/floor/YYYYMMDD-<file id>.mp4
house/floor/YYYYMMDD-<file id>/          screenshots (full and 320px thumbnails) and manifest.json
house/committee/{shortname}/YYYYMMDD-<file id>.mp4
senate/...                               the same
uploads/                                 videos fetched on the Mac, and manifest.json
voice/windows/{file id}.bin              voice numbers
transcribe-backlog/                      transcripts made on the Mac
```

The file ID in the key keeps two videos from one chamber, committee and day from overwriting each other. Older objects without an ID still exist. `capture_directory` is written once and never moved.

## Coding Standards

Follow PSR-12. The code runs on PHP 8.4: use typed properties and return types, constructor property promotion, and named arguments where they help. Variables are `$camelCase` and methods `camelCase()` in `src/`; legacy `includes/` uses `snake_case`. Classes are `PascalCase`, constants `UPPER_SNAKE_CASE`.

## Video Sources

- **House:** `video.house.virginia.gov`, whose videos are on the House's YouTube channel (`HouseVideoSiteScraper`). Until December 2026 the House used Sliq; its scraper was removed, but records it made remain. See CLAUDE.md, "The House left Sliq in December 2026".
- **Senate:** Granicus (`https://virginia-senate.granicus.com/ViewPublisher.php?view_id=3`, `SenateScraper`) and, from 2025, YouTube (`SenateYouTubeScraper`, which needs `YOUTUBE_API_KEY`).

Requests go through `RateLimitedHttpClient`, and each source is scraped through `SourceScrapes`, so one failing doesn't stop the others.

YouTube videos are downloaded on Waldo's Mac, not by the server; see CLAUDE.md, "Manual YouTube Upload Pipeline".

## Analysis Details

- **Screenshots:** one frame per second via ffmpeg, full size and a 320px thumbnail, uploaded to S3 with a `manifest.json`.
- **Transcripts:** existing captions first (aligned to the audio by `CaptionAligner`), else OpenAI Whisper, or for old videos mlx-whisper on the Mac. Audio for Whisper is MP3 (mono, 32 kbps, 16 kHz) in 20-minute pieces, because the API rejects files over 25 MB.
- **Bills:** OCR of the chyron, cropped by chamber, meeting type and date (`config/chyron_regions.yaml`). For House videos, the bill the site tags as under way is recorded alongside (`AgendaExtractor`). Stored in `video_index` with type `bill`.
- **Speakers:** OCR of the name chyron, plus the House site's speaker tags (`SpeakerMetadataExtractor` reads both the Sliq `Speakers` format and the scrapers' `speakers` format). AWS Transcribe diarization is a paid fallback for floor videos, off unless `SPEAKER_DIARIZATION=1`; it returns anonymous labels. Stored in `video_index` with type `legislator`.
- **Resolution:** `RawTextResolver` links the text to bills and to legislators in office on the video's date.
- **Voices:** who is speaking when, by voice, in `voice_turns`.

## Deployment

GitHub Actions (`.github/workflows/deploy.yml`) runs on every push and pull request to `main`. It builds the Docker environment, runs the tests, and lints every PHP file. For pushes, it then writes the settings, zips the repository, and copies it to `s3://deploy.richmondsunlight.com/rs-video-processor-master.zip`. The bundle contains production secrets, so it must never become a GitHub Actions artifact. Instances fetch it when they boot. Software goes in `deploy/provision.sh` and the Packer image, not `deploy.sh` (see CLAUDE.md).

## Known Design Decisions

### Duplicate videos

A video is identified by its upstream ID, stored in `video_sources`: `youtube_id` and `video_id` for the House site and Senate YouTube, `clip_id` for Senate Granicus, and `content_id` for old Sliq records. `VideoImporter` checks that first. Only when the ID hasn't been seen does it fall back to resemblance: same chamber, date and committee, with lengths within five minutes of each other. A committee can meet twice in one day, so chamber, date and committee alone are not a match. `MissingVideoFilter` pre-filters on `chamber|date|duration_seconds` to skip videos that are obviously present.

### Subcommittees

Subcommittees use the committees' crop regions, since their videos look the same.

This is a production system that processes legislative video for public transparency. Test changes thoroughly before deploying them.
