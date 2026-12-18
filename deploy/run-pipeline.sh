#!/usr/bin/env bash
set -euo pipefail

# Run the full video processing pipeline.
# This script is called after boot/update to process any pending videos.
#
# Default mode: Runs in a loop for up to 110 minutes, then exits to allow auto-shutdown.
# Drain mode (--drain): Runs the parallel pipeline in a loop until all queues are
#   empty, the time limit is reached, or the pending count stops dropping. This is
#   what video-pipeline.service runs on boot.

APP_DIR="${APP_DIR:-/home/ubuntu/video-processor}"
GUARD_FILE="${GUARD_FILE:-/home/ubuntu/video-processor.txt}"
MAX_RUNTIME_SECONDS="${MAX_RUNTIME_SECONDS:-6600}"  # 1 hour 50 minutes default
MAX_DRAIN_RUNTIME_SECONDS="${MAX_DRAIN_RUNTIME_SECONDS:-21600}"  # 6 hours default
IDLE_CONFIRM_SECONDS="${IDLE_CONFIRM_SECONDS:-60}"  # pause between the two idle checks
MAX_STALLED_PASSES="${MAX_STALLED_PASSES:-3}"  # drain passes allowed without the pending count dropping
DRAIN_MODE=false

# Parse arguments
for arg in "$@"; do
  case "$arg" in
    --drain) DRAIN_MODE=true ;;
  esac
done

if [[ ! -f "$GUARD_FILE" ]]; then
  echo "Guard file not found (${GUARD_FILE}); skipping pipeline."
  exit 0
fi

cd "$APP_DIR"

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"


# Every queue reads the video_jobs table and the importer reads video_sources.
# Without them nothing below can work, so stop here if either is missing.
if ! php bin/check_schema.php; then
  echo "ERROR: pipeline tables are missing; not running the pipeline." >&2
  exit 1
fi

# Run one pipeline step; log failures but never abort the session over one step.
run_step() {
  local name="$1"; shift
  echo "=== ${name} ==="
  local status=0
  "$@" || status=$?
  if [[ $status -ne 0 ]]; then
    echo "WARNING: step '${name}' failed with exit code ${status} — continuing with next step"
  fi
}

# Write one line to the application log (and so to Slack, at level 5 and above).
# Best-effort: a logging failure must never stop the pipeline.
log_message() {
  php -r 'require "includes/settings.inc.php"; require "includes/class.Log.php"; (new Log())->put($argv[1], (int) $argv[2]);' "$1" "${2:-3}" || true
}

# Why the loop below stopped, for the summary at the end.
STOP_REASON="the loop ended unexpectedly"

# Record start time
START_TIME=$(date +%s)
echo "Starting video processing pipeline at $(date)"

# Report the public IP, which changes every time the instance starts,
# so it is posted to Slack (level 5). Asks the EC2 metadata service (IMDSv2); off
# EC2 the requests time out after a second and nothing is posted.
imds() {
  curl -sf --max-time 1 -H "X-aws-ec2-metadata-token: ${IMDS_TOKEN}" "http://169.254.169.254/latest/meta-data/$1" || true
}
IMDS_TOKEN=$(curl -sf --max-time 1 -X PUT "http://169.254.169.254/latest/api/token" \
  -H "X-aws-ec2-metadata-token-ttl-seconds: 60" || true)
if [[ -n "$IMDS_TOKEN" ]]; then
  PUBLIC_IP=$(imds public-ipv4)
  if [[ -n "$PUBLIC_IP" ]]; then
    log_message "Video processor started at ${PUBLIC_IP}." 5
  else
    log_message "Video processor started at $(imds local-ipv4) (private IP; it has no public one)." 5
  fi
fi

if [[ "$DRAIN_MODE" == true ]]; then
  echo "Running in DRAIN mode (parallel pipeline, loop until all queues empty)"
else
  echo "Will run for up to $((MAX_RUNTIME_SECONDS / 60)) minutes"
fi

# Function to run one sequential pipeline pass (default mode)
run_pipeline_pass() {
  local pass_num=$1
  echo ""
  echo "=========================================="
  echo "Pipeline pass #${pass_num} started at $(date)"
  echo "=========================================="

  run_step "Step 1: Scraping and syncing videos" php bin/pipeline.php

  run_step "Step 2a: Generating upload manifest" php bin/generate_upload_manifest.php
  run_step "Step 2b: Processing manual uploads" php bin/process_uploads.php
  run_step "Step 2c: Regenerating upload manifest" php bin/generate_upload_manifest.php

  # Release claims orphaned by crashed/interrupted jobs so they get retried.
  run_step "Step 3: Releasing stale job claims" php bin/reset_stale_claims.php

  # Download non-YouTube videos (House Sliq, Senate Granicus) to S3.
  # YouTube videos are excluded inside VideoDownloadQueue — cookies expire too
  # quickly for server-side yt-dlp; use scripts/fetch_youtube_uploads.sh locally.
  run_step "Step 4: Downloading videos to S3" php bin/fetch_videos.php --limit=10

  run_step "Step 5: Generating screenshots" php bin/generate_screenshots.php --limit=5

  run_step "Step 6a: Storing transcripts made elsewhere" php bin/transcribe_backlog.php --sync
  run_step "Step 6b: Generating transcripts" php bin/generate_transcripts.php --limit=5

  run_step "Step 7: Repairing committee classifications" php bin/repair_committee_classification.php --limit=50
  run_step "Step 8: Repairing missing manifests" php bin/repair_manifests.php --limit=50

  run_step "Step 9: Detecting bills" php bin/detect_bills.php --limit=5

  run_step "Step 10: Detecting speakers" php bin/detect_speakers.php --limit=5

  run_step "Step 11: Resolving raw text" php bin/resolve_raw_text.php
  run_step "Step 11b: Auditing recent links" php bin/audit_data.php --recent-days=30 --alert

  run_step "Step 11c: Matching voices" php bin/detect_voices.php --limit=5
  run_step "Step 11d: Building voiceprints" php bin/build_voiceprints.php
  run_step "Step 11e: Matching voices again" php bin/detect_voices.php --rematch --limit=200

  run_step "Step 12: Archiving videos" php bin/upload_archive.php --limit=10

  run_step "Step 13: Sending new captions to the Internet Archive" php bin/sync_archive_captions.php --limit=10

  echo "Pipeline pass #${pass_num} complete at $(date)"
}

# Function to run one parallel pipeline pass (drain mode)
run_drain_pass() {
  local pass_num=$1
  echo ""
  echo "=========================================="
  echo "Drain pass #${pass_num} started at $(date)"
  echo "=========================================="

  local status=0
  "$APP_DIR/bin/pipeline_parallel.sh" || status=$?
  if [[ $status -ne 0 ]]; then
    echo "WARNING: drain pass #${pass_num} exited with code ${status} — continuing"
  fi

  echo "Drain pass #${pass_num} complete at $(date)"
}

# Function to check pending work (drain mode)
check_pending() {
  local output
  output=$("$SCRIPT_DIR/check-pending-work.sh")
  local count
  count=$(echo "$output" | tail -1)
  echo "$output" | head -n -1 >&2 || true
  echo "$count"
}

# Run pipeline in a loop
pass_count=0
prev_pending=-1
stalled_passes=0

if [[ "$DRAIN_MODE" == true ]]; then
  # Drain mode: loop until no pending work remains
  while true; do
    pass_count=$((pass_count + 1))
    run_drain_pass "$pass_count"

    echo ""
    echo "Checking for remaining work..."
    PENDING_COUNT=$(check_pending)

    CURRENT_TIME=$(date +%s)
    ELAPSED=$((CURRENT_TIME - START_TIME))
    echo "Time elapsed: $((ELAPSED / 60)) minutes"

    if [[ "$PENDING_COUNT" -eq 0 ]]; then
      echo "All queues empty — drain complete."
      STOP_REASON="nothing was left to process"
      break
    fi

    if [[ $ELAPSED -ge $MAX_DRAIN_RUNTIME_SECONDS ]]; then
      echo "Drain time limit reached ($((MAX_DRAIN_RUNTIME_SECONDS / 60)) minutes) with $PENDING_COUNT items still pending."
      STOP_REASON="the $((MAX_DRAIN_RUNTIME_SECONDS / 60))-minute limit was reached with ${PENDING_COUNT} item(s) still pending"
      break
    fi


    # If the count is not dropping, more passes will not help: what is left is
    # failing or waiting on something outside this machine. Stop and shut down.
    if [[ $prev_pending -ge 0 && $PENDING_COUNT -ge $prev_pending ]]; then
      stalled_passes=$((stalled_passes + 1))
    else
      stalled_passes=0
    fi
    prev_pending=$PENDING_COUNT
    if [[ $stalled_passes -ge $MAX_STALLED_PASSES ]]; then
      echo "Pending count has not dropped for ${stalled_passes} passes (${PENDING_COUNT} pending); stopping."
      STOP_REASON="the pending count stopped dropping (${PENDING_COUNT} item(s) after ${stalled_passes} passes without progress)"
      break
    fi

    echo "$PENDING_COUNT items still pending — starting next pass."
  done
else
  # Default mode: loop until time limit
  while true; do
    pass_count=$((pass_count + 1))
    run_pipeline_pass "$pass_count"

    CURRENT_TIME=$(date +%s)
    ELAPSED=$((CURRENT_TIME - START_TIME))
    REMAINING=$((MAX_RUNTIME_SECONDS - ELAPSED))

    echo ""
    echo "Time elapsed: $((ELAPSED / 60)) minutes"
    echo "Time remaining: $((REMAINING / 60)) minutes"

    if [[ $ELAPSED -ge $MAX_RUNTIME_SECONDS ]]; then
      echo "Time limit reached after $pass_count pipeline pass(es)"
      STOP_REASON="the time limit was reached"
      break
    fi

    # Exit as soon as there is nothing left to do, rather than idling out the
    # full time limit on an expensive instance. A queue can read as empty for a
    # moment mid-flight (e.g. a video downloaded but not yet screenshot-queued),
    # so require two empty checks separated by a pause before believing it.
    echo ""
    echo "Checking for remaining work..."
    PENDING_COUNT=$(check_pending)
    if [[ "$PENDING_COUNT" -eq 0 ]]; then
      echo "No pending work found; re-checking in ${IDLE_CONFIRM_SECONDS}s to confirm."
      sleep "$IDLE_CONFIRM_SECONDS"
      PENDING_COUNT=$(check_pending)
      if [[ "$PENDING_COUNT" -eq 0 ]]; then
        echo "All queues empty on two consecutive checks — pipeline complete after $pass_count pass(es)."
        STOP_REASON="nothing was left to process"
        break
      fi
      echo "Work appeared on re-check ($PENDING_COUNT items); continuing."
    else
      echo "$PENDING_COUNT items still pending."
    fi

    # Brief pause between passes to avoid hammering the system
    echo "Waiting 10 seconds before next pass..."
    sleep 10
  done
fi

echo ""
echo "=========================================="
echo "Pipeline completed $pass_count pass(es) at $(date)"
CURRENT_TIME=$(date +%s)
ELAPSED=$((CURRENT_TIME - START_TIME))
echo "Total runtime: $((ELAPSED / 60)) minutes"
echo "=========================================="

log_message "Video pipeline stopped after ${pass_count} pass(es) and $((ELAPSED / 60)) minutes: ${STOP_REASON}." 3
