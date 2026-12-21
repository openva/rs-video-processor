# Pipeline End-to-End Test Fixtures

The end-to-end pipeline test (`tests/Integration/PipelineEndToEndTest.php`) runs a House floor session through every stage, on one SQLite database.

## Binary Dependencies

- **ffmpeg** — used by ScreenshotGenerator to extract frames
- **tesseract** — used by FrameClassifier and BillTextExtractor for OCR

If either is missing, or `house-floor.mp4` is, the test is skipped.

## Fixtures

| File | Source | Notes |
|------|--------|-------|
| `house-site-floor-listing.html` | Checked in | A listing page of video.house.virginia.gov whose first meeting is a floor session (June 29, 2026, Special Session 1). |
| `house-site-floor.html` | Checked in | That meeting's page (`/videos/dBj1dNIQx2s`), with its timeline of speakers, headings and bills. |
| `house-floor.mp4` | `bin/fetch_test_fixtures.php` | A two-minute House floor clip (February 12, 2025), the "downloaded" video. Not checked in. |
| `house-floor.vtt` | Checked in | That clip's captions, the start of what Sliq's page for the session gave. |

The scraped record and the video are of different sessions: the test checks that each stage takes the previous stage's output, not that the speakers or bills found match the record's. The record's date and timeline go through bill detection, speaker detection and metadata indexing as a real one would.

Until December 2026 the record came from Sliq's listing and page (`house-floor-listing.json`, `house-floor-video.html`), through the Sliq scraper, which was removed when the House left Sliq.
