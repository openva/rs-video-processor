#!/usr/bin/env bash
#
# start_processor.sh
#
# Starts a video processor now, rather than waiting for rs-machine to do it
# (cron/start_video_processor.php there, three times a day, when there is
# work). It makes the same launch: a disposable EC2 instance from the
# rs-video-processor launch template, on Spot or, if Spot is refused, on
# demand. The instance runs the pipeline until nothing is left to do, then
# deletes itself. Does nothing if a processor is already running. Once the
# instance is running, prints its IP address.
#
# Requirements:
#   - AWS CLI (brew install awscli), with credentials that can launch
#     instances from the template
#
# Usage:
#   ./scripts/start_processor.sh             # c7a.xlarge, four CPUs
#   ./scripts/start_processor.sh --small     # t3a.medium, for uploads and transcripts
#   ./scripts/start_processor.sh --dry-run   # ask EC2 if it would work; launch nothing

set -euo pipefail

# Keep these the same as rs-machine's VideoProcessorLauncher and VideoProcessorSize.
REGION="us-east-1"
TEMPLATE="rs-video-processor"
ROLE_TAG="video-processor"
LARGE="c7a.xlarge"
SMALL="t3a.medium"
SPOT='{"MarketType":"spot","SpotOptions":{"SpotInstanceType":"one-time","InstanceInterruptionBehavior":"terminate"}}'

LOG_GROUP="/rs-video-processor/pipeline"

type="$LARGE"
dry_run=false
for arg in "$@"; do
  case "$arg" in
    --small) type="$SMALL" ;;
    --dry-run) dry_run=true ;;
    -h|--help) sed -n '3,/^$/s/^# \{0,1\}//p' "$0"; exit 0 ;;
    *) echo "Unknown option: $arg (try --help)" >&2; exit 2 ;;
  esac
done

if ! command -v aws >/dev/null; then
  echo "The AWS CLI is not installed (brew install awscli)." >&2
  exit 1
fi

# A failure here stops the script, so it never launches a second processor
# because it couldn't see the first.
running=$(aws ec2 describe-instances --region "$REGION" \
  --filters "Name=tag:Role,Values=$ROLE_TAG" "Name=instance-state-name,Values=pending,running" \
  --query 'Reservations[].Instances[].[InstanceId,InstanceType,State.Name,PublicIpAddress]' --output text)
if [[ -n "$running" ]]; then
  echo "A video processor is already running:"
  echo "$running"
  exit 0
fi

# Launch one processor and print its ID. Extra arguments go to run-instances.
launch() {
  aws ec2 run-instances --region "$REGION" \
    --launch-template "LaunchTemplateName=$TEMPLATE,Version=\$Default" \
    --instance-type "$type" --count 1 \
    --query 'Instances[0].InstanceId' --output text "$@"
}

if [[ "$dry_run" == true ]]; then
  # EC2 answers a dry run with an error either way; this one means yes.
  answer=$(launch --dry-run --instance-market-options "$SPOT" 2>&1) || true
  if [[ "$answer" == *DryRunOperation* ]]; then
    echo "EC2 would launch a $type on Spot. Nothing was launched."
    exit 0
  fi
  echo "EC2 would refuse the launch: $answer" >&2
  exit 1
fi

market="Spot"
if ! id=$(launch --instance-market-options "$SPOT"); then
  echo "Spot was refused; launching on demand instead." >&2
  market="on demand"
  id=$(launch)
fi

echo "Launched $id ($type, $market). It deletes itself when the pipeline is done."

# The public address is assigned only once the instance is running. A failed
# wait (Spot reclaimed at once, say) shouldn't hide that the launch happened.
echo "Waiting for it to start..."
if aws ec2 wait instance-running --region "$REGION" --instance-ids "$id"; then
  ip=$(aws ec2 describe-instances --region "$REGION" --instance-ids "$id" \
    --query 'Reservations[0].Instances[0].PublicIpAddress' --output text)
  echo "Its IP address is $ip."
else
  echo "It didn't reach the running state; check it in the EC2 console." >&2
fi
echo
echo "To watch it, once it has booted:"
echo "  aws logs tail $LOG_GROUP --region $REGION --log-stream-name-prefix $id --follow"
