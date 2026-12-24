# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

See `AGENTS.md` for full architecture and design documentation. This file records Claude-specific guidance and session learnings.

## Commands

```bash
# Run all tests (recommended — ensures ffmpeg available)
./docker-tests.sh

# Run tests natively
./includes/vendor/bin/phpunit

# Run a single test file
./includes/vendor/bin/phpunit tests/Scraper/SenateYouTubeScraperTest.php --display-warnings

# Install Composer dependencies (installs to includes/vendor/, not vendor/)
composer install
```

## Key Gotchas

### JSON_PRETTY_PRINT and LIKE patterns
`VideoImporter` stores `video_index_cache` with `JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES`, which writes `"key": "value"` (space after colon). Any SQL `LIKE` pattern matching against `video_index_cache` must include the space:

```php
// CORRECT
'%"youtube_id": "' . $youtubeId . '"%'

// WRONG — matches nothing
'%"youtube_id":"' . $youtubeId . '"%'
```

### video_index.ignored flag
`video_index.ignored` is `'y'`/`'n'`. Job queues insert placeholder rows with `ignored='y'` before work begins. **Every query that selects from `video_index` for processing should add `AND ignored != 'y'`** — otherwise placeholders are processed as real data.

Two kinds of `ignored='y'` rows exist, distinguished by `raw_text`:
- `raw_text='/pending'` — a transient claim marker inserted at fetch time. Released by `bin/reset_stale_claims.php` once older than `STALE_CLAIM_MAX_AGE_HOURS` (default 3h), so an interrupted job is retried.
- `raw_text='/none'` — a permanent "stage ran, found nothing" sentinel. It satisfies the queue's `NOT EXISTS` check so the video is not re-processed forever.

Both must be excluded from any query that reads `video_index` as real results.

### Every files row needs a slug
`files.slug` (four random characters; see `VideoSlug`) identifies each video in its URL on the website (`/video/{slug}/`). `VideoImporter` gives every row it inserts a slug, and tries another if one is taken. Any other code that inserts into `files` must do the same: the column is `NOT NULL` in production. `bin/backfill_slugs.php` gave existing rows slugs. The website makes slugs the same way (`Video::new_slug()`); keep the two alike.

### S3KeyBuilder and NULL committee_id

`S3KeyBuilder::build()` takes the file ID as its fourth argument and puts it in the key (`chamber/floor/YYYYMMDD-<id>.mp4`). Always pass it. Without it, every video with an unresolved committee on one day gets the same key, and they overwrite each other; that happened in production. `capture_directory` is written once by `ScreenshotGenerator` and must never be moved or recomputed.

The overwritten copies were screenshotted and read before anyone noticed, so some videos list another meeting's bills and speakers even where their copy is now right: 18633, the 2026-02-13 floor session, carried that day's Rehabilitation and Social Services index. `find_mismatched_copies.php` measures only the copy there now and can't see that; `bin/find_copied_indexes.php` (`CopiedIndexFinder`) compares each video's index with those of others the same day. In December 2026 it found 23 videos from January to March 2026 sharing an index with another meeting, and 21 meetings stored twice (an old record and a newer import, same length and index), which it only lists.

### MySQL utf8mb3 and 4-byte Unicode
The `webvtt` column (and others) uses `utf8mb3`, which rejects 4-byte Unicode sequences (emoji, supplementary characters) and null bytes. Strip them before inserting:

```php
$captionContents = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $captionContents);
```

### SenateYouTubeScraper title format
Real Senate YouTube titles use `"Senate of Virginia: {body} on YYYY-MM-DD [Status]"` format with colon separators. `extractCommitteeFromTitle()` handles this and falls back to the older dash-separated format.

### files.capture_rate means source frames per screenshot
The website (`class.Video.php` in richmondsunlight.com) reads `capture_rate` as the number of source video frames between screenshots, and lays out the "By Time" thumbnails from `fps` and `capture_rate`. Screenshots are taken at one per second, so `ScreenshotGenerator` writes the video's rounded frame rate. Do not write a fixed value: a fixed 60 on 30 fps video made every thumbnail come from half its labelled time. A video without `fps` gets no "By Time" tab; `php bin/repair.php --stage=metadata` fills it in.

### Speaker OCR reads one line
`SpeakerNameOcrEngine` runs Tesseract with `--psm 7` (a single line of text), so each speaker region in `config/chyron_regions.yaml` must cover only the name line. When the House floor region also took in the district line, OCR read none of the House names. `SpeakerDetectionFixtureTest` runs the production speaker classes, so check a region change with it. (Bill OCR uses `TesseractOcrEngine`, `--psm 6`.)

The Senate committee crop is a wide strip, so when a meeting shows a presentation it reads a line of the slide. `SpeakerNameParser` rejects anything over 50 characters (`MAX_LENGTH`) as not a name, and `SpeakerResultWriter` writes in one transaction: any `legislator` row marks a video done for the speaker queue, so a write that failed partway left it unfinished for good.

### Speakers are matched only to people in office that day
`LegislatorDirectory::matchId()` takes the video's date and chamber, and considers only people with a `terms` row covering that date. Until December 2026 it compared every name with everyone who had ever served, by `similar_text` over 60%, and assumed `people.name` was "First Last" (it is "Last, First"; `name_formal` is "Glenn R. Davis"). So a 2025 chyron reading "DAVID LEVY" became Glenn Davis, out of office since 2024, and the website's clip player put it on his page. Legislators of either chamber are candidates, because they testify before the other chamber's committees; the speaker's title, or else the video's chamber, only settles a tie. A tie it can't settle ("Delegate Scott": Don or Phillip) is no match, not a guess. `bin/repair_speaker_links.php` re-matches stored rows linked to someone out of office.

Wrong links to people *in* office outlast the rewrite, because nothing re-matches them and `HistoricalRawTextLookup` copies a text's past links to its new rows. Re-matching every stored link in December 2026 found about 1,000 linked to the wrong legislator ("WILLIAMS GRAVES" as Wren Williams, "Senator McWaters" as Frank Wagner), committee staff on the House microphone label linked to legislators ("Paules" as Wren Williams, "Hatcher" as Vivian Watts), and "Delegate Cole" always Josh Cole. So the history lookup now counts a past link only if the text resembles the person's surname (`SurnameResemblance`), and `repair_speaker_links.php --every-link` re-matches links to people in office too. The matcher read pre-2020 chyrons ("Del. Algie T. Howell. Jr. Norfolk (D-90)") badly when that was written, picking Daniel Marshall for "Robert G. Marshall", so the repair overrules a link whose text could name its person only on the chamber, and never unlinks a chyron showing a party and district.

`ChyronNameFixtureTest` matches real chyrons from production (`tests/fixtures/chyron-names.yaml`, each with the person it names, or none) against production's roster (`legislator-terms.csv`, a snapshot of `people` and `terms` from December 2026: re-export it when a case needs someone newer). Cases today's matcher gets wrong carry `fails_today` and are reported incomplete; when a change fixes one, the test fails until the mark is removed. None is left.

### Legislators' other names are in people.alternate_names
A legislator can be known by more than one name: Ellen H. Campbell married and is now Ellen H. McLaughlin, and Emily M. Brewer is now Emily M. Jordan. `people.alternate_names` (JSON, defined in richmondsunlight.com's `structure.sql`) lists those names, written like `name` and `name_formal`, each with optional `date_started` and `date_ended` (inclusive) for when it was in use: `[{"name": "Campbell, Ellen", "name_formal": "Ellen H. Campbell", "date_ended": "2023-04-12"}]`. The dates matter where a name was shared: while Ellen was a Campbell, "Delegate Campbell" could be her or Jeff Campbell, and after, only him. Read it through `AlternateNames`, which skips what it can't parse. `LegislatorDirectory` matches each alternate name as another term of the person's, for the dates it was in use; `LegislatorResolver` tries those in use on the video's date; and everything that checks a link against the person's surname (`SurnameResemblance::namesPerson()`: the history lookup, `SpeakerLinkRepairer`, voiceprint enrollment) accepts any of their names. Those queries select `p.*` rather than naming the column, so they work on a database without it. The two dates above are placeholders: the last day each old name is known to appear on a chyron.

`matchIds()` first scores the name as read (`scoreAsRead()`), and only when that finds no one, or a tie, reads it part by part (`scoreByParts()`): words run together, nicknames among the first names, garbled surnames. `NameMatcher::foldOcr()` makes the letters OCR confuses alike (0/o, |/1/i/l, v/y, rn/m, cl/d), so any number of them can be wrong. A surname garbled beyond that is matched only within the title's chamber, and only with the first name or a party line ("(R) Hanover") to back it, because staff and witnesses resemble legislators too. Keep that condition when loosening anything.

### Bills are found by the video's date, not its session
Bill numbers start again at 1 each regular session. `RawTextResolver` once looked bills up only in the session whose dates contained the video's: reconvened sessions (April) and interim meetings fall in none, so their bills were never linked, and six reconvened sessions had theirs linked to 2019's bills, by code no longer around. `SessionCalendar` now decides which bills a video on a date can show: introduced by then, and of the session under way, else the last ended, an open one, or the next (prefiled), else the last regular one; a tie is no match. Regular sessions are the ones begun in January: `sessions.suffix` can't tell (before 2013 or so regular sessions are suffix 1). People are matched by the date too (`LegislatorResolver`, `HistoricalRawTextLookup`), and the history lookup counts only past matches possible on that date.

A bill's number includes its type: `BillResolver` compared only digits, so HB 1138 became HJ 1138 (15,473 rows). `BillNumberMatcher`'s prefix corrections rewrote digits inside correct numbers ("SB 131" became HB 1); they now apply only to text that doesn't parse as read and has no prefix, and one that matched a letter ("S8", "HE"), else the earliest, is tried first: in list order "H3 → HB" took the "131" of "S8 1311", and `LinkAudit` called the right link to SB 1311 the wrong type. Text that names no one ("Public Testimony", "HAC Analyst", the clerks) is never linked to a legislator (`NonNameText`), by any path. What recurs in the name chyrons's or bill number's place but is neither (banners, rooms, status cards, committee names, the Lieutenant Governor, calendar headings) is listed in `config/chyron_ignore.yaml` (`ChyronIgnoreList`); add to it there, never a name, and check a change against production's texts, as `ChyronIgnoreListTest` does with real ones. OCR noise ("EEE", "A EE") is caught in code.

`LinkAudit` defines the impossible links (speaker out of office or not a name, bill out of play or of another type). `bin/audit_data.php --recent-days=30 --alert` runs after resolution in every pipeline pass and logs any to Slack; `bin/repair_index_links.php` unlinks them and resolves them again. `bin/audit_data.php --coverage` shows, by month, the share of videos with bills, speakers and transcripts: a parser failing shows there as a fall.

### House speaker lists can begin before the recording
The House site lists each speaker with a wall-clock time, and `SpeakerTimeline` measures them from the recording's start (`media_start`, else `actual_start`). Some lists open with entries made before the recording began, up to three hours before. Until December 2026 a start later than the first entry was thrown out for that entry, which put 105 House videos' speakers late, 86 of them past the end of the video. Now a start is thrown out only if it is after every entry or would put one past the end (`duration_seconds`), and entries from before the start are left out (`SpeakerTimeline::offset()`). `bin/reindex_speaker_times.php` re-indexes the stored ones.

### Senate floor bills are written "S.B. 956"
`BillParser` accepts a period after each letter. Until November 2026 it did not, so Tesseract read every Senate floor bill correctly and the parser dropped them all; `BillDetectionFixtureTest` checked the OCR text, not the parser's output, so nothing failed. It now checks what the parser finds. `bin/redo_senate_floor_bills.php` sends those videos back through bill detection.

Preprocessing the crops (enlarging, inverting, black-and-white thresholding) was measured on every fixture chyron in November 2026 and changed no result: OCR reads every chyron on screen, and the misses are frames without one.

### OCR is skipped on unchanged frames
`BillDetectionProcessor` and `OcrSpeakerExtractor` compare each frame's crop with the last one OCRed (`CropSignature`) and reuse that reading when it looks the same. The thresholds (a pixel moving by more than 15, on more than 3% of the crop) were calibrated by OCRing every frame of the three fixture videos: bills came out identical, every speaker was found. Recalibrate the same way before changing them, and keep comparing with the last frame OCRed rather than the previous frame, or chyrons that fade in are missed.

### Our own files are read from S3, never through video.richmondsunlight.com
`video.richmondsunlight.com` is Cloudflare in front of CloudFront in front of the bucket, and CloudFront bills for every byte. Workers downloading whole videos that way ran up about 700 GB of CloudFront transfer in October 2026, while reading from the bucket within AWS is free. So give `ScreenshotGenerator`, `AudioExtractor` and `InternetArchiveUploader` a `BucketReader`, which downloads our videos from the bucket (and gives ffmpeg presigned S3 URLs for `extractWindows()`), falling back to HTTPS only if S3 fails. `files.path` holds the literal key, `+` and `%` included, so `BucketReader::keyFor()` decodes nothing. `bin/align_transcripts.php` is left without one, because it may run outside AWS.

### Old videos are deliberately not downloaded
`VideoDownloadQueue` downloads floor sessions from 2020 on (`FLOOR_FROM`) and committee and subcommittee meetings from 2024 on (`COMMITTEES_FROM`), judged by `event_type` in `video_index_cache`. Older rows waiting with a source URL are expected, not stuck; see README.md, "Which videos are processed", for why. Every video downloaded costs S3 storage and two screenshot PUTs per second of video, which is what drove the October 2026 S3 bill (Cost Explorer, grouped by usage type and operation, showed it). Once archived, a video's S3 copy is moved to Glacier Instant Retrieval (`ColdStorage`), so don't read archived videos from S3 in bulk: retrieval costs $0.03 a GB.

### Screenshots are read from S3, in batches
Give `ScreenshotFetcher` the S3 client: it then reads frames straight from the bucket instead of through Cloudflare (slower, and the source of the 500/502 errors). Stages call `prefetch()` with the next batch of frames (`PREFETCH_CONCURRENCY`) and then `fetch()` each one; a frame that failed to prefetch is fetched again on its own, so errors surface as before. AWS `CommandPool` callbacks receive the command's position, not the generator's key. Give `ScreenshotManifestLoader` the S3 client too: from mid-December 2026 Cloudflare answered every `.json` (and `.mp4`, `.vtt`, `.xml`) on `video.richmondsunlight.com` with its "you have been blocked" 403, so every bill and speaker job failed loading its manifest over HTTPS.

### The House left Sliq in December 2026
The House's video site is now `video.house.virginia.gov`, whose videos are on the House's official YouTube channel. Sliq's listing (`sg001-harmony.sliq.net`) answers 404 and its video server (`sg001-harmony01.sliq.net`) doesn't answer at all. `HouseVideoSiteScraper` reads the new site (Sliq's `HouseScraper` was removed in December 2026; records it made remain, with wall-clock times that `SpeakerTimeline` measures): the listing gives each meeting's date, title, length in whole minutes, category and room, and each meeting's page its start and end and its timeline, speakers and bills at seconds into the video (`speakers` and `agenda`, with `HH:MM:SS` times, which `MetadataIndexer` takes as they are). Pages made from about mid-2026 on mark each tag as a speaker; older ones list "chapters" of speakers, bills and headings ("Memorial Resolutions") together; bills and headings go in `agenda`. A tag with a comma is a person ("HAC Analyst, Andrea Peeks"); one without lowercase letters ("JOINT ASSEMBLY") or in the floor's vocabulary ("HB 3rd Uncontested", "Morning Hour") is a heading: until December 2026 those were stored as speakers. Bill detection records, beside whatever OCR reads, the bill tagged as under way at each frame (`AgendaExtractor`; "HJR 317" is HJ 317): from its tag until the next tag of any kind, since each patron is tagged just before their bill and the banner is down between bills, and for at most 15 minutes. Until December 2026 it read only `AgendaTree`, which nothing stored, and took the closest bill, even one not yet taken up. The House committee speaker crop was moved below the bill banner then: the old one read about half of the site's tagged speakers, at 480p as at 720p. Its records have `source` `house-youtube`, and `youtube_id` and `video_id` (how rs-machine and the pipeline tell records already seen; without it every House video looked new on every check).

House videos are therefore downloaded as the Senate's YouTube videos are: `UploadManifest` lists every video with a `youtube_id` and no copy, and `scripts/fetch_youtube_uploads.sh` fetches them on the Mac, with the House's broadcast captions (subtitle tracks "CC1" and "DTVCC1"; it prefers the one without per-letter timing). `bin/process_uploads.php` indexes the speakers in a video's metadata, as the download stage does, and uses captions kept there when none were uploaded. Some 2026 videos on the site are 480p.

House videos imported from Sliq and never downloaded (20, from January to March 2026) are matched to their YouTube copies by `bin/match_sliq_copies.php` (`SliqCopyFinder`): by date and length, the title settling only between meetings of about the same length. `--apply` points a match at its copy (`files.path`, and `youtube_id` and `sliq_video_url` in `video_index_cache`, keeping the Sliq speakers) and records its YouTube ID in `video_sources`, so the scraper doesn't import it again. House videos downloaded from Sliq whose copy is another meeting's (29 in December 2026, mostly days with two floor sessions sharing one archive item) can't be requeued, since a requeue downloads from the source again: `WrongCopyRepair` leaves Sliq videos for a person, and `match_sliq_copies.php --wrong-copies=<IDs>` matches them by Sliq's listed length (never `files.length`, the wrong copy's) and, with `--apply`, also discards what was read from the wrong recording (`VideoRequeuer`).

Sources are scraped through `SourceScrapes`, which reports one that fails (level 5, to Slack) and goes on with the others. Before that, the House's 404 also stopped Senate videos from being imported. rs-machine does the same with its own `RsMachine\VideoSources`, because it too stopped at the 404, and launched no processor.

### Official captions are offset from the audio
Caption times are early or late by an amount that differs from file to file (from about −15 minutes to +10 seconds) but holds steady within a file. So `TranscriptProcessor` asks `CaptionAligner` to measure each file's captions against five two-minute Whisper samples of `files.path`. When the measurement holds up and is at least 1.5s, it shifts them before writing. Whisper output is never shifted. The result is recorded in `files.caption_alignment` and `files.caption_offset`, because `TranscriptWriter` overwrites `files.webvtt` and nothing else records where a transcript came from. `bin/align_transcripts.php` corrects transcripts stored before this. Shifting rows in place keeps their `legislator_id` and `new_speaker`, and `video_index` times come from the frames, so speakers need no reprocessing. The transcript stage also takes archived videos, and reads their audio from archive.org, since their S3 copy is in Glacier.

House captions appear to be timed from the gavel, not from the start of the recording, which explains the large early House offsets (file 15141: 701s early against its sliq.net source).

Never align captions against a copy that is another meeting's video. `TranscriptRealigner` checks the copy's length against the source record's `duration_seconds` (`CopyDurationCheck`), and `bin/find_mismatched_copies.php` lists every copy that fails that check. Senate `duration_seconds` is only to the minute, and records scraped before 2026-10 are whole hours: `SenateScraper` dropped the minutes (`&nbsp;` became U+00A0, which `\s` does not match without `/u`).

### YouTube captions roll, and WebVTT escapes ">>"
YouTube's automatic captions (Senate videos from 2025 on, fetched by yt-dlp) show two lines and roll up, so each line appears in three cues: as a cue's new bottom line, in a 10 ms cue of its own, and as the next cue's top line. `CaptionParser::unroll()` drops the fleeting cues and the repeated top lines; captions without fleeting cues (Granicus, House, Whisper) are untouched, so a real repeat ("Aye." "Aye.") survives. Their text also escapes the speaker-change mark `>>` as `&gt;&gt;`, which the website escaped again; `CaptionParser::cleanText()` decodes entities and drops `>>`. Until November 2026 neither was done, and every YouTube transcript was stored with each line three times: `bin/repair_caption_text.php` repairs stored transcripts in place (`CaptionTextRepairer`), keeping the website's speaker matches on the rows it keeps.

Speech recognition mishears the clerk's vote tallies ("Eyes 39 knows zero", "As 12 noes, three", "I was 35 nose 4"), about 4,700 stored lines in December 2026. `TranscriptWriter` corrects them as it writes (`VoteTally`: "Ayes 39, nos 0"), but only a whole tally on one line, an ayes word and number followed by a nos word and number, which is what makes rewriting "as" or "was" safe. Real wording ("noes", "yeas ... nays", "NOS ONE") and counts over 100 are left alone. `bin/repair_vote_tallies.php` corrects stored transcripts in place (`VoteTallyRepairer`), keeping speaker matches. A Whisper prompt would not help: without its previous text, Whisper sees a prompt only in a piece's first 30 seconds.

Ask yt-dlp for `en-orig`, not `en`. On Senate videos, `en` is YouTube's machine translation of the `en-orig` speech recognition track (same text), and from November 2026 YouTube answered HTTP 429 to every request for it, from any IP address, signed in or not, with or without a PO token. Other videos' `en` still downloaded, so the 429 looked like a rate limit. `VideoDownloadProcessor` and `scripts/fetch_youtube_uploads.sh` fall back to `en` only for videos without `en-orig`, and the script won't upload a video whose captions exist but were refused, since the server would then transcribe it with Whisper at OpenAI's expense.

### Our OpenAI budget comes before OpenAI's cap
We keep our own monthly budget (`OpenAIBudget`: `MONTHLY_DOLLARS`, or `OPENAI_MONTHLY_BUDGET` if defined), and the account's spending cap on OpenAI is set higher, as a backstop. `OpenAITranscriber`, given the budget, records each request's audio (`duration` in the reply; OpenAI bills by it) in `openai_usage`. Once the month's total reaches the budget, `TranscriptJobQueue::stage($pdo, $budget)` hands out and counts only videos with captions, which cost about $0.06 each, and leaves those without, $0.36 an hour, uncounted until the month turns, so `PendingWork` doesn't start the instance for them. Captions that parse to nothing would mean a full transcription, so `TranscriptProcessor` then throws `OpenAIBudgetReached` (a `NotReadyYet` until next month, for that job only). Captioned videos and the request that crosses the line still spend, so a month can end a little over budget. Anything constructing an `OpenAITranscriber` should pass the budget, or what it spends goes uncounted. `php bin/job_status.php` shows the month's spending.

### OpenAI's spending cap is a wait, not a failure
OpenAI answers HTTP 429 `insufficient_quota` once the monthly spending cap is reached. `OpenAIResponse::json()` turns that into `OpenAIQuotaExceeded` (a `NotReadyYet` for every job), so send OpenAI requests with `'http_errors' => false` and read the reply through it. Every transcript job needs OpenAI (Whisper, or the five alignment samples), so `bin/generate_transcripts.php` then sets them all aside (`TranscriptJobQueue::putAllAside()`) until the start of next month UTC, which keeps `PendingWork` from starting the instance for them, and says so in Slack. To resume sooner after raising the cap: `php bin/job_status.php --resume=transcript`. Anything that catches alignment errors must rethrow `OpenAIQuotaExceeded`: before this was handled, a refused sample was taken for captions that cannot be aligned, and they were stored as `unaligned`, never to be measured again.

### Old videos without captions are transcribed on Waldo's Mac
Nothing from before 2020 is transcribed (`TranscriptJobQueue::TRANSCRIBE_FROM`). A video with captions costs OpenAI about $0.06 (the five timing samples); one without costs $0.36 an hour of video, because Whisper transcribes all of it. Those made almost all of the $78 OpenAI bill of October–November 2026, and the queue still held $262 of them from 2018–2023. So the transcript stage sends uncaptioned videos to OpenAI only from 2024 on (`OPENAI_WHISPER_FROM`). The older ones (`TranscriptJobQueue::backlog()`) are transcribed for free with mlx-whisper on the Mac, by `scripts/transcribe_backlog.sh` (`bin/transcribe_backlog.php --local`). The two trade through the bucket (`TranscriptBacklog`), because the instance is off most of the time and the Mac can't reach the database: every pipeline pass runs `transcribe_backlog.php --sync`, which stores the transcripts the Mac has left under `transcribe-backlog/transcripts/` (`BacklogImporter`), deletes them, and publishes the list still waiting to `transcribe-backlog/backlog.json`. The Mac reads them only from archive.org: reading our S3 copy from outside AWS costs $0.09 a GB, and the archive stage would then pay that again to send the video to the archive. So a backlog video waits until it has been archived. `LocalWhisperTranscriber::transcribe()` splits segments longer than 200 bytes at their words, because `video_transcript.text` is TINYTEXT and `TranscriptWriter` cuts what doesn't fit.

### The instance is not always four CPUs
rs-machine (`cron/start_video_processor.php`) launches each run as a fresh instance from the launch template (`terraform/`), on Spot when it can (`RsMachine\VideoProcessorLauncher`), and picks its type (`RsMachine\VideoProcessorSize`): a c7a.xlarge when download, screenshot, bill or speaker work is waiting or new videos were found, otherwise a t3a.medium (2 vCPU, 4 GiB). In November 2026 the c7a.xlarge ran 10 to 12 hours a day at 0.5% CPU doing only archive uploads. A Spot instance can be reclaimed by AWS mid-run, with two minutes' warning; its claimed jobs are retried once they go stale. A run started small stays small, so anything the pipeline imports during it is processed on two CPUs. The CloudWatch agent (`deploy/cloudwatch-agent.json`, installed by `deploy/provision.sh`) reports memory and disk use, by instance type, under the `CWAgent` namespace.

### Software belongs in provision.sh, not deploy.sh
Disposable instances start from a Packer image (`image/video-processor.pkr.hcl`) built with `deploy/provision.sh` and marked with `/etc/rs-video-processor-image`, and `deploy.sh` skips provisioning when that file exists. So a package or tool added to `deploy.sh` never reaches them: add it to `provision.sh` and rebuild the image. Anything copied onto an instance by hand is lost when it terminates; files it needs at boot come from the deploy bundle or the deploy bucket (the YouTube cookies do). Pipeline output is read in CloudWatch Logs (`/rs-video-processor/pipeline`), since the journal goes with the instance.

### GD cannot scale with IMG_BICUBIC
`imagescale(..., IMG_BICUBIC)` returns false with GD 2.3.3, so the 3x enlargement in `BillTextExtractor` and `SpeakerTextExtractor` never happens; they fall back to the unscaled crop. Measured on the fixture frames, enlarging (with `IMG_BILINEAR_FIXED`) made no difference to accuracy, so it has been left alone. Don't assume the enlargement is happening. The Docker test image's PHP has GD's bundled 2.0.35, which *does* scale with `IMG_BICUBIC`, so OCR tests there enlarge and production doesn't: check an OCR change on both. On the House's 2026 committee chyrons (December 2026), enlarging helped green-on-black chyrons and hurt white ones, 37 of 44 either way.

### Internet Archive captions must share the video's name
The archive's player shows captions only when the caption file has the same name as the video (`myvid.mp4` with `myvid.en.vtt`). `ia upload` names each file in the item after the local file, so `InternetArchiveUploader` uploads `{identifier}.mp4` and `{identifier}.en.vtt` (or `.en.srt`). Uploads before November 2026 used random temporary names (`ia_video_….mp4`, `ia_vtt_….vtt`), so their captions don't show. Renaming the caption file to match the video was confirmed to fix that (rs-house-20260309-house-session). `bin/fix_archive_caption_names.php` renames them.

Videos are archived once downloaded and screenshotted, without waiting for a transcript or captions (some never get them); the transcript stage then reads them from archive.org. Captions that change after a video is archived are sent by the `archive_captions` stage (`bin/sync_archive_captions.php`, `ArchiveCaptionUploader`), under the same video-matching name. Anything that writes `files.webvtt` for a video that may be archived must call `ArchiveCaptions::requestIfArchived()` in the same transaction; `TranscriptWriter` and `TranscriptRealigner` do. Captions are sent only once their timing has been checked (`ArchiveCaptions::sendable()`: `caption_alignment` is set).

### Job state lives in video_jobs

Do not add a new "is this pending?" query anywhere. Ask the queue class (`countPending()`) or `PendingWork`. Do not write a worker loop by hand; use `StageRunner`, which counts attempts and records failures in `video_jobs` through `JobLedger`.

A stage waiting on someone else throws `NotReadyYet`: `StageRunner` then puts the job aside as `waiting` without using an attempt. The instance runs only on demand (rs-machine starts it when `PendingWork` counts anything), so a waiting job is left out of `countPending()` (`JobLedger::notWaitingSql()`) but still handed out by `fetch()`: it is checked on a run that is happening anyway, never one started for it. The archive stage does this until the Internet Archive lists the uploaded MP4, and keeps `files.path` on S3 meanwhile, because the website plays `files.path` directly and an `archive.org/details/` page is not a video. A later try asks the archive before uploading, since the identifier (`IdentifierBuilder`) is fixed. `bin/upload_archive.php` checks the waiting uploads first (`ArchiveJobQueue::WAITING`) and doesn't count them against `--limit`, which applies to new uploads (`NOT_WAITING`) only: counted together, as from late October 2026, the checks took half of every run's places, and archiving slowed from about 25 videos a day to 7. When the archive turns an upload away for the request rate ("total_tasks_queued exceeds global_limit": its own task queue is full), that is a wait too, of an hour, with `everyJobWaits` set, so `StageRunner` stops the run rather than download more videos the archive will refuse. The archive being down is handled the same way, with a half-hour wait: a 5xx or 429 from its metadata API, no reply, or its "Temporarily Offline" page instead of JSON. Ask the metadata API through `ArchiveMetadata::fetch()`, which throws that wait, rather than with a Guzzle call of its own.

Before uploading, `InternetArchiveUploader` measures the copy against the source record's `duration_seconds` (`CopyDurationCheck::fits()`) and refuses one of another length; it likewise passes over an MP4 already in the item that the archive lists as another length, and prefers the one named after the identifier. Until 2026-10 one video's S3 copy could overwrite another's, and the archive stage uploaded whatever it found: 51 items hold another meeting's recording. `bin/find_mismatched_copies.php --requeue --apply` sends such videos through the pipeline again (`WrongCopyRepair` decides which, `VideoRequeuer` resets them).

Most stages' jobs exist for every video their queue matches. `archive_captions` jobs exist only on request: `JobLedger::request()` writes a `pending` row, starting afresh even over a `done` or `failed` one, and no row means nothing to send.

New SQL in `src/` must run on SQLite as well as MariaDB, because the unit tests use SQLite: no `NOW()`, no `ON DUPLICATE KEY`. `tests/Integration/MariaDbQueueTest.php` runs the queues on MariaDB, inside Docker only.

### video_index.raw_text must stay indexed
`HistoricalRawTextLookup` looks up every entry the resolvers can't match by `raw_text`, and nearly all of them are OCR noise that never matches. Without the `raw_text` key on `video_index`, each lookup scanned the whole table (`EXPLAIN`: type ALL, about 4.2 million rows) and took over a second on the database: in November 2026 the "Resolving raw text" step ran five hours, retrying 12,378 entries to resolve 2, with the instance idle, until the 8-hour service timeout ended the run. A slow pipeline step with low CPU on the instance is the database working, not the instance.

### Voices are matched to legislators, never shown alone
The `voice` stage (`bin/detect_voices.php`, `src/Analysis/Voice/`) records who is speaking from when to when, by voice, in 10-second steps (`voice_turns`), so the website can cut clips where people stop talking rather than guess. `bin/voice_windows.py` is its only Python: SpeechBrain's pretrained ECAPA model and Silero VAD, unchanged, on the CPU. They give each video's per-second speech marks and per-window voice numbers. Those are kept at `voice/windows/{file_id}.bin` in the bucket, so nothing reads a video's audio twice. Everything else is PHP.

A stretch names the closest voiceprint of anyone in office that day only at a similarity of at least `VOICE_MIN_SIMILARITY` (0.53). That cutoff came from two rounds of listening to committee stretches in December 2026 (`experiments/voiceprint/`): above it, 40 of 41 were right, and staff, witnesses and the public fell below it. Raise it rather than lower it.

`bin/build_voiceprints.php` rebuilds the voiceprints (`voiceprints`) at most weekly. It learns them from the voice numbers kept in the bucket and the chyron-named turns, using only chyron rows whose text resembles the linked surname (`EnrollmentTurns`, `SurnameResemblance`). It then asks only for recent videos (60 days) and those with no turns to be matched again (`detect_voices.php --rematch`, which reads no audio). Matching everything again each week would keep the instance busy for hours. The exception is while the voiceprints are still growing (more than 10% more people than the last build, as in the first weeks): then every video is matched again, or those matched against the first few voiceprints would keep turns made without most legislators.

The stage reads lossless audio (`AudioExtractor::extractLossless()`, 16 kHz WAV), never Whisper's 32 kbps MP3: the MP3's voice numbers differ from those the cutoff was calibrated on (median cosine 0.925 against 1.000), so 0.53 would not mean what was listened for. `bin/voice_windows.py` runs the model in batches of 8 windows. On the CPU, 16 or more were 50 times slower and took over 3 GB (measured December 2026); `tests/python/test_voice_windows.py` holds it there.

The Lieutenant Governor and the Senate clerks have voiceprints of their own (`Officials`, negative ids) so their voices aren't pinned on senators.

Voice turns with no chyron or speaker list behind them must not be shown until checked. The website uses voice turns only to bound turns a chyron or list has already named. Both tables are defined in richmondsunlight.com's `structure.sql`, copied here for the Docker tests.

## Manual YouTube Upload Pipeline

When the server's `yt-dlp` cookie authentication fails for Senate videos:

1. Server generates `s3://video.richmondsunlight.com/uploads/manifest.json` via `bin/generate_upload_manifest.php` (runs automatically in pipeline)
2. Local machine downloads and uploads via `scripts/fetch_youtube_uploads.sh` (requires `yt-dlp`, `awscli`, `jq`)
3. Server processes staged files via `bin/process_uploads.php` (runs automatically in pipeline)

When yt-dlp fails on the server, `VideoDownloadProcessor` stores a YouTube player in `files.html` so the site has something to play, and the download queue then skips the video. That player is not a copy: `UploadManifest` lists those videos too, under the download queue's years. Until December 2026 it didn't, and 39 Senate videos, most refused by YouTube's bot detection in February and March 2026, were never downloaded, screenshotted or read for bills and speakers.

The shell script is safe to interrupt and resume — it skips already-uploaded files by checking `aws s3 ls`.

`PendingWork`, given an S3 client, counts staged uploads under `uploads` (`StagedUploads`), and rs-machine passes one and starts the large instance for them. Until December 2026 nothing counted them, so an upload waited, sometimes a day, for other work to start the instance. Only an upload with a `files` row still waiting for a copy counts, and `process_uploads.php` moves one that fails `VideoValidator` to `uploads/rejected/`, because anything left in `uploads/` that counts would start the instance on every check. rs-machine's role may list `uploads/` only (`terraform/rs_machine.tf`).

If downloads are throttled to ~2-3 MiB/s, YouTube's nsig extraction has failed. Fix with `yt-dlp -U`.

## RawTextResolver Sampling

`RawTextResolver::resolveAll()` doesn't try every video with unresolved entries on every pass, because most of those entries are OCR noise in old videos that will never match. `ResolutionSchedule` decides: a video is always tried while it is 30 days old or less, or has unresolved entries written in the last 7 days (detection run again on it); an older one is tried with chance 30 / its age in days. The decision is made in PHP, from each video's `files.date` and its newest unresolved `date_created`, so it runs on SQLite too.

Until December 2026 only the video's date counted, in SQL (`RAND() < 30.0 / DATEDIFF(NOW(), f.date)`). Bill detection was then run again on January–March 2026 videos, and about 80,000 new bill rows, which the resolver links, sat unlinked: each pass tried each of those videos about one time in ten.
