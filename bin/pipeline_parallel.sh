#!/bin/bash

# Parallel video processing pipeline
# Runs the entire video processing workflow with parallel workers for each stage

set -e

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# Run one sequential step; log failures but never abort the pass over one step.
# (Parallel worker stages below manage their own per-worker failures.)
run_step() {
  local name="$1"; shift
  local status=0
  "$@" || status=$?
  if [[ $status -ne 0 ]]; then
    echo "WARNING: step '${name}' failed with exit code ${status} — continuing"
  fi
}

# Configuration (can be overridden via environment variables)
FETCH_WORKERS=${FETCH_WORKERS:-3}
SCREENSHOT_WORKERS=${SCREENSHOT_WORKERS:-4}
TRANSCRIPT_WORKERS=${TRANSCRIPT_WORKERS:-3}
BILL_WORKERS=${BILL_WORKERS:-3}
SPEAKER_WORKERS=${SPEAKER_WORKERS:-3}
ARCHIVE_WORKERS=${ARCHIVE_WORKERS:-2}

JOBS_PER_WORKER=${JOBS_PER_WORKER:-5}
# Videos whose audio the voice stage reads per pass, by one worker.
VOICE_JOBS=${VOICE_JOBS:-5}


# The queues need the video_jobs and video_sources tables; stop if either is missing.
if ! php "$SCRIPT_DIR/check_schema.php"; then
  echo "ERROR: pipeline tables are missing; not running the pipeline." >&2
  exit 1
fi

echo "========================================"
echo "Parallel Video Processing Pipeline"
echo "========================================"
echo ""

# Step 1: Scrape and import metadata
echo "[1/9] Scraping and importing metadata..."
run_step "scrape and import" php "$SCRIPT_DIR/pipeline.php"
echo ""

# Step 2: Generate upload manifest and process staged uploads
echo "[2/9] Processing upload manifest and staged uploads..."
run_step "generate upload manifest" php "$SCRIPT_DIR/generate_upload_manifest.php"
run_step "process uploads" php "$SCRIPT_DIR/process_uploads.php"
run_step "regenerate upload manifest" php "$SCRIPT_DIR/generate_upload_manifest.php"
echo ""

# Step 2.5: Release claims orphaned by crashed/interrupted jobs
echo "[2.5/9] Releasing stale job claims..."
run_step "release stale claims" php "$SCRIPT_DIR/reset_stale_claims.php"
echo ""

# Step 3: Download non-YouTube videos to S3 (parallel)
# YouTube videos are skipped by VideoDownloadQueue — they're downloaded locally
# via scripts/fetch_youtube_uploads.sh and staged in S3 uploads/ instead.
echo "[3/9] Downloading videos to S3 ($FETCH_WORKERS workers)..."
pids=()
for i in $(seq 1 "$FETCH_WORKERS"); do
    php "$SCRIPT_DIR/fetch_videos.php" --limit="$JOBS_PER_WORKER" &
    pids+=($!)
done
for pid in "${pids[@]}"; do wait "$pid" || true; done
echo "✓ Video downloads complete"
echo ""

# Step 4: Repair committee classifications and manifests
echo "[4/9] Repairing committee classifications and manifests..."
run_step "repair committee classifications" php "$SCRIPT_DIR/repair_committee_classification.php" --limit=50
run_step "repair manifests" php "$SCRIPT_DIR/repair_manifests.php" --limit=50
echo ""

# Step 5: Generate screenshots (parallel)
echo "[5/9] Generating screenshots ($SCREENSHOT_WORKERS workers)..."
pids=()
for i in $(seq 1 "$SCREENSHOT_WORKERS"); do
    php "$SCRIPT_DIR/generate_screenshots.php" --limit="$JOBS_PER_WORKER" &
    pids+=($!)
done
for pid in "${pids[@]}"; do wait "$pid" || true; done
echo "✓ Screenshot generation complete"
echo ""

# Transcripts made on Waldo's Mac for old uncaptioned videos: store what it
# has sent, and publish the list of what is still waiting for it.
run_step "transcripts made elsewhere" php "$SCRIPT_DIR/transcribe_backlog.php" --sync
echo ""

# Step 6: Process transcripts, bills, and speakers in parallel
# These can all run simultaneously since they depend on different inputs
echo "[6/9] Processing transcripts, bills, and speakers in parallel..."
pids=()

# Transcripts (depends on videos)
for i in $(seq 1 "$TRANSCRIPT_WORKERS"); do
    php "$SCRIPT_DIR/generate_transcripts.php" --limit="$JOBS_PER_WORKER" &
    pids+=($!)
done

# Bill detection (depends on screenshots)
for i in $(seq 1 "$BILL_WORKERS"); do
    php "$SCRIPT_DIR/detect_bills.php" --limit="$JOBS_PER_WORKER" &
    pids+=($!)
done

# Speaker detection (depends on screenshots for House, uses diarization for Senate)
for i in $(seq 1 "$SPEAKER_WORKERS"); do
    php "$SCRIPT_DIR/detect_speakers.php" --limit="$JOBS_PER_WORKER" &
    pids+=($!)
done

for pid in "${pids[@]}"; do wait "$pid" || true; done
echo "✓ Transcripts, bills, and speakers complete"
echo ""

# Step 7: Resolve raw text to database references
echo "[7/9] Resolving raw text..."
run_step "resolve raw text" php "$SCRIPT_DIR/resolve_raw_text.php"
run_step "audit recent links" php "$SCRIPT_DIR/audit_data.php" --recent-days=30 --alert
echo ""

# Voices, once speakers are linked: voiceprints are learned from those links. One
# worker, alone, because it uses every core and the small instance has 4 GB. The
# service sets OMP_THREAD_LIMIT=1 for Tesseract, which would hold PyTorch to one
# core too, so it is unset here.
echo "Matching voices..."
run_step "match voices" env -u OMP_THREAD_LIMIT php "$SCRIPT_DIR/detect_voices.php" --limit="$VOICE_JOBS"
run_step "build voiceprints" php "$SCRIPT_DIR/build_voiceprints.php"
run_step "match voices again" php "$SCRIPT_DIR/detect_voices.php" --rematch --limit=200
echo ""

# Step 8: Upload to Internet Archive (parallel)
echo "[8/9] Uploading to Internet Archive ($ARCHIVE_WORKERS workers)..."
pids=()
for i in $(seq 1 "$ARCHIVE_WORKERS"); do
    php "$SCRIPT_DIR/upload_archive.php" --limit="$JOBS_PER_WORKER" &
    pids+=($!)
done
for pid in "${pids[@]}"; do wait "$pid" || true; done
# New captions for videos already on the Internet Archive (one worker is plenty).
run_step "send captions to the Internet Archive" php "$SCRIPT_DIR/sync_archive_captions.php" --limit="$JOBS_PER_WORKER"
echo "✓ Archive uploads complete"
echo ""

# Step 9: Repair Archive URLs (convert details URLs to direct MP4 URLs)
echo "[9/9] Repairing Archive URLs..."
run_step "repair archive URLs" php "$SCRIPT_DIR/repair_archive_urls.php"
echo "✓ Archive URL repair complete"
echo ""

echo "========================================"
echo "Pipeline Complete!"
echo "========================================"
