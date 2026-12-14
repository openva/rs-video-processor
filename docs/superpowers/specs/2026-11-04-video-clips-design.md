# Shareable video clips: design

November 4, 2026. Spans rs-video-processor (finding clips), richmondsunlight.com (schema and pages), and, lightly, rs-machine and rs-api (existing readers of `video_clips`).

## Why

People want to share moments from General Assembly video, and today they can't link to one. Three kinds of sharing come up again and again:

1. **A speech.** One legislator speaking on one bill in one meeting. "Here is the speech I gave on the floor about SB 1." Legislators and their staff are the main audience.
2. **A debate.** Everything said about one bill in one meeting, by everyone, start to finish. "Here is the 12-minute floor debate about HB 1."
3. **A topic collection.** Everything one legislator has said on a topic, across meetings. "Here is everything Sen. Smith has said about abortion in committee meetings."

Bill and legislator pages already play clips, but they work them out on every page load (`Video::by_bill()`, `Video::person_clips()`), so a clip has no lasting identity and can't be linked to. The old `video_clips` table gave clips identities, but nothing has written to it since February 2020: it holds about 51,000 clips on 793 videos from 2008 to 2020, and for 143 of those videos it is the only record of who spoke, and for 216 the only record of which bills were discussed.

## Goals

- Every speech and every debate in video from 2020 on gets a stable, shareable page, found automatically by the pipeline.
- Topic collections are pages too, built live from speeches: a collection shows everything up to the moment it's opened.
- The 2008–2020 clips in `video_clips` appear on the same pages, alongside new ones, and are never changed or lost.
- Waldo can judge the results in staging and rebuild after changing the rules.

## Non-goals

- **No adjusting boundaries by hand.** Start and end are automatic. (A later feature, maybe.)
- **No cutting video into files.** Pages play the full recording from a start time to an end time.
- **No narrowing collections by date or session yet.** A later feature; collection links must be able to take such limits later without breaking.
- **No new API endpoints** for now.

## Anti-goals

- A shared link that stops working, or plays something else, after a video is reprocessed.
- Losing or rewriting any pre-2020 clip. Removing the code that did that was the first step of this work (see "Already done").
- A speech page that starts after the speaker has begun, or mid-sentence. **The start matters more than the end.**
- Autoplay.

What else would make this a failure will be found in staging; Waldo will judge it there.

## Decided by Waldo

- Boundaries are automatic. Start matters more than end; ideally both are right.
- Topic collections are live ("everything up to now"); scoping them is a later feature.
- A shared link goes to a stable URL whose page has a video player, cued to the start of the clip (or of the first clip in a collection), and **does not autoplay**.
- The page gives enough context that a stranger understands who is speaking, about what, when and where.
- Layout: **video first** (mockup option A). The player is the first thing on the page; under it, the speaker's name, party and district, the bill's number and title, the meeting and date; then the transcript of just the clip; then links to the full debate, to more from the speaker, and to copy the link.
- Clips are stored in the existing `video_clips` table, with additions, not in new tables.
- Never use the word "reel" anywhere: not in page text, URLs, titles, code, or settings. Instagram holds a trademark on it. Say "topic collection" or "everything Sen. Smith has said about…" instead.

## Already done (November 4, uncommitted)

- `Video::store_clips()`, the admin "re-clip" link and handler, rs-machine `utilities/video_clips.php`, and the clip rebuilding in rs-machine `utilities/resolve_chyrons.php` are removed. Each deleted a video's clips and rebuilt them from `video_index`, which destroyed the only record for older video.
- `Video::by_bill()` falls back to `video_clips` for videos with no chyrons for the bill (test: `VideoIntegrationTest::testByBillAddsStoredClipsForVideoWithoutChyrons`).

## How it works

### Storage: `video_clips`, with four additions

The schema is richmondsunlight.com's `deploy/mysql/structure.sql`; Waldo applies changes to production himself.

| Row | `legislator_id` | `bill_id` |
|---|---|---|
| Speech on a bill | set | set |
| Speech on no bill (an introduction, a point of order) | set | NULL |
| Debate | NULL | set |

This is the shape the legacy rows already have, so they need no conversion. `legislator_id` is a `people.id`, as in `video_index` (see richmondsunlight.com's CLAUDE.md).

Additions:

1. **`source`**: `enum('legacy','pipeline') NOT NULL DEFAULT 'legacy'`. Every existing row is `legacy`. The pipeline reads, writes and retires only its own rows.
2. **`start_basis`**: how the start was found. `enum('legacy','plate','transcript','chyron')`, NULL for legacy rows. For judging boundaries in staging.
3. **`retired`**: `datetime NULL`. When a rebuild no longer finds a clip, its row is retired rather than deleted, so its link still resolves (see "Links").
4. **`file_id` widened** to `mediumint unsigned`. It is `smallint` (maximum 65,535; files are at about 19,000). `video_index.file_id` and `video_transcript.file_id` are also `smallint`; widening them is optional here but would be cheap to do in the same change. *(Claude's call to include `video_clips` only; flagged for Waldo.)*

Indexes for the new reads: `(source, file_id)`, and `(legislator_id, retired)` and `(bill_id, retired)` for the pages.

### Which rows a page uses

Per video, the same rule the bill and legislator pages already follow: **if a video has pipeline clips, use them; otherwise use its legacy clips.** That keeps a video from showing both, for the few 2020 videos that have legacy clips and pipeline data. Retired rows never appear in lists.

Every existing reader of `video_clips` must skip retired rows: `Video::get_clip()`, `Video::get_clips()`, `Video::person_clips()`, `Video::by_bill()`'s fallback, rs-api `code-section-video.php`, rs-machine `cron/export.php` (`video-index.json`). Those readers otherwise start including pipeline rows on their own, which is wanted.

### A new pipeline stage: `clips`

In rs-video-processor, following the `archive_captions` pattern (CLAUDE.md, "Job state lives in video_jobs"):

- `JobLedger::STAGE_CLIPS`, with jobs that exist only on request (`JobLedger::request()`).
- **Requested** in the same transaction as any write that changes a video's inputs:
  - `SpeakerResultWriter` and `BillResultWriter` (speaker and bill rows),
  - `RawTextResolver` when it sets a `linked_id` (bills and legislators are resolved after detection, sometimes days later),
  - `TranscriptWriter` and `TranscriptRealigner` (start refinement uses the transcript),
  - `BillDetectionReset` (the Senate floor bill redo).
- A queue class and a `bin/` script on `StageRunner`, counted in `PendingWork`, added to `bin/pipeline_parallel.sh` and `deploy/run-pipeline.sh` after resolution.
- The stage only handles videos from 2020 on (the pipeline's era). It never touches `source = 'legacy'` rows.
- A backfill script covers every 2020-on video with resolved speaker or bill rows: dry run by default, `--apply`, `--limit`, `--id` (like `bin/request_archive_captions.php`). With the stage on, it requests jobs; with `--now`, it rebuilds directly without the job queue, which is how staging is filled and how rules are re-tried there.
- New SQL must run on SQLite and MariaDB (CLAUDE.md).

### Finding a speech

Inputs: the video's resolved `legislator` rows in `video_index`, its resolved `bill` rows, and its `video_transcript` lines.

- A **speaker segment** is what `OcrSpeakerExtractor` already produces: from the first frame a name plate is read until a different name is read. It writes only the start (`video_index.time`); the time the plate was **last** seen is computed (`$currentLast`) and thrown away.
- **Start** (in order of preference):
  1. *Transcript.* Look back from when the plate first appears, up to a window (initially 30 seconds), for the caption line where this speaker began: in Senate captions, the nearest line beginning with `>>` (they mark a change of speaker; House captions checked so far have none); otherwise the start of the caption line in progress when the plate appeared. `start_basis = 'transcript'`. Only for transcripts whose timing has been checked (`files.caption_alignment` set).
  2. *Plate.* Otherwise, a fixed lead before the plate first appeared (initially 5 seconds). `start_basis = 'plate'`.
- **End:** the earlier of the next speaker segment's start and, where the transcript has `>>` markers, the start of the next marked line; extended to the end of the caption line in progress; plus a few seconds' padding. Going forward the speaker stage should also record when the plate was last seen (see "Open"), and that becomes the preferred end.
- **Bill:** the bill whose chyron shows for most of the speech, as `store_clips()` used to do. None if no bill chyron overlaps it.
- **Screenshot:** the frame at the speech's start.
- The look-back window, the lead and the padding are starting values, to be tuned in staging.

### Finding a debate

- The video's resolved `bill` rows for one bill, grouped wherever the chyron is absent for more than a threshold. Initially 120 seconds, wider than the pages' 30 seconds, so that a vote or the clerk reading doesn't split a debate; to be tuned in staging.
- **Start:** refined like a speech's, from the first chyron (`start_basis = 'transcript'`, or `'chyron'` with a fixed lead).
- **End:** the last chyron, extended to the end of the caption line in progress, plus padding.

### Rebuilding without breaking links

A rebuild of one video:

1. Works out the video's speeches and debates.
2. Matches each to an existing pipeline row for the same video with the same legislator, bill and kind whose time overlaps most, and updates that row in place (times, basis, screenshot), keeping its `id`. A previously retired row can be matched and un-retired.
3. Inserts the rest.
4. Retires pipeline rows that matched nothing.

All in one transaction.

### Links

- **Speech and debate pages** use the existing route, `/video/clip/{hash}/`, where the hash is a prefix of `MD5(id)`. Legacy clip links keep working, and because rebuilds keep `id`, so do new ones. *(Claude's call. A readable URL with the legislator, bill and date was considered; it would need its own uniqueness rules for a legislator speaking twice on a bill in one meeting, and gains little on a shared link.)*
- **Hash length.** Today's links use 6 hex characters. With 51,000 rows that already collide (by the birthday bound, collisions are likely past a few thousand rows), and `get_clip()` takes whichever row matches first. New links use 10 characters; the route accepts 6 to 10, and a 6-character link resolves as it does now. Look-ups by hash need an indexed column holding `MD5(id)` (or its prefix), rather than computing `SUBSTRING(MD5(id), …)` across the table. *(Claude's call.)*
- **A retired clip's page** still loads: it shows the meeting's video, cued to the retired clip's start, with a short note that this moment could no longer be identified, and no speaker or bill claims.
- **Topic collection pages:** `/legislator/{shortname}/video/{tag}/`, the tag written as a slug (spaces as hyphens, as tags like "high school" exist). Narrowing later becomes query parameters (`?session=2025`, `?meeting=committee`) without changing the path. The page lists that legislator's speeches on bills tagged `{tag}` (`tags` table), newest first, from pipeline and legacy rows alike; the player is cued to the first.
- Pages carry `og:title`, `og:description` and `og:image` (the clip's screenshot), so a posted link shows who, what and when. Title form: "Sen. Danica A. Roem on SB 956, February 10, 2025"; for a debate, "Senate floor debate on SB 956, February 10, 2025".

### Pages

All three use the video-first layout above and the existing clip player (`htdocs/js/clip-player.js`), cued with the clip's start and end, and no autoplay.

- **Speech:** the player; "Sen. {name} on {bill}" with party and district as of the meeting's date (`Video::legislator_join()`); the bill's number and title, linked; the chamber, meeting and date; the transcript of the clip (`Video::transcript_span()`); links to the debate it is part of (a debate row for the same video and bill that contains it), to the speaker's other video, and a copy-link button.
- **Debate:** as above, naming the bill and meeting, and listing the legislators whose speeches fall inside it, each linked to its speech.
- **Topic collection:** the legislator and topic; the player cued to the first speech; then a list of all of them with date, meeting and bill, each selectable in the player and each linked to its own speech page.
- `/video/clip/` with no hash (today, a list of every clip) is removed or redirected. *(Claude's call.)*

### Where people find links

- Each clip in the bill page's player gets a "link to this" option, pointing at its speech or debate page.
- The same on the legislator page.
- The legislator page links to collections for the topics most common among that legislator's speeches.

### For judging results in staging

- An admin view lists a video's clips with their times, `start_basis` and `source`, each linked to its page and to the moment in the full video.
- The backfill script rebuilds one video (`--id`) or many.

## Order of deployment

Staging (staging.richmondsunlight.com) has its own database (Waldo). The pipeline writes only to production. So clips are judged in staging by building them there by hand, and the pipeline doesn't build them in production until Waldo is satisfied.

**In staging:**

1. Apply the schema change to the staging database.
2. Deploy the website changes (readers, pages, links) to staging.
3. Run the backfill, which rebuilds clips directly, pointed at the staging database. Like every `bin/` script, it takes its database from the settings it runs with, so this needs no special code: it is run from a checkout configured with the staging connection. It works from whatever `video_index` and `video_transcript` rows the staging database holds; keeping those current is Waldo's existing process.
4. Judge, change the rules, and rebuild (`--id` or all) as often as needed.

**In production, once Waldo approves:**

1. The schema change.
2. The website changes, which include every existing reader skipping retired rows (website, rs-api, rs-machine export).
3. Turn the `clips` stage on, and run the backfill.

**Off until turned on.** The `clips` stage ships switched off (a setting, off by default). While off, nothing requests clips jobs and `PendingWork` counts none, so no write to `video_index` or `video_transcript` queues work or wakes the instance. The backfill's rebuild still works when run by hand, which is how staging is filled. *(Claude's call.)*

## Constraints

- Never write to production from development; Waldo applies schema changes and runs scripts on the server himself.
- Never commit; Waldo commits.
- No new Composer dependencies in rs-video-processor.
- Don't edit gitignored `includes/` directories (rs-video-processor, rs-machine, rs-api); the website's `htdocs/includes/` is the source for the API's and rs-machine's copies.
- `video_index` reads must exclude `ignored = 'y'` rows (CLAUDE.md).

## Left to the builder

- The exact grouping, look-back and padding values, as starting points for tuning.
- How a speech that spans two bills' chyrons is handled beyond "the bill shown longest".
- Page styling, within the existing site's look and the video-first layout.
- Tests: rs-video-processor unit tests on SQLite for finding clips and for rebuild matching (including keeping ids and retiring); website integration tests in the style of `VideoIntegrationTest`.

## Open

- **Recording when a plate was last seen.** `OcrSpeakerExtractor` computes it and `SpeakerResultWriter` drops it. Recording it gives better speech ends, but only for videos whose speakers are detected after the change; rerunning speaker detection on all 2020-on video would need every screenshot OCRed again. *(Claude's call: record it going forward, store it in a way that doesn't change what `video_index` readers see, and don't rerun old video.)*
- **House captions** have no speaker-change markers in the transcripts checked, so House speech starts will mostly be `'plate'` or "start of the caption line in progress". Staging will show whether that's good enough.
