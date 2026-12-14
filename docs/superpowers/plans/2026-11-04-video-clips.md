# Shareable Video Clips Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every speech and debate in 2020-on video gets a stored clip with a stable `/video/clip/{hash}/` page, topic collections get pages built live from those clips, and the 2008–2020 clips keep working beside them.

**Architecture:** rs-video-processor gains a `clips` stage (off by default) that rebuilds one video's pipeline rows in `video_clips` from its resolved `video_index` rows and its `video_transcript` lines, keeping row ids across rebuilds and retiring rows it no longer finds. richmondsunlight.com gains the schema change, a `Clip` class, the speech/debate page, the topic collection page, links from bill and legislator pages, and an admin view; every existing reader of `video_clips` skips retired rows.

**Tech Stack:** PHP 8 (processor: PHPUnit on SQLite, MariaDB in Docker; website: PHP 8.4 in `rs_web`, PHPUnit integration tests on the local Docker MariaDB), mysqli on the website, PDO in the processor.

**Spec:** `docs/superpowers/specs/2026-11-04-video-clips-design.md` (rs-video-processor). Read it before each task.

## Global Constraints

- **Never commit or push**, in any repo. Waldo commits. Each task ends at a checkpoint instead of a commit.
- **Never write to production** (DB, S3, Internet Archive). Local Docker databases only.
- **Never use the word "reel"**: not in page text, URLs, titles, class or method names, settings, comments or docs. Say "topic collection".
- Don't edit gitignored `includes/` in rs-video-processor or rs-machine, or rs-api's `htdocs/includes/`. The website's `htdocs/includes/` is the source.
- No new Composer dependencies in rs-video-processor.
- New SQL in rs-video-processor `src/` must run on SQLite and MariaDB: no `NOW()`, no `ON DUPLICATE KEY`, no `MD5()`, no `GREATEST()`. Timestamps come from PHP.
- Every `video_index` read adds `ignored != 'y'`.
- The pipeline reads, writes and retires only `source = 'pipeline'` rows. **Never update or delete a `legacy` row.**
- Clips stage handles only videos dated `2020-01-01` or later.
- Starting values (tunable, in one place, `ClipRules`): look-back 30 s, plate lead 5 s, chyron lead 5 s, debate gap 120 s, padding 2 s, speech cap 600 s, end with nothing to bound it 60 s after the plate, at least 5 sightings for a debate.
- New links use 10 hex characters of `MD5(id)`; the route accepts 6 to 10.
- Pages never autoplay (`preload="none"`, no `autoplay` attribute, no `play()` on load).
- Title forms: `Sen. Danica A. Roem on SB 956, February 10, 2025`; debate: `Senate floor debate on SB 956, February 10, 2025`.

## Deviation from the spec, for Waldo

The spec asks `BillResultWriter` and `BillDetectionReset` to request clips jobs. This plan doesn't. Bill rows are written with `linked_id` NULL, so a rebuild run right after bill detection would find no resolved bills. It would then retire every debate on that video, and their links would show the "could no longer be identified" note until resolution caught up. `RawTextResolver` requests a job once it resolves the new rows, and that covers both cases.

## Review Focus

1. **A video whose rows briefly disappear** (bill redo, resolution not yet run) and then return. Expected: the clips are retired, then matched again **with their original ids**, and their links resume. Owned by Task 6, `testRetiredClipIsRevivedWithItsId`.
2. **A legislator who speaks twice on the same bill in one meeting.** Expected: two rows, each matched to its own earlier row one-to-one, never both to one row. Owned by Task 6, `testTwoSpeechesOnOneBillKeepTheirOwnIds`.
3. **A plate within the first seconds of the video, or a `>>` marker before the previous speaker's plate.** Expected: the start never goes below 0 and never before the previous speaker's plate. Owned by Task 4, `testStartNeverPrecedesPreviousSpeakerOrZero`.
4. **A 6-character legacy link whose hash several rows share.** Expected: it resolves to the lowest id every time. A 10-character link resolves exactly, and a retired clip's link loads the note page rather than a 404. Owned by Task 12, `testShortHashResolvesToLowestId` and `testRetiredClipStillResolves`.
5. **Tags with spaces or punctuation** ("high school", "k-12"). Expected: the collection URL round-trips to the same tag, and an unknown slug gives a 404, not an empty page. Owned by Task 13, `testTagSlugRoundTrips` and `testUnknownTopicIsNotFound`.

---

## Part 1: rs-video-processor

Working directory: `/Users/waldo/Documents/Git/rs-video-processor`. Tests: `./includes/vendor/bin/phpunit <file> --display-warnings`; the whole suite: `./includes/vendor/bin/phpunit`.

### Task 1: The clips stage, its switch, and requests

**Files:**
- Modify: `src/Jobs/JobLedger.php` (add `STAGE_CLIPS = 'clips'` to the constants and `STAGES`; mention it in `request()`'s docblock)
- Create: `src/Clips/ClipRequests.php`
- Modify: `src/Analysis/Speakers/SpeakerResultWriter.php` (`write()`, inside its transaction)
- Modify: `src/Resolution/RawTextResolver.php` (`resolveFile()`, after the loop)
- Modify: `src/Transcripts/TranscriptWriter.php` (`write()`, beside `ArchiveCaptions::requestIfArchived`)
- Modify: `src/Maintenance/TranscriptRealigner.php` (`apply()`, when the transcript was shifted)
- Modify: `deploy/video-processor.env` (add `VIDEO_CLIPS_ENABLED=0`, with a comment saying the stage is off until clips are judged in staging)
- Test: `tests/Clips/ClipRequestsTest.php`; add one test to the existing tests for each of the four writers (find them with `grep -rln 'SpeakerResultWriter\|RawTextResolver\|TranscriptWriter\|TranscriptRealigner' tests`)

**Interfaces:**
- Produces:
  - `JobLedger::STAGE_CLIPS`.
  - `ClipRequests::enabled(): bool` is true when `getenv('VIDEO_CLIPS_ENABLED') === '1'`, or when the constant `VIDEO_CLIPS_ENABLED` is defined and `=== true`.
  - `ClipRequests::FIRST_DATE = '2020-01-01'`.
  - `ClipRequests::requestIfEnabled(PDO $pdo, int $fileId): bool` asks only when the stage is enabled and `files.date >= FIRST_DATE`, using `(new JobLedger($pdo))->request($fileId, JobLedger::STAGE_CLIPS)`, and returns whether it asked. Callers use the same connection, inside their own transaction where they have one.

- [ ] **Step 1: Write the failing tests** in `tests/Clips/ClipRequestsTest.php`. Each test sets `putenv('VIDEO_CLIPS_ENABLED=...')`, and `tearDown()` calls `putenv('VIDEO_CLIPS_ENABLED')`.
  - `testDoesNothingWhileDisabled`: with the variable unset, a 2024 file gives `false` and no `video_jobs` row.
  - `testSkipsVideoBefore2020`: enabled, a file dated `2019-12-31` gives `false` and no row.
  - `testRequestsPendingJob`: enabled, a `2020-01-01` file gives `true` and a row with `stage='clips'` and `status='pending'`.
  - `testRequestRestartsDoneJob`: a seeded `done` row becomes `pending` with `attempts=0`.
  - Writer tests (enabled, 2024 file):
    - `SpeakerResultWriter::write()` leaves a pending clips row.
    - `RawTextResolver::resolveFile()` that resolves one entry leaves one, and the same call with `dryRun: true` leaves none.
    - `TranscriptWriter::write()` leaves one.
    - `TranscriptRealigner::apply()` with an alignment that shifts leaves one.

- [ ] **Step 2: Run them; expect them to fail.** Run `./includes/vendor/bin/phpunit tests/Clips/ClipRequestsTest.php`. Expected failure: `Class "RichmondSunlight\VideoProcessor\Clips\ClipRequests" not found`.

- [ ] **Step 3: Implement.**
  - Add `ClipRequests` and the stage constant.
  - Call `ClipRequests::requestIfEnabled($this->pdo, $fileId)` in each writer:
    - in `SpeakerResultWriter::write()`, after `insert()` and before `commit()`;
    - in `RawTextResolver::resolveFile()`, after the loop, when `!$dryRun && $stats['resolved'] > 0`;
    - in `TranscriptWriter::write()`, before `commit()`;
    - in `TranscriptRealigner::apply()`, inside the `shouldShift()` branch.
  - Don't touch `BillResultWriter` or `BillDetectionReset` (see "Deviation").

- [ ] **Step 4: Run them; expect them to pass.** Run the four writer test files and `ClipRequestsTest`, then the whole suite. `tests/Jobs/JobLedgerTest.php` and `bin/job_status.php` accept the new stage with no other change.

- [ ] **Step 5: Checkpoint.** List the changed files for Waldo (`git status --short`). Don't commit.

### Task 2: Schema additions and the inputs a rebuild reads

**Files:**
- Modify: `deploy/mysql/structure.sql`, the processor's copy, for the MariaDB Docker tests.
  - `video_clips`: add
    - `source enum('legacy','pipeline') NOT NULL DEFAULT 'legacy'`
    - `start_basis enum('legacy','plate','transcript','chyron') DEFAULT NULL`
    - `retired datetime DEFAULT NULL`
    - `hash char(10) DEFAULT NULL`
  - `video_clips`: change `file_id` to `mediumint(8) unsigned NOT NULL`.
  - `video_clips`: add the keys `source_file (source, file_id)`, `legislator_retired (legislator_id, retired)`, `bill_retired (bill_id, retired)` and `hash (hash)`.
  - `video_index`: add `time_end time DEFAULT NULL` after `time`. This is when the plate was last seen (Task 9).
  - These must match Task 11's migration exactly.
- Modify: `tests/Support/TestDatabaseFactory.php`.
  - Add `time_end TEXT` to `video_index`.
  - Add a `video_clips` table with `id INTEGER PRIMARY KEY AUTOINCREMENT`, `legislator_id INTEGER`, `bill_id INTEGER`, `file_id INTEGER NOT NULL`, `time_start TEXT NOT NULL`, `time_end TEXT NOT NULL`, `screenshot TEXT NOT NULL`, `source TEXT NOT NULL DEFAULT 'legacy'`, `start_basis TEXT`, `retired TEXT`, `hash TEXT`, `date_modified TEXT`, `date_created TEXT NOT NULL`.
- Create: `src/Clips/ClipRules.php`, which holds the constants from Global Constraints: `LOOKBACK_SECONDS = 30`, `PLATE_LEAD_SECONDS = 5`, `CHYRON_LEAD_SECONDS = 5`, `DEBATE_GAP_SECONDS = 120`, `PADDING_SECONDS = 2`, `MAX_SPEECH_SECONDS = 600`, `UNBOUNDED_SPEECH_SECONDS = 60`, `MIN_DEBATE_SIGHTINGS = 5`.
- Create: `src/Clips/ClipInputs.php` (a readonly value) and `src/Clips/ClipInputLoader.php`.
- Test: `tests/Clips/ClipInputLoaderTest.php`

**Interfaces:**
- Produces: `final class ClipInputs`, readonly, with these properties:
  - `int $fileId`
  - `string $date`
  - `string $screenshotBase`: the `https://` URL of the capture directory with no trailing slash. A `capture_directory` that doesn't start with `https://` has `^/video/` removed and leading slashes trimmed, and gets `https://video.richmondsunlight.com/` in front.
  - `array $speakers`: `list<array{time: float, legislatorId: ?int, lastSeen: ?float}>`, every non-ignored `legislator` row, resolved or not, sorted by time. Unresolved rows are other people, and they bound speeches.
  - `array $bills`: `list<array{time: float, billId: int}>`, resolved, non-ignored `bill` rows, sorted.
  - `array $lines`: `list<array{start: float, end: float, text: string}>`, sorted, and empty unless `files.caption_alignment` is set.
- Produces: `ClipInputLoader::__construct(PDO $pdo)`. `ClipInputLoader::load(int $fileId): ?ClipInputs` returns null for a missing file. Times are parsed with `CaptionShift::toSeconds()` (`src/Transcripts/CaptionShift.php:60`).

- [ ] **Step 1: Write the failing tests.**
  - `testLoadsResolvedAndUnresolvedSpeakersButNotIgnored`: one row is resolved at `00:01:00` with `time_end` `00:01:40`, one is unresolved at `00:02:00`, and two have `ignored='y'` (`/none` and `/pending`). `speakers` should be `[[60.0, 7, 100.0], [120.0, null, null]]`.
  - `testLoadsOnlyResolvedBills`: an unresolved bill row is left out.
  - `testTranscriptOnlyWhenTimingChecked`: `lines` is `[]` when `caption_alignment` is NULL, and 2 lines when it is `'aligned'`.
  - `testScreenshotBaseFromPathOrUrl`: `/video/senate/floor/20250210/` gives `https://video.richmondsunlight.com/senate/floor/20250210`, and an `https://…/x/` directory gives `https://…/x`.
  - `testMissingFileIsNull`.

- [ ] **Step 2: Run them; expect them to fail** (class not found): `./includes/vendor/bin/phpunit tests/Clips/ClipInputLoaderTest.php`.

- [ ] **Step 3: Implement** the loader, `ClipRules`, `ClipInputs`, and the schema edits.

- [ ] **Step 4: Run them; expect them to pass.** Run the whole suite as well. Every test using `TestDatabaseFactory` still passes, since the new columns are nullable.

- [ ] **Step 5: Checkpoint.**

### Task 3: Reading the transcript for boundaries

**Files:**
- Create: `src/Clips/TranscriptTiming.php`
- Test: `tests/Clips/TranscriptTimingTest.php`

**Interfaces:**
- Consumes: `ClipInputs::$lines`.
- Produces: `TranscriptTiming::__construct(array $lines)` and:
  - `hasMarkers(): bool`: any line's text starts with `>>`, after trimming.
  - `markerBetween(float $from, float $to): ?float`: the start of the **latest** `>>` line whose start lies in `[$from, $to]`.
  - `lineStartAt(float $t): ?float`: the start of the line in progress at `$t` (`start <= $t < end`). A `$t` that falls in a gap gives null.
  - `lineEndAt(float $t): ?float`: the end of the line in progress at `$t`, or null.
  - `nextMarkerAfter(float $t): ?float`: the start of the first `>>` line whose start is greater than `$t`.

- [ ] **Step 1: Write the failing tests.** The lines are:
  - `[0,4,'Thank you.']`
  - `[4,9,'>> Mr. President, I rise']`
  - `[9,15,'in support of the bill.']`
  - `[15,20,'>> Senator from Fairfax.']`

  The tests:
  - `testFindsLatestMarkerInWindow`: `markerBetween(0, 12)` gives `4.0`, `markerBetween(5, 12)` gives `null`, and `markerBetween(0, 16)` gives `15.0`.
  - `testLineInProgress`: `lineStartAt(10)` gives `9.0`, `lineEndAt(10)` gives `15.0`, and `lineStartAt(25)` gives `null`.
  - `testNextMarker`: `nextMarkerAfter(4)` gives `15.0`, and `nextMarkerAfter(15)` gives `null`.
  - `testHouseCaptionsHaveNoMarkers`: lines without `>>` make `hasMarkers()` false.

- [ ] **Step 2: Run them; expect them to fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them; expect them to pass.**
- [ ] **Step 5: Checkpoint.**

### Task 4: Finding speeches

**Files:**
- Create: `src/Clips/FoundClip.php` and `src/Clips/SpeechFinder.php`
- Test: `tests/Clips/SpeechFinderTest.php`

**Interfaces:**
- Consumes: `ClipInputs`, `TranscriptTiming`, `ClipRules`.
- Produces: `final class FoundClip`, readonly, with `?int $legislatorId`, `?int $billId`, `int $start` (floor of seconds), `int $end` (ceiling), `string $startBasis` (`'transcript'|'plate'|'chyron'`), and `string $screenshot` (a full URL).
  - `FoundClip::screenshotUrl(string $base, int $start): string` returns `$base . '/' . sprintf('%08d', $start + 1) . '.jpg'`. Screenshots are 1 per second and numbered from 00000001, as in `SpeakerResultWriter::timestampToScreenshotNumber`.
- Produces: `SpeechFinder::find(ClipInputs $in): list<FoundClip>`. Each one has `legislatorId` set, and is in time order.

The algorithm is spelled out because the tests don't pin all of it:
- Speakers are merged first. A resolved row followed directly by a row for the same legislator is one speech: its anchor is the first row's time, and its `lastSeen` is the later row's `lastSeen`.
- **The anchor** is the plate time. `prev` is the previous row's time for anyone else, or null. `next` is the next row's time for anyone else, or null. `floor` is `prev + 1` when there is a `prev`, or else 0.
- **The start:**
  - If the transcript has lines, `t = markerBetween(max(floor, anchor - LOOKBACK), anchor) ?? lineStartAt(anchor)`. If that gives a time, use it, with basis `transcript`.
  - Otherwise use `anchor - PLATE_LEAD`, with basis `plate`.
  - Then `start = max(start, floor)`.
- **The end:**
  - The candidates are `next`; `nextMarkerAfter(anchor)` when the transcript has markers; and `lastSeen + PADDING` when it is set.
  - `end` is the smallest of them. If there are none, `end = anchor + UNBOUNDED_SPEECH_SECONDS`.
  - Cap it with `min(end, anchor + MAX_SPEECH_SECONDS)`.
  - Then `end = max(end, lineEndAt(end) ?? end) + PADDING`.
- **The bill:** count the bill sightings in `[start, end]` for each bill. The bill with the most wins, and a tie goes to the bill sighted earliest. No sightings means null.
- **The screenshot:** `FoundClip::screenshotUrl(base, start)`.

- [ ] **Step 1: Write the failing tests.** Each builds `ClipInputs` directly.
  - `testPlateStartWithoutTranscript`: legislator 7 at 100 and someone else at 160, with no lines. The result is start 95, basis `plate`, end 162.
  - `testTranscriptMarkerStart`: the same speakers, and a `>>` line at 88–96. The result is start 88, basis `transcript`.
  - `testMarkerOutsideWindowFallsBackToLineInProgress`: the `>>` line is at 60 and a plain line covers 97–103. The result is start 97, basis `transcript`.
  - `testStartNeverPrecedesPreviousSpeakerOrZero`:
    - legislator 7 at 3 with no lines starts at 0;
    - legislator 7 at 100, the previous speaker at 92, and lines `[80,85,'>> …']` and `[85,101,'…']`: no marker falls in the window, the line in progress starts at 85, and the start is clamped to 93.
  - `testEndUsesLastSeenAndCaptionLine`: `lastSeen` 140, the next speaker at 200, and a line covering 141–147. The result is end 149: 142 extends to 147, plus 2.
  - `testEndCappedAtMaxSpeech`: no next speaker, and `lastSeen` 2000 with the anchor at 100. The end is 702.
  - `testBillShownLongestWins`: SB 1 sighted 3 times and HB 2 sighted 10 times inside the speech gives `billId` HB 2. A speech with no sightings gives null.
  - `testConsecutiveRowsForOneLegislatorMerge`: rows for 7 at 100 and 7 at 130 give one speech.
  - `testUnresolvedSpeakersBoundButAreNotSpeeches`: `[7@100, null@150]` gives one speech that ends at or before 152.

- [ ] **Step 2: Run them; expect them to fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them; expect them to pass.**
- [ ] **Step 5: Checkpoint.**

### Task 5: Finding debates

**Files:**
- Create: `src/Clips/DebateFinder.php`
- Test: `tests/Clips/DebateFinderTest.php`

**Interfaces:**
- Consumes: `ClipInputs`, `TranscriptTiming`, `FoundClip`, `ClipRules`.
- Produces: `DebateFinder::find(ClipInputs $in): list<FoundClip>`, each with `legislatorId` null and `billId` set, in time order.
  - Sightings of one bill are grouped wherever consecutive sightings are more than `DEBATE_GAP_SECONDS` apart. A group with fewer than `MIN_DEBATE_SIGHTINGS` sightings is dropped.
  - The start is refined from the first sighting as in Task 4, without the `prev` clamp: transcript first, otherwise `first - CHYRON_LEAD` with basis `chyron`, and never below 0.
  - The end is `last sighting`, extended by `lineEndAt`, plus `PADDING`.

- [ ] **Step 1: Write the failing tests.**
  - `testGroupsOnGapLongerThanThreshold`: SB 1 sighted every second from 100 to 200 and again from 400 to 450 gives two debates.
  - `testShortGapDoesNotSplit`: a 110-second gap gives one debate.
  - `testTooFewSightingsDropped`: 4 sightings give none.
  - `testChyronStart`: no lines, first sighting 100. The result is start 95, basis `chyron`.
  - `testTwoBillsInterleavedMakeTwoDebates`.

- [ ] **Step 2: Run them; expect them to fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them; expect them to pass.**
- [ ] **Step 5: Checkpoint.**

### Task 6: Rebuilding a video's clips without breaking links

**Files:**
- Create: `src/Clips/ClipRebuilder.php` and `src/Clips/RebuildResult.php`
- Test: `tests/Clips/ClipRebuilderTest.php`

**Interfaces:**
- Consumes: `ClipInputLoader`, `SpeechFinder`, `DebateFinder`, `FoundClip`.
- Produces: `final class RebuildResult`, readonly, with `int $inserted`, `int $updated`, `int $unchanged`, `int $retired`, `int $revived`, and `toString(): string` for logs.
- Produces: `ClipRebuilder::__construct(PDO $pdo, ?\Closure $clock = null)`, where the clock returns a unix time, and:
  - `rebuild(int $fileId): RebuildResult` throws `RuntimeException` for a missing file;
  - `retireAll(int $fileId): int` retires every pipeline row for the file. The backfill uses it when a video has no inputs left.

The algorithm, all in one transaction:
1. Run the finders.
2. Select the file's `source='pipeline'` rows, including retired ones.
3. Match one-to-one. The candidates for each found clip are rows with the same `legislator_id` and `bill_id`. NULLs compare equal: speeches with no bill match each other, and debates match by bill. Score each (found, row) pair by overlap, `min(ends) - max(starts)`, keeping only pairs where it is above 0. Then take pairs greedily, highest overlap first, using each found clip and each row at most once.
4. A matched row whose times, basis and screenshot are all equal, and which isn't retired, is `unchanged`. Otherwise UPDATE `time_start`, `time_end`, `start_basis`, `screenshot` and `date_modified`, and set `retired = NULL`. Count it as `revived` if it was retired, or `updated` if not.
5. INSERT each unmatched found clip with `source='pipeline'`, `date_created` from the clock, and `hash = NULL`. Then `UPDATE … SET hash = :h WHERE id = :id` with `$h = substr(md5((string) $id), 0, 10)`; PHP's md5 of the decimal id equals MariaDB's `MD5(id)`.
6. Set `retired` to the clock time on each unmatched, not-yet-retired pipeline row. Count it as `retired`.
7. Times are written as `HH:MM:SS`, and timestamps as `gmdate('Y-m-d H:i:s')`.

- [ ] **Step 1: Write the failing tests.** Seed files, `video_index` and `video_transcript` rows, and run `rebuild()`.
  - `testFirstRebuildInsertsWithHash`: 2 speeches and 1 debate give `inserted=3`, and every row has `source='pipeline'`, a 10-character `hash` equal to `substr(md5(id),0,10)`, and a `start_basis` set.
  - `testRebuildTwiceIsUnchanged`: the second run gives `unchanged=3`, and the ids are identical.
  - `testMovedStartUpdatesInPlace`: moving the plate 4 s later keeps the same id, with the new `time_start` and `updated=1`.
  - `testVanishedClipIsRetiredNotDeleted`: deleting a legislator's rows leaves the row present with `retired` set (`retired=1`).
  - `testRetiredClipIsRevivedWithItsId`: rebuild, delete the bill rows, rebuild, restore them, and rebuild again. The debate row's id is the original, `retired` is NULL, and `revived=1`.
  - `testTwoSpeechesOnOneBillKeepTheirOwnIds`: legislator 7 speaks on SB 1 at 100 and at 900, so there are two rows. Shift both by 3 s and rebuild. Each keeps its own id.
  - `testLegacyRowsAreNeverTouched`: a `source='legacy'` row on the same file, overlapping a found speech, is byte-for-byte unchanged after rebuild, and no pipeline row takes its id.
  - `testRollsBackOnFailure`: before rebuilding, run `ALTER TABLE video_clips DROP COLUMN hash` (SQLite 3.35 or later), so the hash UPDATE after the first INSERT throws. `rebuild()` should throw, `video_clips` should have no rows, and `inTransaction()` should be false.
  - `testRetireAll`.

- [ ] **Step 2: Run them; expect them to fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them; expect them to pass.** Also run `tests/Integration/MariaDbQueueTest.php` through `./docker-tests.sh`, after adding one MariaDB case to it: a `rebuild()` on MariaDB inserts and then leaves the rows unchanged. This checks the SQL on both engines.
- [ ] **Step 5: Checkpoint.**

### Task 7: The queue, the worker script, PendingWork and the pipeline

**Files:**
- Create: `src/Clips/ClipQueue.php` (modelled on `src/Archive/ArchiveCaptionQueue.php`)
- Create: `bin/build_clips.php` (modelled on `bin/sync_archive_captions.php`; `--limit=N`, default 20)
- Modify: `src/Jobs/PendingWork.php`, which adds `JobLedger::STAGE_CLIPS => (new ClipQueue($this->pdo))->countPending()` after archive_captions
- Modify: `bin/pipeline_parallel.sh`. Put the step after "[7/9] Resolving raw text": `run_step "build clips" php "$SCRIPT_DIR/build_clips.php" --limit="$JOBS_PER_WORKER"`.
- Modify: `deploy/run-pipeline.sh`. Put the step after Step 11: `run_step "Step 11a: Building clips" php bin/build_clips.php --limit=20`.
- Modify: `tests/Jobs/WorkerScriptsTest.php` (add `'clips' => ['build_clips.php', 'JobLedger::STAGE_CLIPS']`) and `tests/Jobs/PendingWorkTest.php` (the key list)
- Modify: `CLAUDE.md`. Add a section "Clips are rebuilt in place, never deleted" covering:
  - pipeline rows only, never legacy;
  - ids kept by overlap matching;
  - retired rows keep links resolving;
  - the stage is off unless `VIDEO_CLIPS_ENABLED=1`, and while off nothing is requested or counted;
  - requests come from the speaker writer, the resolver and the transcript writers, not from bill detection (why);
  - the starting values live in `ClipRules`.
- Modify: `AGENTS.md`, which lists `build_clips.php`.
- Test: `tests/Clips/ClipQueueTest.php`

**Interfaces:**
- Consumes: `ClipRequests::enabled()`, `ClipRequests::FIRST_DATE`, `ClipRebuilder::rebuild()`, `JobLedger::eligibleSql/notWaitingSql/eligibleParams`, `StageRunner`.
- Produces:
  - `ClipQueue::__construct(PDO $pdo)`;
  - `ClipQueue::countPending(): int` returns 0 when the stage is disabled;
  - `ClipQueue::fetch(int $limit = 1): int[]` returns newest first, each claimed, and works whether the stage is enabled or not, so a job already queued can still be drained by hand.
  - The pending condition: `f.date >= FIRST_DATE`, AND there is a clips `video_jobs` row with `status != 'done'`, AND `eligibleSql(STAGE_CLIPS)`.

- [ ] **Step 1: Write the failing tests.**
  - `testCountsOnlyRequestedJobsWhenEnabled`: one pending, one done, and one pre-2020 pending row give a count of 1.
  - `testCountsNothingWhileDisabled`: the same rows with the variable unset give 0.
  - `testFetchClaimsNewestFirst`.
  - `testFailedJobNotFetched`.
  - `WorkerScriptsTest`'s new data row.
  - `PendingWorkTest` includes `clips`.

- [ ] **Step 2: Run them; expect them to fail.**
- [ ] **Step 3: Implement.** The worker's process callback calls `$rebuilder->rebuild($fileId)` and logs `RebuildResult::toString()`. Build the rebuilder from `AppBootstrap::connectionFactory()`.
- [ ] **Step 4: Run them; expect them to pass.** Run the whole suite, and check `bash -n bin/pipeline_parallel.sh deploy/run-pipeline.sh`.
- [ ] **Step 5: Checkpoint.**

### Task 8: The backfill script

**Files:**
- Create: `src/Clips/ClipBackfill.php` (the selection logic, so it can be tested)
- Create: `bin/backfill_clips.php`
- Modify: `AGENTS.md`, which lists it.
- Test: `tests/Clips/ClipBackfillTest.php`

**Interfaces:**
- Consumes: `ClipRebuilder`, `JobLedger::request`, `ClipRequests`.
- Produces:
  - `ClipBackfill::__construct(PDO $pdo)`.
  - `ClipBackfill::candidates(?int $limit = null, ?int $fileId = null): int[]` returns files dated on or after `FIRST_DATE` that have a resolved, non-ignored `legislator` or `bill` row, newest first. With `$fileId` set, it returns only that file, if it qualifies.
  - The script's options:
    - none: a dry run that prints the count;
    - `--apply`: requests jobs, and refuses with exit 1 and a message while the stage is disabled;
    - `--now`: rebuilds directly, enabled or not, and prints each `RebuildResult`;
    - `--limit=N`;
    - `--id=N`.
  - `--now --id=N` on a file that is not a candidate calls `retireAll()`, so a rebuild after rule changes clears clips the rules no longer find.
  - The docblock says it takes its database from the settings it runs with. That is how staging is filled: run it from a checkout configured for staging.

- [ ] **Step 1: Write the failing tests.**
  - `testCandidatesAreResolved2020OnVideos`: a 2019 file, a file with only `/none` sentinels, and a file with only unresolved rows are all excluded.
  - `testLimitAndIdFilter`.
  - Then `php -l bin/backfill_clips.php`.

- [ ] **Step 2: Run them; expect them to fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them; expect them to pass.** Then, against the **local Docker database only**, run `php bin/backfill_clips.php`, then `php bin/backfill_clips.php --now --limit=3`. Report the counts, and leave the rows in place for Task 15.
- [ ] **Step 5: Checkpoint.**

### Task 9: Recording when a name plate was last seen

**Files:**
- Modify: `src/Analysis/Speakers/OcrSpeakerExtractor.php` (`commitSegment` adds `'end' => (float) $last`; update the docblock shape)
- Modify: `src/Analysis/Speakers/SpeakerDetectionProcessor.php` (pass `'end' => $segment['end'] ?? null` through `$mapped`)
- Modify: `src/Analysis/Speakers/SpeakerResultWriter.php`. `insert()` writes `time_end`, formatted like `time`, or NULL when `end` is absent: diarized segments have none.
- Test: the existing tests of `OcrSpeakerExtractor` and `SpeakerResultWriter` (find them with grep)

**Interfaces:**
- Produces: OCR speaker segments carry `end: float`, and the `video_index.time_end` read by `ClipInputLoader` (Task 2). No rerun of old video.

- [ ] **Step 1: Write the failing tests.**
  - The extractor: a plate read on frames 10–25 gives a segment with `start 10.0, end 25.0`.
  - The writer: a segment `end 25.0` stores `time_end '00:00:25'`; a segment without `end` stores NULL.
- [ ] **Step 2: Run them; expect them to fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them; expect them to pass.** Also run `tests/Analysis/Speakers/SpeakerDetectionFixtureTest.php`, which runs the production classes.
- [ ] **Step 5: Checkpoint.**

### Task 10: The processor's whole suite in Docker

- [ ] **Step 1:** Run `./docker-tests.sh`. Expected: everything passes, including the MariaDB tests.
- [ ] **Step 2:** Run `grep -rni 'reel' src bin tests deploy docs/superpowers CLAUDE.md AGENTS.md`. Expected: no matches, apart from words like "wheel" if any, which should be checked by eye.
- [ ] **Step 3: Checkpoint.** List the changed files for Waldo.

---

## Part 2: richmondsunlight.com, rs-api, rs-machine

Website tests run with `docker exec rs_web sh -lc 'cd /var/www && htdocs/includes/vendor/bin/phpunit --configuration phpunit.xml'`. A single file is `… phpunit.xml deploy/tests/phpunit/ClipTest.php`. Integration tests insert inside `mysqli_begin_transaction($GLOBALS['db'])` and roll back in `tearDown()`, as `VideoIntegrationTest::testByBillAddsStoredClipsForVideoWithoutChyrons` does.

### Task 11: The schema change, and existing readers skip retired rows

**Files:**
- Modify: `deploy/mysql/structure.sql`, with the same `video_clips` and `video_index` changes as Task 2.
- Create: `deploy/mysql/2026-11-video-clips.sql`. This is the migration Waldo runs on staging and then production.
  - Header comment: "Adds pipeline clips to video_clips. Changes no existing row's data except filling hash."
  - `ALTER TABLE video_clips` adds the four columns and four keys from Task 2, and changes `file_id` to `MODIFY file_id mediumint(8) unsigned NOT NULL`. The foreign keys on `file_id` must be dropped and re-added around the MODIFY if MariaDB refuses; test this locally.
  - `UPDATE video_clips SET hash = SUBSTRING(MD5(id), 1, 10);`
  - `ALTER TABLE video_index ADD time_end time DEFAULT NULL AFTER time;`
- Modify: `htdocs/includes/class.Video.php`:
  - add `AND video_clips.retired IS NULL` to `legislator_sample()`, `get_clips()` (all three queries), `transcript_indexed()`'s query at ~line 1552, and `identify_speakers()`'s at ~line 1817;
  - add `AND video_clips.source = "legacy" AND video_clips.retired IS NULL` to `person_clips()`'s fallback and to `archived_bill_clips()`. Those fallbacks exist for pre-pipeline video, and pipeline rows are reached by links;
  - make `legislator_join()` `public static` (Task 12 uses it);
  - leave `get_clip()` for Task 12.
- Modify: `/Users/waldo/Documents/Git/rs-api/htdocs/1.1/code-section-video.php`: add `WHERE … AND video_clips.retired IS NULL`.
- Modify: `/Users/waldo/Documents/Git/rs-machine/cron/export.php`: add `WHERE video_clips.retired IS NULL` to the clip listing.
- Test: `deploy/tests/phpunit/VideoIntegrationTest.php`

- [ ] **Step 1: Apply the migration to the local Docker database** (local only): `docker exec -i <db container> mysql -u ricsun -ppassword richmondsunlight < deploy/mysql/2026-11-video-clips.sql`. Find the container name with `docker ps`. Expected: no error. `SELECT COUNT(*) FROM video_clips WHERE hash IS NULL` gives 0.
- [ ] **Step 2: Write the failing tests.**
  - `testByBillSkipsRetiredAndPipelineStoredClips`: copy the existing by_bill fallback test, and add a retired legacy row and a pipeline row on the archived file. Only the live legacy clip appears.
  - `testPersonClipsSkipsRetiredStoredClips`.
- [ ] **Step 3: Run them; expect them to fail.**
- [ ] **Step 4: Implement** the reader changes.
- [ ] **Step 5: Run them; expect them to pass.** Run the whole website suite, then `php -l` on the rs-api and rs-machine files.
- [ ] **Step 6: Checkpoint.** List the changed files in all three repos.

### Task 12: The `Clip` class and the speech and debate page

**Files:**
- Create: `htdocs/includes/class.Clip.php` (autoloaded by `functions.inc.php`)
- Modify: `htdocs/includes/class.Video.php`. `get_clip()` looks up by the `hash` column (see `Clip::find`) instead of `SUBSTRING(MD5(...))`, and adds `ORDER BY video_clips.id`.
- Rewrite: `htdocs/video/clip.php` around `Clip`.
  - With no hash, it sends a 301 to `/minutes/`.
  - An unknown hash gives the existing 404.
- Modify: `htdocs/.htaccess` line 159 to `^video/clip/([a-f0-9]{6,10})/?$` and `^video/clip/?$`, both to `/video/clip.php`.
- Test: `deploy/tests/phpunit/ClipTest.php`

**Interfaces:**
- Consumes: `Video::legislator_join()`, `Video::meeting_label()`, `Video::player_html()`, `Video::transcript_span()`, `Video::transcript_html()`, `Video::captions_url()`, `Video::clock()`.
- Produces (static, mysqli through `$GLOBALS['db']`; times in seconds):
  - `Clip::HASH_LENGTH = 10`.
  - `Clip::hash(int $id): string` returns `substr(md5((string) $id), 0, 10)`.
  - `Clip::url(int $id): string` returns `'/video/clip/' . Clip::hash($id) . '/'`.
  - `Clip::find(string $hash): ?array`.
    - It accepts 6 to 10 lowercase hex characters; anything else gives null.
    - It runs `WHERE hash LIKE '<hash>%' ORDER BY id LIMIT 1`. Escape the hash, or rely on the hex check.
    - It returns a clip array: `id`, `file_id`, `legislator_id`, `bill_id`, `start`, `end`, `duration`, `screenshot` (https, normalized as `archived_screenshot_url` does; move that helper into `Clip` or make it public static), `source`, `retired` (bool), `path` (normalized as `person_clips()` does), `date`, `chamber`, `meeting`, `legislator` (null, or `name`, `party`, `district`, `place`, `shortname`, from `legislator_join` as of the meeting's date), and `bill` (null, or `id`, `number`, `catch_line`, `year`).
  - `Clip::title(array $clip): string`.
    - For a speech: `"{name} on {BILL}, {F j, Y}"`, or `"{name}, {F j, Y}"` with no bill. The name is the formatted name, e.g. "Sen. Danica A. Roem".
    - For a debate: `"{Chamber} {floor|committee} debate on {BILL}, {date}"`, with the meeting label from `meeting_label()`.
    - Bills are written "SB 956": `mb_strtoupper` with a space after the letters, as `legislator.php` does.
  - `Clip::debate_containing(array $speech): ?array` returns the non-retired debate row (`legislator_id IS NULL`) for the same file and bill whose span contains the speech's start, in the same shape as `find()`.
  - `Clip::speeches_within(array $debate): array` returns the non-retired speech rows for the same file whose start lies inside the debate, in time order.
- The page, video first (spec, "Pages"):
  - `Video::player_html()` comes first.
  - Then an `<h1>` with the title.
  - Then the meeting and date.
  - Then the bill number linked to its page, with its catch line.
  - Then `{name} ({party}) represents the {district} district ({place}).`
  - Then the transcript, from `Video::transcript_span($file_id, $start, $end)` rendered with `Video::transcript_html()`.
  - Then the links:
    - for a speech, the containing debate ("Part of the {N-minute} debate on {BILL}"), "More of {name}" (`/legislator/{shortname}/`), and a copy-link button (`navigator.clipboard.writeText(location.href)`, plain inline JS that does nothing else);
    - for a debate, a list of its speeches, each linked.
  - In the `<head>` (`$html_head`): `og:title` (the title), `og:description` (meeting, date and bill catch line), `og:image` (the screenshot), `og:url`, `og:type` `video.other`, and a `<link rel="canonical">` to the 10-character URL.
  - The page loads `/js/clip-player.js` with one clip, the same markup `bill.php` uses for its first clip.
  - **A retired clip:** the player is cued from `start` to `start + 600`, with no speaker or bill claims, and the note: "We could no longer identify this moment in the video, so it is shown from the time the link was made." It is not a 404.
  - No `autoplay` anywhere.
  - The page title is set with `$page_title = 'Video » ' . $title`.

- [ ] **Step 1: Write the failing tests** in `ClipTest`. Insert rows in a transaction and roll back.
  - `testHashMatchesMysqlMd5`: `Clip::hash($id)` equals `SELECT SUBSTRING(MD5($id),1,10)`.
  - `testFindByTenAndSixCharacters`.
  - `testShortHashResolvesToLowestId`: two rows whose `hash` columns share 6 characters (update them by hand) both resolve to the lower id.
  - `testRejectsMalformedHash`: `'xyz'` and `"abc123'"` both give null.
  - `testRetiredClipStillResolves`: `find()` returns it with `retired === true`.
  - `testSpeechTitle` gives "Sen. … on SB 956, February 10, 2025". Use a fixture legislator from `video-legislator-fixtures.sql`.
  - `testDebateTitle`.
  - `testDebateContainingAndSpeechesWithin`.
  - `testClipPageHasNoAutoplayAndHasOgTags`: render the page with `ob_start()` and `$_GET['hash']`, or fetch `http://localhost/video/clip/{hash}/` inside `rs_web` with `curl`. Assert the HTML contains `og:image`, contains `preload="none"`, and does not contain `autoplay`.
- [ ] **Step 2: Run them; expect them to fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them; expect them to pass.** Run the whole website suite. Also open one clip from Task 8's local backfill in a browser at the local site, and say what was checked.
- [ ] **Step 5: Checkpoint.**

### Task 13: Topic collection pages

**Files:**
- Modify: `htdocs/includes/class.Clip.php`
- Create: `htdocs/legislator-video-topic.php`
- Modify: `htdocs/.htaccess`. Add `RewriteRule ^legislator/([a-z0-9-]+)/video/([a-z0-9-]+)/?$ /legislator-video-topic.php?shortname=$1&topic=$2 [QSA]` **before** line 123's catch-all legislator rule.
- Test: `deploy/tests/phpunit/ClipTest.php`

**Interfaces:**
- Produces:
  - `Clip::tag_slug(string $tag): string`: lowercase, with runs of anything that isn't `a-z0-9` becoming one hyphen, trimmed of hyphens.
  - `Clip::tag_for_slug(string $slug): ?string`: the most-used tag in `tags` whose slug equals `$slug`. Compute it in PHP over `SELECT DISTINCT tag` filtered by `LIKE` on the slug's first word, or another way, but get it right for "high school" ↔ `high-school`. Null if there is none.
  - `Clip::topic_speeches(int $person_id, string $tag): array`: clip arrays in the `find()` shape, newest first.
    - Speech rows (`legislator_id = $person_id`), not retired, whose `bill_id` has the tag.
    - Applying the per-video rule: a legacy row is excluded when its file has any pipeline row.
  - `Clip::common_topics(int $person_id, int $limit = 6): array`: a list of `['tag', 'slug', 'count']`, by count of speeches, descending, ignoring tags with fewer than 2 speeches.
- The page:
  - A 404 for an unknown legislator, an unknown topic, or no speeches.
  - The heading: "Everything {name} has said about {tag}". Never "reel".
  - Player cued to the first speech.
  - Then `clip-player-clips`, an `<ol>` like `legislator.php`'s, with each item labelled with the date, meeting and bill, and linked to `Clip::url($id)`.
  - The og tags, using the first speech's screenshot.
  - Query parameters are ignored for now; that is the room left for `?session=` later.

- [ ] **Step 1: Write the failing tests.**
  - `testTagSlugRoundTrips`: "high school" gives `high-school`, "K-12" gives `k-12`, and `tag_for_slug('high-school')` gives `'high school'` when that tag exists in a test row.
  - `testUnknownTopicIsNotFound`: `tag_for_slug('no-such-topic-xyz')` gives null.
  - `testTopicSpeechesPreferPipelineRowsPerVideo`: one file with a legacy and a pipeline row, and another file with only a legacy row, give the pipeline row and the second file's legacy row.
  - `testTopicSpeechesSkipRetired`.
- [ ] **Step 2: Run them; expect them to fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them; expect them to pass.** Open one locally.
- [ ] **Step 5: Checkpoint.**

### Task 14: Links from bill and legislator pages

**Files:**
- Modify: `htdocs/includes/class.Clip.php`
- Modify: `htdocs/bill.php` (the clip list at ~line 1194)
- Modify: `htdocs/legislator.php` (the clip list at ~line 826, and the topics)
- Modify: `htdocs/css/…`, whichever stylesheet styles `.clip-player-clip` (`grep -rl clip-player-clip htdocs/css`)
- Test: `deploy/tests/phpunit/ClipTest.php`

**Interfaces:**
- Produces: `Clip::link_for(int $file_id, ?int $legislator_id, ?int $bill_id, float $start, float $end): ?string`. It finds the non-retired row on that file with the greatest overlap and returns its `Clip::url()`, or null.
  - With `$legislator_id` set, it matches that legislator's speeches, on any bill.
  - With `$legislator_id` null, it matches debates (`legislator_id IS NULL`) on `$bill_id`.
- Each list item, inside the `<li>` but outside the select `<button>`, gets `<a class="clip-player-link" href="{url}">Link to this clip</a>` when `link_for` returns one.
  - `bill.php` passes `null, $bill['id']`.
  - `legislator.php` passes `$legislator['id'], null`.
- `legislator.php`, under the player, adds "Everything {name} has said about: {topic links}" from `Clip::common_topics()`, linking `/legislator/{shortname}/video/{slug}/`. Omit it when the list is empty.

- [ ] **Step 1: Write the failing tests.**
  - `testLinkForPicksGreatestOverlap`.
  - `testLinkForIgnoresRetired`.
  - `testLinkForDebateNeedsBill`.
- [ ] **Step 2: Run them; expect them to fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them; expect them to pass.** Run the whole suite. Load a local bill page and a local legislator page with backfilled clips, and confirm the links appear and open the right pages.
- [ ] **Step 5: Checkpoint.**

### Task 15: The admin view for judging clips

**Files:**
- Modify: `htdocs/includes/class.Clip.php`
- Modify: `htdocs/admin/video/index.php`. Add a "Clips" link per video, going to `?op=clips&id={file_id}`, which is the handler removed earlier and now read-only.
- Test: `deploy/tests/phpunit/ClipTest.php`

**Interfaces:**
- Produces: `Clip::for_file(int $file_id): array`. It returns every row for the file, including retired ones, in `find()` shape plus `start_basis` and `hash`, ordered by `start`.
- The view: a table with the columns
  - start and end (as `Video::clock`);
  - duration;
  - kind (speech or debate);
  - legislator;
  - bill;
  - `start_basis`;
  - `source`;
  - retired;
  - a link to the clip page;
  - a link to the full video at the start time (`files.path#t={start}`).
- It doesn't write anything.

- [ ] **Step 1: Write the failing test:** `testForFileIncludesRetiredWithBasis`.
- [ ] **Step 2: Run it; expect it to fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run it; expect it to pass.** Run the whole website suite. Then run `grep -rni 'reel' htdocs deploy --include='*.php' --include='*.sql' --include='*.css' --include='*.js' | grep -v vendor`. Expected: nothing new.
- [ ] **Step 5: Final checkpoint.** List every changed file in the four repos for Waldo. Then list what he runs himself:
  1. On staging: apply `deploy/mysql/2026-11-video-clips.sql` to the staging database, deploy the website, and run `php bin/backfill_clips.php --now` from a checkout configured for staging.
  2. On production, after his approval: the migration, the website, rs-api and rs-machine deploys, then setting `VIDEO_CLIPS_ENABLED=1` and running `php bin/backfill_clips.php --apply`.
