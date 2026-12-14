# Disposable video processor instances: design

November 24, 2026. Spans rs-video-processor (a new `terraform/` and `image/`, a split `deploy/deploy.sh`) and rs-machine (`cron/start_video_processor.php`).

## Why

The video processor is one hand-built EC2 instance (`i-05a12457e82c9aed5`) that rs-machine starts when there is work and that stops itself when done. In October and November 2026 it ran about 350 hours a month as a c7a.xlarge, and its 125 GB disk is paid for all month, stopped or not.

Phase 1 (rs-machine's `VideoProcessorSize`) already starts it as a t3a.medium when only archive and transcript work is waiting. This phase goes further:

- **Nothing is paid for while there's no work.** Each run launches a fresh instance from a prepared disk image, and the instance deletes itself (disk included) when done.
- **Spot pricing.** The pipeline already survives an instance vanishing mid-job: `video_jobs` counts attempts and `reset_stale_claims.php` releases claims older than three hours. So it can run on Spot, which on November 24 cost $0.068–0.10 an hour for a c7a.xlarge (on demand: $0.205) and $0.0124 for a t3a.medium ($0.0376).
- **The setup is written down.** Today the instance is whatever `deploy.sh` and years of hand changes made it. Terraform and an image recipe describe it, so it can be rebuilt, reviewed and changed through pull requests.

Estimated monthly cost at November's load, half the hours heavy and half light:

| | Compute | Disk | Other | Total |
|---|---|---|---|---|
| Before phase 1 | 350 h × $0.205 = $72 | $10 | | **$82** |
| After phase 1 | 175 h × $0.205 + 175 h × $0.0376 = $42 | $10 | | **$52** |
| This design | 175 h × ~$0.085 + 175 h × ~$0.0125 = $17 | ~$5 (only while running) | ~$1.50 (image snapshot, logs) | **~$24** |

Spot prices move; the estimate uses November 24's.

## Decisions made

- **Scope:** the video processor only, in `rs-video-processor/terraform/`. RS Web, RS Machine and the S3 buckets are not managed here.
- **Spot first, on demand as fallback,** for both sizes. Work never waits on Spot capacity.
- **Waldo applies.** GitHub Actions runs `terraform plan` on pull requests; `terraform apply` and `packer build` are run by hand from the Mac.

## Non-goals

- Running two instances at once (for example a small archive instance beside a large one). At most one processor runs, as now.
- Moving the application's own AWS keys (in `settings.inc.php`) to the instance role. The role covers only what's needed before the code and settings arrive, plus metrics and logs. Possible later.
- Managing the S3 buckets, the deploy bundle, RS Web or RS Machine in Terraform.
- Changing the pipeline itself.

## How a run works

1. rs-machine's cron decides there is work, as today, and picks a size (`VideoProcessorSize`).
2. It asks EC2 whether a processor is already pending or running, by tag (`Role=video-processor`) rather than by instance ID. If so, it stops there.
3. It calls `RunInstances` with the launch template, the chosen type, and Spot market options. If Spot is refused (no capacity, price, quota), it calls `RunInstances` again on demand. Both failing is logged at level 6, as a failed start is today.
4. The instance boots from the prepared image. `update-from-s3.service` downloads the latest deploy bundle (the fresh instance has no ETag file, so always) using the instance role, and runs `deploy.sh`, now only the quick configuration part.
5. `video-pipeline.service` runs the pipeline in drain mode, unchanged.
6. `auto-shutdown.sh` shuts the instance down as today. The launch template sets "shut down means terminate", so the instance and its disk are deleted.

If AWS reclaims a Spot instance, the jobs it held are released after three hours by `reset_stale_claims.php` and taken by a later run. An archive upload interrupted partway is safe: the identifier is fixed and a retry asks the archive before uploading.

## Components

### Disk image (`image/video-processor.pkr.hcl`, Packer)

Starts from Canonical's latest Ubuntu 24.04 amd64 image and runs a new `deploy/provision.sh`: everything in today's `deploy.sh` that installs software (apt packages, the PHP 8.4 PPA, deno, the AWS CLI, Python requirements, yt-dlp, the CloudWatch agent, the swap file, the time zone) plus the systemd units and the guard file `/home/ubuntu/video-processor.txt`. It writes `/etc/rs-video-processor-image` with the build date.

Packer publishes the new image's ID to the SSM parameter `/rs-video-processor/image-id`. The launch template reads its image from that parameter (`resolve:ssm:`), so a new image takes effect at the next run without a `terraform apply`. Packer has no pruning of its own, so `image/prune.sh`, run after a build, keeps the newest three images and deletes older ones with their snapshots.

Rebuild when `provision.sh` or `requirements.txt` changes, and monthly for security updates (boot no longer runs `unattended-upgrades`, which took minutes every start). Building takes about ten minutes and is run by hand: `packer build image/`.

### Boot-time configuration (`deploy/deploy.sh`, slimmed)

What stays: installing and enabling the systemd units from the bundle, writing `ia.ini` from the settings, loading the CloudWatch agent configuration. Everything that installs software runs only if `/etc/rs-video-processor-image` is absent, so the current instance keeps working unchanged until it is retired.

### YouTube cookies

`/home/ubuntu/youtube-cookies.txt` is copied onto the instance by hand today and would be lost with each instance. It moves to the deploy bucket (`s3://deploy.richmondsunlight.com/rs-video-processor/youtube-cookies.txt`), and `deploy.sh` fetches it at boot. `scripts/fetch_youtube_uploads.sh` (the manual path when cookies fail) is unaffected.

### Logs (CloudWatch Logs)

The journal disappears with the instance, and today it's where a failed run is investigated after the fact. rsyslog copies the journal, the pipeline's output included, to `/var/log/syslog`, and the CloudWatch agent sends that file (and `cloud-init-output.log`) to the log group `/rs-video-processor/pipeline`, one stream per instance, kept 30 days. `journalctl` still works while logged in. At most tens of MB a day: under $1 a month. Slack and the `logs` table carry on as now.

### Terraform (`terraform/`)

State in the existing private deploy bucket, key `terraform/rs-video-processor.tfstate`, with S3 native locking (`use_lockfile`, Terraform 1.10 or later). No DynamoDB table.

Resources:

- **Instance role and profile** `rs-video-processor`: read the deploy bundle and the cookies object, `CloudWatchAgentServerPolicy`, write to the log group. Phase 1's hand-made role of the same name is imported (`terraform import`), not recreated.
- **Launch template** `rs-video-processor`: image from the SSM parameter, default type c7a.xlarge, the subnet and `ssh-only` security group and `waldo` key pair the instance uses today (read as data sources, not managed), a gp3 root disk deleted on termination, shutdown behavior *terminate*, IMDSv2 required, and tags `Role=video-processor` on the instance and disk.
- **Log group** `/rs-video-processor/pipeline`, 30-day retention.
- **The Spot service-linked role** (`AWSServiceRoleForEC2Spot`). The account has never used Spot, so it doesn't exist yet, and without it rs-machine's first Spot request would need permission to create IAM roles.
- **rs-machine's permissions**: a managed policy attached to the IAM user `Travis` (read as a data source), allowing `RunInstances` only with this launch template, `iam:PassRole` for the instance role only, `CreateTags` only during launch, and `DescribeInstances`. It replaces the inline `StartVideoProcessor` policy and phase 1's `ModifyInstanceAttribute` once the old instance is retired.
- **GitHub Actions plan role**: an OIDC role this repository's workflows can assume, with `ReadOnlyAccess` and read access to the state object, so pull requests show a `terraform plan` (run with `-lock=false`). No credentials stored in GitHub for it.

### rs-machine (`cron/start_video_processor.php`)

- Finds a running processor by tag instead of by `VIDEO_PROCESSOR_INSTANCE_ID`.
- Launches with `RunInstances` (launch template, type from `VideoProcessorSize`, Spot then on demand). The burstable-credit setting is sent only for t-family types.
- The stopped-instance branch and `ModifyInstanceAttribute` go once the old instance is retired.
- The logic that picks Spot or on demand and reads the response goes in a small `RsMachine` class with tests, as `VideoProcessorSize` did.

### Getting a shell

The instance's address changes every run. `scripts/processor_ssh.sh` finds the running processor by tag and connects. Logging in still holds off the shutdown, as today.

## Changing over

1. Split `deploy.sh` (works on the current instance; deploy and watch a normal run).
2. `terraform apply`: role (imported), launch template, log group, rs-machine policy, plan role. Nothing launches from the template yet.
3. Build the first image; launch one instance from the template by hand (`aws ec2 run-instances --launch-template LaunchTemplateName=rs-video-processor`) and watch a run end to end, including termination.
4. Deploy rs-machine's launch code. The first scheduled run launches a disposable instance.
5. Keep the old instance stopped for two weeks as a fallback, with rs-machine able to start it by a setting. Then snapshot its disk and terminate it.

## Risks

- **Spot interruptions during session.** A reclaimed c7a.xlarge loses up to three hours on its claimed jobs before they're retried. If this happens often, set c7a.xlarge to on demand (one setting in rs-machine).
- **Boot time.** Each run now downloads the bundle and configures. Measured target: pipeline started within three minutes of launch. Today's boots run `apt-get update` and `unattended-upgrades` and are slower than that.
- **Stale image.** Security updates arrive only with a rebuilt image. The monthly rebuild is a calendar reminder, not automated.
- **Disk size.** 125 GB is today's size. The CloudWatch agent's `disk used_percent` from phase 1 will show the real need; a smaller disk saves a little per running hour.
- **Lost files on the instance.** Anything not listed above that someone put on the current instance by hand would be missing. Before changing over, compare its home directory with a freshly built instance.

## Testing

- `terraform fmt -check`, `terraform validate` and `terraform plan` in GitHub Actions on every pull request touching `terraform/`.
- `packer validate` in the same workflow for `image/`.
- rs-machine: unit tests for the launch class (Spot accepted, Spot refused then on demand, both refused, a processor already running), with a mocked EC2 client.
- The first image is checked by hand with one end-to-end run (change-over step 2).

## Prerequisites

- Terraform 1.10 or later and Packer on the Mac (`brew install hashicorp/tap/terraform hashicorp/tap/packer`).
- Phase 1's IAM role exists (so it can be imported).
