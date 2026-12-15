#!/usr/bin/env bash
set -euo pipefail

# Auto-shutdown script for the video processor EC2 instance.
# Shuts down the instance when:
#   1. No bin/ script is running (one started by hand, perhaps in tmux)
#   2. No SSH sessions are active
#
# This script runs after the pipeline completes (ExecStopPost of
# video-pipeline.service) and every 15 minutes while idle (idle-shutdown.sh).

APP_DIR="${APP_DIR:-/home/ubuntu/video-processor}"
GUARD_FILE="${GUARD_FILE:-/home/ubuntu/video-processor.txt}"

if [[ ! -f "$GUARD_FILE" ]]; then
  echo "Guard file not found (${GUARD_FILE}); skipping shutdown check."
  exit 0
fi

# Check for active SSH sessions
check_ssh_sessions() {
  # Count users logged in via multiple methods for reliability
  local who_count pts_count users_count sshd_count w_count max_count

  # Method 1: who command (shows all logged-in users)
  who_count=$(who | wc -l)

  # Method 2: pts terminals specifically
  pts_count=$(who | grep -c 'pts/' || true)

  # Method 3: users command
  users_count=$(users | wc -w)

  # Method 4: w command
  w_count=$(w -h | wc -l)

  # Method 5: Check for active sshd processes (most reliable)
  # Look for sshd processes that have a pts associated (actual sessions, not just the daemon)
  sshd_count=$(pgrep -a sshd | grep -c 'sshd:.*@pts' || true)

  # Debug output
  echo "DEBUG: who_count=$who_count, pts_count=$pts_count, users_count=$users_count, w_count=$w_count, sshd_count=$sshd_count" >&2

  # Use the maximum count from all methods for safety
  max_count=$who_count
  [[ $pts_count -gt $max_count ]] && max_count=$pts_count
  [[ $users_count -gt $max_count ]] && max_count=$users_count
  [[ $w_count -gt $max_count ]] && max_count=$w_count
  [[ $sshd_count -gt $max_count ]] && max_count=$sshd_count

  echo "$max_count"
}

# Check if there's pending work in the database
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
check_pending_work() {
  "$SCRIPT_DIR/check-pending-work.sh"
}

# A script someone started by hand, perhaps in tmux, where a detached session
# does not count as a login. Until December 2026 only idle-shutdown.sh checked
# this, so a pipeline run ending after its starter logged out shut the
# instance down under a repair still running.
check_bin_scripts() {
  if pgrep -f 'php .*bin/' >/dev/null; then
    echo "A bin/ script is still running; will not shut down."
    pgrep -af 'php .*bin/' || true
    return 0
  fi
  return 1
}

echo "=== Auto-shutdown check at $(date) ==="

if check_bin_scripts; then
  exit 0
fi

# Check SSH sessions
echo "Checking for active users..."
who
echo "---"
SSH_SESSIONS=$(check_ssh_sessions)
echo "Detected $SSH_SESSIONS active session(s)"

if [[ "$SSH_SESSIONS" -gt 0 ]]; then
  echo "Active SSH sessions detected ($SSH_SESSIONS); will not shut down."
  if [[ -z "${QUIET:-}" ]]; then
    echo "Video processor has finished, but not shutting down because you're logged in. It will shut down within 15 minutes of everyone logging out, or now with: sudo shutdown -h now" | wall
  fi
  exit 0
fi

# Check for pending work (for logging only - no longer blocks shutdown)
echo "Checking for pending work..."
PENDING_WORK=$(check_pending_work)

# Extract just the number (last line of output)
PENDING_COUNT=$(echo "$PENDING_WORK" | tail -1)

if [[ "$PENDING_COUNT" -gt 0 ]]; then
  echo "Pending work detected ($PENDING_COUNT items), but proceeding with shutdown anyway (the pipeline has stopped)."
  echo "$PENDING_WORK" | head -n -1  # Show the breakdown
else
  echo "No pending work detected."
fi

echo "No SSH sessions detected."
echo "Initiating shutdown..."
if command -v php >/dev/null 2>&1; then
  # Say what is actually true. This used to claim "no pending work" on every
  # shutdown, including the ones that leave work for the next boot.
  if [[ "$PENDING_COUNT" -gt 0 ]]; then
    SHUTDOWN_MESSAGE="Auto-shutdown initiated: the pipeline stopped with ${PENDING_COUNT} item(s) still pending; no active SSH session."
  else
    SHUTDOWN_MESSAGE="Auto-shutdown initiated: no pending work and no active SSH session."
  fi
  php -r 'require $argv[1] . "/includes/settings.inc.php"; require $argv[1] . "/includes/class.Log.php"; (new Log())->put($argv[2], 3);' "$APP_DIR" "$SHUTDOWN_MESSAGE" || true
fi

# Give a brief grace period for any last-minute connections
sleep 10

# Final SSH check before shutdown
SSH_SESSIONS=$(check_ssh_sessions)
if [[ "$SSH_SESSIONS" -gt 0 ]]; then
  echo "SSH session connected during grace period; aborting shutdown."
  echo "Video processor has finished, but not shutting down because you're logged in. It will shut down within 15 minutes of everyone logging out, or now with: sudo shutdown -h now" | wall
  exit 0
fi

if check_bin_scripts; then
  exit 0
fi

# Shut down the instance
echo "Proceeding with shutdown now."
sudo shutdown -h +1
