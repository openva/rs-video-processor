# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

See `AGENTS.md` for the architecture, commands and deployment. This file records the pitfalls and decisions learned in practice: each says what to do and, briefly, why.

## Commands

```bash
./docker-tests.sh                 # All tests (recommended: ffmpeg and Tesseract are there)
./includes/vendor/bin/phpunit     # Natively
./includes/vendor/bin/phpunit tests/Scraper/SenateYouTubeScraperTest.php --display-warnings
composer install                  # Installs to includes/vendor/, not vendor/
```

## Database

### JSON_PRETTY_PRINT and LIKE patterns
`VideoImporter` stores `video_index_cache` with `JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES`, which writes `"key": "value"` (space after colon). Any SQL `LIKE` against it must include the space:

```php
'%"youtube_id": "' . $youtubeId . '"%'   // correct
'%"youtube_id":"' . $youtubeId . '"%'    // matches nothing
```

### video_index.ignored
`video_index.ignored` is `'y'`/`'n'`. **Every query that reads `video_index` as results must add `AND ignored != 'y'`.** Two kinds of ignored rows exist, told apart by `raw_text`:
- `'/pending'`: a claim marker inserted when a job is fetched, released by `bin/reset_stale_claims.php` after `STALE_CLAIM_MAX_AGE_HOURS` (default 3) so an interrupted job is retried.
- `'/none'`: a permanent "stage ran, found nothing" sentinel, which satisfies the queue's `NOT EXISTS` so the video isn't processed forever.

`video_index.raw_text` must stay indexed: `HistoricalRawTextLookup` looks up every unmatched entry by it, and without the key each lookup scans about 4 million rows. A slow pipeline step with an idle instance is the database working.

### Every files row needs a slug
`files.slug` (four random characters, `VideoSlug`) is the video's URL on the website (`/video/{slug}/`) and is `NOT NULL` in production. Anything that inserts into `files` must give one, trying another if it is taken, as `VideoImporter` does. The website makes them the same way (`Video::new_slug()`); keep the two alike.

### utf8mb3 and 4-byte Unicode
`webvtt` and other columns are `utf8mb3`, which rejects 4-byte characters (emoji) and null bytes. Strip them before inserting:

```php
$captionContents = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $captionContents);
```

### SQL must run on SQLite too
The unit tests use SQLite, so new SQL in `src/` can't use `NOW()` or `ON DUPLICATE KEY`. `tests/Integration/MariaDbQueueTest.php` runs the queues on MariaDB, inside Docker only.

## Jobs

### Job state lives in video_jobs
Don't write a new "is this pending?" query: ask the queue's `countPending()` or `PendingWork`. Don't write a worker loop by hand: use `StageRunner`, which counts attempts and records failures through `JobLedger`.

A stage waiting on someone else throws `NotReadyYet`, and `StageRunner` puts the job aside as `waiting` without spending an attempt. Waiting jobs are left out of `countPending()` (`JobLedger::notWaitingSql()`), so they never start the instance, but `fetch()` still hands them out on runs that happen anyway. Set `everyJobWaits` when the wait applies to every job (the archive's queue being full), so `StageRunner` stops the run.

Most stages' jobs exist for every video their queue matches. `archive_captions` jobs exist only on request: `JobLedger::request()` writes a `pending` row, even over a `done` or `failed` one.

### Internet Archive
- The archive stage waits (`NotReadyYet`) until the archive lists the uploaded MP4, keeping `files.path` on S3 meanwhile, because the website plays `files.path` directly. A later try asks the archive before uploading, since the identifier (`IdentifierBuilder`) is fixed. `bin/upload_archive.php --limit` counts only new uploads (`ArchiveJobQueue::NOT_WAITING`); the waiting ones (`WAITING`) are checked first, outside the limit, or they crowd out new uploads.
- The archive's "total_tasks_queued exceeds global_limit" is a one-hour wait for every job. The archive being down (5xx or 429 from its metadata API, no reply, or its "Temporarily Offline" page) is a half-hour wait. Ask the metadata API through `ArchiveMetadata::fetch()`, which throws those waits.
- The archive's player shows captions only if the caption file shares the video's name, so `InternetArchiveUploader` uploads `{identifier}.mp4` and `{identifier}.en.vtt` (or `.en.srt`). `bin/fix_archive_caption_names.php` renames older uploads' captions.
- Videos are archived once downloaded and screenshotted, without waiting for a transcript. Anything that writes `files.webvtt` for a video that may be archived must call `ArchiveCaptions::requestIfArchived()` in the same transaction (`TranscriptWriter` and `TranscriptRealigner` do). The `archive_captions` stage (`bin/sync_archive_captions.php`) sends them once their timing is checked (`ArchiveCaptions::sendable()`).
- Before uploading, `InternetArchiveUploader` refuses a copy whose length doesn't fit the source record's `duration_seconds` (`CopyDurationCheck::fits()`), and passes over an MP4 already in the item that is another length.

## Storage and cost

### S3 keys
`S3KeyBuilder::build()` takes the file ID as its fourth argument and puts it in the key (`chamber/floor/YYYYMMDD-<id>.mp4`). Always pass it: without it, videos with an unresolved committee on one day share a key and overwrite each other, which happened in production. `capture_directory` is written once by `ScreenshotGenerator` and must never be moved or recomputed.

Those overwrites left some videos with another meeting's copy, or with bills and speakers read from one. `bin/find_mismatched_copies.php` finds copies whose length doesn't fit their source record; `--requeue --apply` sends them through again (`WrongCopyRepair` decides which, `VideoRequeuer` resets them). `bin/find_copied_indexes.php` (`CopiedIndexFinder`) finds videos whose index matches another meeting's that day.

### Read our own files from S3, never through video.richmondsunlight.com
`video.richmondsunlight.com` is Cloudflare in front of CloudFront in front of the bucket. CloudFront bills for every byte, and Cloudflare answers `.json`, `.mp4`, `.vtt` and `.xml` with a "you have been blocked" 403. Reading the bucket from within AWS is free. So:
- `ScreenshotGenerator`, `AudioExtractor` and `InternetArchiveUploader` take a `BucketReader`, which downloads from the bucket (and gives ffmpeg presigned URLs for `extractWindows()`), falling back to HTTPS only if S3 fails. `files.path` holds the literal key, `+` and `%` included, so `BucketReader::keyFor()` decodes nothing. `bin/align_transcripts.php` has none, because it may run outside AWS.
- `ScreenshotFetcher` and `ScreenshotManifestLoader` take the S3 client. Stages call `prefetch()` with the next batch of frames (`PREFETCH_CONCURRENCY`), then `fetch()` each; a frame that failed to prefetch is fetched again on its own, so errors surface as before. AWS `CommandPool` callbacks receive the command's position, not the generator's key.

### Old videos are deliberately not downloaded
`VideoDownloadQueue` downloads floor sessions from 2020 on (`FLOOR_FROM`) and committee and subcommittee meetings from 2024 on (`COMMITTEES_FROM`), by `event_type` in `video_index_cache`. Older rows waiting with a source URL are expected, not stuck (README.md, "Which videos are processed"). Every video costs S3 storage and two screenshot PUTs per second of video. Archived videos' S3 copies are moved to Glacier Instant Retrieval (`ColdStorage`), so don't read archived videos from S3 in bulk: retrieval costs $0.03 a GB.

### The instance
- rs-machine picks the instance type (`RsMachine\VideoProcessorSize`): a c7a.xlarge when download, screenshot, bill or speaker work is waiting or new videos were found, otherwise a t3a.medium (2 vCPU, 4 GiB). A run started small stays small, so whatever it imports is processed on two CPUs. A Spot instance can be reclaimed mid-run; its claimed jobs are retried once stale. The CloudWatch agent (`deploy/cloudwatch-agent.json`) reports memory and disk under `CWAgent`.
- Instances start from a Packer image (`image/video-processor.pkr.hcl`) built with `deploy/provision.sh` and marked with `/etc/rs-video-processor-image`, and `deploy.sh` skips provisioning on them. So software goes in `provision.sh`, followed by an image rebuild, never in `deploy.sh`. Anything copied onto an instance by hand is lost when it terminates; files it needs come from the deploy bundle or the deploy bucket (the YouTube cookies do). Read pipeline output in CloudWatch Logs (`/rs-video-processor/pipeline`).

## Video sources

### The House left Sliq in December 2026
The House's video site is now `video.house.virginia.gov`, with its videos on the House's YouTube channel; Sliq no longer answers. `HouseVideoSiteScraper` reads the listing (date, title, length in whole minutes, category, room) and each meeting's page (start, end, and `speakers` and `agenda` at `HH:MM:SS` into the video, which `MetadataIndexer` takes as they are). Its records have `source` `house-youtube`, plus `youtube_id` and `video_id`, which is how rs-machine and the pipeline recognize records already seen.

Newer pages mark each tag as a speaker; older ones mix speakers, bills and headings as "chapters". A tag with a comma is a person ("HAC Analyst, Andrea Peeks"); one without lowercase letters ("JOINT ASSEMBLY") or in the floor's vocabulary ("HB 3rd Uncontested", "Morning Hour") is a heading, and goes in `agenda` with the bills.

Bill detection records, alongside the OCR, the bill tagged as under way at each frame (`AgendaExtractor`; "HJR 317" is HJ 317): from its tag until the next tag of any kind, for at most 15 minutes, since each patron is tagged just before their bill.

House videos are downloaded as Senate YouTube videos are (see "Manual YouTube Upload Pipeline" below), with the House's broadcast captions (tracks "CC1" and "DTVCC1"; the script prefers the one without per-letter timing). `bin/process_uploads.php` indexes the speakers in a video's metadata and uses captions kept there when none were uploaded. Some 2026 videos are 480p.

Sliq-era leftovers: records it made keep wall-clock speaker times, which `SpeakerTimeline` measures. `bin/match_sliq_copies.php` (`SliqCopyFinder`) matches never-downloaded Sliq videos to their YouTube copies by date and length (`--apply` points them at the copy and records the YouTube ID in `video_sources`). Sliq videos whose copy is another meeting's can't be requeued, since a requeue downloads from the dead source. `WrongCopyRepair` leaves them alone, and `match_sliq_copies.php --wrong-copies=<IDs>` matches them by Sliq's listed length, never `files.length`.

Sources are scraped through `SourceScrapes`, which reports one that fails (to Slack) and goes on with the others; rs-machine's `RsMachine\VideoSources` does the same.

### House speaker lists can begin before the recording
`SpeakerTimeline` measures wall-clock speaker lists from the recording's start (`media_start`, else `actual_start`). Some lists begin up to three hours before the recording. A start is thrown out only if it is after every entry or would put one past `duration_seconds`, and entries before the start are left out (`SpeakerTimeline::offset()`). `bin/reindex_speaker_times.php` re-indexes stored ones.

### SenateYouTubeScraper title format
Senate YouTube titles read `"Senate of Virginia: {body} on YYYY-MM-DD [Status]"`. `extractCommitteeFromTitle()` handles that and falls back to the older dash-separated format.

### Senate duration_seconds is approximate
Senate `duration_seconds` is only to the minute, and records scraped before 2026-10 are whole hours (`SenateScraper` dropped the minutes: `&nbsp;` became U+00A0, which `\s` doesn't match without `/u`). Bear that in mind in anything comparing lengths (`CopyDurationCheck`).

## Screenshots and OCR

### files.capture_rate means source frames per screenshot
The website (`class.Video.php` in richmondsunlight.com) lays out the "By Time" thumbnails from `fps` and `capture_rate`, the number of source frames between screenshots. Screenshots are one per second, so `ScreenshotGenerator` writes the video's rounded frame rate. Never write a fixed value. A video without `fps` gets no "By Time" tab; `php bin/repair.php --stage=metadata` fills it in.

### Speaker OCR reads one line
`SpeakerNameOcrEngine` runs Tesseract with `--psm 7` (one line), so each speaker region in `config/chyron_regions.yaml` must cover only the name line. Check a region change with `SpeakerDetectionFixtureTest`, which runs the production speaker classes. Bill OCR uses `TesseractOcrEngine`, `--psm 6`.

The Senate committee crop is a wide strip that sometimes reads a line of a slide, so `SpeakerNameParser` rejects anything over 50 characters (`MAX_LENGTH`). `SpeakerResultWriter` writes in one transaction, because any `legislator` row marks a video done for the speaker queue.

### OCR is skipped on unchanged frames
`BillDetectionProcessor` and `OcrSpeakerExtractor` compare each frame's crop with the last one OCRed (`CropSignature`) and reuse that reading if it looks the same. The thresholds (`PIXEL_THRESHOLD` 15, on more than `CHANGED_SHARE` 3% of the crop) were calibrated by OCRing every frame of the three fixture videos; recalibrate the same way before changing them. Keep comparing with the last frame OCRed, not the previous frame, or chyrons that fade in are missed.

### Image preprocessing doesn't help
Enlarging, inverting and thresholding the crops changed no fixture result: OCR reads every chyron on screen, and the misses are frames without one. Note that `imagescale(..., IMG_BICUBIC)` returns false with GD 2.3.3, so in production `BillTextExtractor` and `SpeakerTextExtractor` fall back to the unscaled crop. The Docker image's bundled GD 2.0.35 *does* scale, so OCR tests there enlarge and production doesn't: check an OCR change on both.

## Matching bills and speakers

### Bills
- Bill numbers start again at 1 each regular session, so `SessionCalendar` decides which bills a video's date can show: introduced by then, and of the session under way, else the last ended, an open one, or the next (prefiled), else the last regular one; a tie is no match. Regular sessions are those begun in January (`sessions.suffix` can't tell).
- A bill number includes its type: HB 1138 is not HJ 1138.
- `BillNumberMatcher`'s prefix corrections ("S8" → SB) apply only to text that doesn't parse as read and has no prefix, trying one that matched a letter first, else the earliest.
- `BillParser` accepts periods after each letter ("S.B. 956"), as the Senate floor writes them. `BillDetectionFixtureTest` checks the parser's output, not just the OCR text. `bin/redo_senate_floor_bills.php` sends Senate floor videos back through bill detection.

### Speakers are matched only to people in office that day
`LegislatorDirectory::matchId()` takes the video's date and chamber and considers only people with a `terms` row covering that date. `people.name` is "Last, First"; `name_formal` is "Glenn R. Davis". Legislators of either chamber are candidates, because they testify before the other chamber's committees. The speaker's title, or else the video's chamber, only settles a tie. A tie it can't settle ("Delegate Scott": Don or Phillip) is no match, not a guess.

`matchIds()` first scores the name as read (`scoreAsRead()`), and only when that finds no one, or a tie, reads it part by part (`scoreByParts()`): words run together, nicknames, garbled surnames. `NameMatcher::foldOcr()` makes letters OCR confuses alike (0/o, |/1/i/l, v/y, rn/m, cl/d). A surname garbled beyond that is matched only within the title's chamber, and only with the first name or a party line ("(R) Hanover") to back it, because staff and witnesses resemble legislators too. Keep that condition when loosening anything.

`HistoricalRawTextLookup` copies a text's past links to new rows, so it counts a past link only if the text resembles the person's surname (`SurnameResemblance`) and the match is possible on the video's date. `bin/repair_speaker_links.php` re-matches stored links to people out of office; `--every-link` re-matches the rest too. It overrules a link whose text could name its person only by chamber, and never unlinks a chyron showing a party and district (pre-2020 chyrons: "Del. Algie T. Howell. Jr. Norfolk (D-90)").

`ChyronNameFixtureTest` matches real production chyrons (`tests/fixtures/chyron-names.yaml`, each with the person it names, or none) against a snapshot of production's roster (`legislator-terms.csv`, December 2026; re-export it when a case needs someone newer). A case the matcher gets wrong is marked `fails_today` and reported incomplete; when a change fixes it, the test fails until the mark is removed.

### Legislators' other names are in people.alternate_names
`people.alternate_names` (JSON) lists a legislator's other names (marriage, say), written like `name` and `name_formal`, each with optional inclusive `date_started` and `date_ended`: `[{"name": "Campbell, Ellen", "name_formal": "Ellen H. Campbell", "date_ended": "2023-04-12"}]`. The dates matter where a name was shared. Read it through `AlternateNames`, which skips what it can't parse. `LegislatorDirectory` treats each name as another term of the person's, `LegislatorResolver` tries those in use on the video's date, and `SurnameResemblance::namesPerson()` accepts any of them. Those queries select `p.*` rather than naming the column, so they work on a database without it.

### Text that isn't a name or a bill
Text that names no one ("Public Testimony", "HAC Analyst", the clerks) is never linked to a legislator, by any path (`NonNameText`). Things that recur where a name or bill would be (banners, rooms, status cards, committee names, the Lieutenant Governor, calendar headings) go in `config/chyron_ignore.yaml` (`ChyronIgnoreList`), never a name; check a change against real texts, as `ChyronIgnoreListTest` does. OCR noise ("EEE") is caught in code.

### Auditing links
`LinkAudit` defines the impossible links: a speaker out of office or not a name, a bill out of play or of another type. `bin/audit_data.php --recent-days=30 --alert` runs every pipeline pass and reports any to Slack; `bin/repair_index_links.php` unlinks them and resolves them again. `bin/audit_data.php --coverage` shows, by month, the share of videos with bills, speakers and transcripts: a parser failing shows there as a fall.

### RawTextResolver sampling
`RawTextResolver::resolveAll()` doesn't try every video with unresolved entries each pass, since most are OCR noise in old videos. `ResolutionSchedule` always tries a video 30 days old or less, or one with unresolved entries written in the last 7 days (detection run again), and an older one with chance 30 / its age in days. It decides in PHP, from `files.date` and the newest unresolved `date_created`, so it runs on SQLite too.

## Transcripts

### Official captions are offset from the audio
Caption times are early or late by an amount that differs from file to file (about −15 minutes to +10 seconds) but holds within a file; House captions seem timed from the gavel. `TranscriptProcessor` asks `CaptionAligner` to measure each file against five two-minute Whisper samples of `files.path`, and shifts the captions when the measurement holds up and is at least 1.5s. Whisper output is never shifted. The result goes in `files.caption_alignment` and `files.caption_offset`, since nothing else records where a transcript came from. `bin/align_transcripts.php` corrects older transcripts in place, keeping speaker matches. The transcript stage also takes archived videos and reads their audio from archive.org, since their S3 copy is in Glacier.

Never align captions against a copy that is another meeting's video: `TranscriptRealigner` checks the copy's length first (`CopyDurationCheck`).

### YouTube captions roll, and WebVTT escapes ">>"
YouTube's automatic captions roll up, so each line appears in three cues. `CaptionParser::unroll()` drops the 10 ms cues and repeated top lines; captions without such cues (Granicus, House, Whisper) are untouched, so a real repeat ("Aye." "Aye.") survives. `CaptionParser::cleanText()` decodes entities and drops the speaker-change mark `>>`. `bin/repair_caption_text.php` (`CaptionTextRepairer`) repairs stored transcripts in place.

Ask yt-dlp for `en-orig`, not `en`: on Senate videos `en` is YouTube's machine translation of `en-orig`, and YouTube answers it with HTTP 429. `VideoDownloadProcessor` and `scripts/fetch_youtube_uploads.sh` fall back to `en` only for videos without `en-orig`, and the script won't upload a video whose captions exist but were refused, since the server would then transcribe it with Whisper at OpenAI's expense.

### Vote tallies
Speech recognition mishears the clerk's tallies ("Eyes 39 knows zero", "I was 35 nose 4"). `TranscriptWriter` corrects them as it writes (`VoteTally`: "Ayes 39, nos 0"), but only a whole tally on one line, an ayes word and number followed by a nos word and number, which is what makes rewriting "as" or "was" safe. Real wording ("noes", "yeas ... nays") and counts over 100 are left alone. `bin/repair_vote_tallies.php` (`VoteTallyRepairer`) corrects stored ones. A Whisper prompt wouldn't help: Whisper sees one only in a piece's first 30 seconds.

### OpenAI budget and cap
- We keep our own monthly budget (`OpenAIBudget`: `MONTHLY_DOLLARS`, or `OPENAI_MONTHLY_BUDGET` if defined); the account's cap on OpenAI is set higher, as a backstop. `OpenAITranscriber`, given the budget, records each request's billed audio in `openai_usage`. Anything constructing an `OpenAITranscriber` should pass the budget, or its spending goes uncounted. Once the month's total reaches the budget, `TranscriptJobQueue::stage($pdo, $budget)` hands out and counts only videos with captions (about $0.06 each, for the alignment samples), leaving those without ($0.36 an hour) uncounted until the month turns. `TranscriptProcessor` throws `OpenAIBudgetReached` (a `NotReadyYet`) for captions that parse to nothing. A month can end a little over budget. `php bin/job_status.php` shows the month's spending.
- OpenAI answers HTTP 429 `insufficient_quota` at the cap. `OpenAIResponse::json()` turns that into `OpenAIQuotaExceeded`, so send OpenAI requests with `'http_errors' => false` and read the reply through it. `bin/generate_transcripts.php` then sets every transcript job aside until the next month UTC (`TranscriptJobQueue::putAllAside()`) and says so in Slack; `php bin/job_status.php --resume=transcript` resumes sooner. Anything that catches alignment errors must rethrow `OpenAIQuotaExceeded`, or a refused sample is taken for captions that can't be aligned.

### Old videos without captions are transcribed on Waldo's Mac
Nothing from before 2020 is transcribed (`TranscriptJobQueue::TRANSCRIBE_FROM`), and uncaptioned videos go to OpenAI only from 2024 on (`OPENAI_WHISPER_FROM`). The older ones (`TranscriptJobQueue::backlog()`) are transcribed free with mlx-whisper on the Mac by `scripts/transcribe_backlog.sh` (`bin/transcribe_backlog.php --local`). The two trade through the bucket (`TranscriptBacklog`), because the instance is usually off and the Mac can't reach the database: each pipeline pass runs `transcribe_backlog.php --sync`, which stores the transcripts under `transcribe-backlog/transcripts/` (`BacklogImporter`), deletes them, and publishes what is still waiting to `transcribe-backlog/backlog.json`. The Mac reads videos only from archive.org, because reading S3 from outside AWS costs $0.09 a GB, so a backlog video waits until it is archived. Downloading takes longer than transcribing, so the next video downloads in a child process (`--fetch`, `AudioPrefetch`) while one is transcribed; downloading two at once wouldn't help, since archive.org gives one client about 1.2 MB/s in all (`ParallelDownloader`). `LocalWhisperTranscriber` splits segments over 200 bytes (`MAX_SEGMENT_BYTES`), because `video_transcript.text` is TINYTEXT.

## Voices are matched to legislators, never shown alone
The `voice` stage (`bin/detect_voices.php`, `src/Analysis/Voice/`) records who is speaking from when to when, in 10-second steps (`voice_turns`), so the website can cut clips where people stop talking. `bin/voice_windows.py`, its only Python, runs SpeechBrain's pretrained ECAPA model and Silero VAD on the CPU, in batches of 8 windows: 16 or more were 50 times slower and took over 3 GB (`tests/python/test_voice_windows.py` holds it there). Their output is kept at `voice/windows/{file_id}.bin`, so no video's audio is read twice.

A stretch names the closest voiceprint of anyone in office that day only at a similarity of at least `VOICE_MIN_SIMILARITY` (0.53), calibrated by listening (`experiments/voiceprint/`): above it, 40 of 41 were right, and staff, witnesses and the public fell below. Raise it rather than lower it. The stage reads lossless audio (`AudioExtractor::extractLossless()`, 16 kHz WAV), never Whisper's 32 kbps MP3, whose voice numbers differ from those the cutoff was calibrated on.

`bin/build_voiceprints.php` rebuilds `voiceprints` at most weekly, from the stored voice numbers and chyron-named turns whose text resembles the linked surname (`EnrollmentTurns`). It then asks for recent videos (60 days) and those without turns to be matched again (`detect_voices.php --rematch`, which reads no audio). While voiceprints are still growing (over 10% more people than the last build) it rematches every video. The Lieutenant Governor and the Senate clerks have voiceprints of their own (`Officials`, negative ids).

Voice turns with no chyron or speaker list behind them must not be shown: the website uses them only to bound turns a chyron or list has named. `voice_turns` and `voiceprints` are defined in richmondsunlight.com's `structure.sql`, copied here for the Docker tests.

## Manual YouTube Upload Pipeline

YouTube videos (House, and Senate from 2025) are fetched on the Mac. `VideoDownloadQueue` skips them, because YouTube cookies expire too fast for server-side yt-dlp:

1. `bin/generate_upload_manifest.php` (every pipeline pass) writes `s3://video.richmondsunlight.com/uploads/manifest.json` (`UploadManifest`): every video with a `youtube_id` and no copy, within the download queue's years.
2. `scripts/fetch_youtube_uploads.sh` on the Mac downloads and uploads them (needs `yt-dlp`, `awscli`, `jq`). It is safe to interrupt and resume: it skips files already uploaded.
3. `bin/process_uploads.php` (every pipeline pass) processes them. One that fails `VideoValidator` goes to `uploads/rejected/`.

Videos whose server download failed, back when the server tried, have a YouTube player in `files.html` (`VideoDownloadProcessor` still writes one if yt-dlp fails) so the site has something to play. That player is not a copy, so `UploadManifest` lists those videos too.

`PendingWork`, given an S3 client, counts staged uploads (`StagedUploads`), so rs-machine starts the large instance for them. Only an upload whose `files` row still lacks a copy counts, which is why rejected ones are moved out of `uploads/`. rs-machine's role may list `uploads/` only (`terraform/rs_machine.tf`).

If downloads are throttled to ~2–3 MiB/s, YouTube's nsig extraction has failed: run `yt-dlp -U`.
