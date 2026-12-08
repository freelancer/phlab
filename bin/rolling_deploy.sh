#!/usr/bin/env bash
#
# Rolls a phlab commit out to the production Phabricator hosts of the given
# roles: one host of the first role as a canary, then each role in turn, in
# parallel batches. Stops after the first batch with a failed host.
#
#   ./rolling_deploy.sh [--yes] [-ssm|-ssh] <roles> <phlab-commit> [batch-size]
#
#   ./rolling_deploy.sh web,worker,repo,mail ac04459
#
# <roles> is a comma-separated list of web, worker, repo and mail, with or
# without the `phabricator_` prefix, deployed in that order. Pin the commit in
# Consul first (see the Phlab wiki page). Before touching a host this checks
# that:
#
#   - the commit is on phlab's origin/master,
#   - Consul pins exactly that commit, and pins Phabricator, Arcanist and
#     libphutil commits that exist upstream,
#   - AWS credentials work, and every role has running prod hosts,
#   - every host can be reached and has phlab installed.
#
# Hosts are reached through AWS Systems Manager Run Command (-ssm, the
# default), which needs the `aws` CLI and no SSH access, or over SSH (-ssh),
# which goes through the jumphost.
#
# It then prints each host's current commit and the commits that will ship,
# and asks before going on. Without a terminal it stops there, unless --yes is
# given.
#
# A host fails if puppet fails or reports errors, if phlab is not at the
# commit afterwards, or if puppet leaves a service stopped or failed that was
# running before. A user's own service manager (user@<uid>.service) doesn't
# count: it stops whenever that user's last session ends, such as the
# diffusion user's after a git push or fetch. Each host's output is kept in the
# log directory printed at the start: all of it over SSH, and puppet's error
# lines and the end of its output over SSM, which returns at most 24,000
# characters.

set -euo pipefail

readonly CONSUL='https://consul.phabricator.tools.flnltd.com/v1/kv/hiera'
readonly REMOTE_PHLAB='/usr/local/src/phlab'
# How long SSM waits for a host to start a command, and how long the command
# may then run for, in seconds.
readonly SSM_START_TIMEOUT=60
readonly SSM_READ_TIMEOUT=60
readonly SSM_DEPLOY_TIMEOUT=3600
PHLAB=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
readonly PHLAB

die() {
  echo "rolling_deploy.sh: $*" >&2
  exit 1
}

usage() {
  die "usage: $0 [--yes] [-ssm|-ssh] <roles, e.g. web,worker,repo,mail> <phlab-commit> [batch-size]"
}

yes=''
transport=''
while [[ "${1:-}" == -* ]]; do
  case "$1" in
    --yes) yes=1 ;;
    -ssm|--ssm|-ssh|--ssh)
      [[ -z "$transport" || "$transport" == "${1##*-}" ]] ||
        die 'give only one of -ssm and -ssh.'
      transport="${1##*-}"
      ;;
    *) usage ;;
  esac
  shift
done
readonly TRANSPORT="${transport:-ssm}"
if [[ "$TRANSPORT" == ssm ]]; then
  readonly VIA='SSM' OTHER='-ssh'
else
  readonly VIA='SSH' OTHER='-ssm'
fi
(( $# >= 2 && $# <= 3 )) || usage
readonly BATCH="${3:-4}"
[[ "$BATCH" =~ ^[1-9][0-9]*$ ]] || die "batch size \"$BATCH\" is not a positive number."

roles=()
IFS=',' read -r -a requested <<< "$1"
for role in "${requested[@]}"; do
  role="${role// /}"
  [[ -n "$role" ]] || continue
  [[ "$role" == phabricator_* ]] || role="phabricator_$role"
  [[ "$role" =~ ^phabricator_(web|worker|repo|mail)$ ]] ||
    die "\"$role\" is not a role this deploys to; give web, worker, repo or mail."
  for seen in "${roles[@]+"${roles[@]}"}"; do
    [[ "$seen" != "$role" ]] || die "$role is listed twice."
  done
  roles+=("$role")
done
(( ${#roles[@]} > 0 )) || usage

tools=(curl git jq fli)
if [[ "$TRANSPORT" == ssm ]]; then
  tools+=(aws)
  # The AWS CLI pages its output when it has a terminal.
  export AWS_PAGER=''
else
  tools+=(ssh)
fi
for tool in "${tools[@]}"; do
  command -v "$tool" > /dev/null || die "$tool is not installed."
done

# Reads a Consul KV value, or stops if Consul cannot be read.
consul() {
  curl --silent --show-error --fail --max-time 10 "$CONSUL/$1?raw" ||
    die "cannot read $1 from Consul. Are you on the VPN?"
}

# The commit, resolved in a phlab checkout that is up to date with origin.
git -C "$PHLAB" rev-parse --git-dir > /dev/null 2>&1 ||
  die "$PHLAB is not a git checkout; run the copy in your phlab checkout."
fetch=$(git -C "$PHLAB" fetch --quiet origin master 2>&1) ||
  die "cannot fetch phlab's origin: $fetch"
TARGET_SHA=$(git -C "$PHLAB" rev-parse --verify --quiet "$2^{commit}") ||
  die "\"$2\" is not a phlab commit."
readonly TARGET_SHA
git -C "$PHLAB" merge-base --is-ancestor "$TARGET_SHA" origin/master ||
  die "${TARGET_SHA:0:12} is not on origin/master; land it first."

# Puppet installs what Consul pins, so it must be exactly this commit.
pin=$(consul phlab::revision)
[[ "$pin" == "$TARGET_SHA" ]] ||
  die "Consul phlab::revision is \"$pin\", not $TARGET_SHA. Pin the full commit hash first."
for repo in phabricator arcanist libphutil; do
  value=$(consul "phabricator::${repo}_revision")
  [[ "$value" =~ ^[0-9a-f]{40}$ ]] ||
    die "Consul phabricator::${repo}_revision is \"$value\", not a full commit hash."
  status=$(curl --silent --show-error --output /dev/null --write-out '%{http_code}' --max-time 10 \
    "https://api.github.com/repos/phacility/$repo/commits/$value") ||
    die "cannot reach GitHub to check phabricator::${repo}_revision $value."
  [[ "$status" == 200 ]] ||
    die "cannot find phabricator::${repo}_revision $value in phacility/$repo (GitHub HTTP return code: $status)."
done

# Every running tools prod instance, so each role is matched on its tags.
instances=$(fli ec2 tools prod -o json) || die 'fli ec2 failed.'
jq -e '(.sso_token_errors + .bad_credentials + .missing_credentials + .missing_accounts) | length == 0' \
  <<< "$instances" > /dev/null ||
  die 'AWS credentials failed. Run `aws sso login --sso-session flnltd` and try again.'
known=$(jq -r '[.instances[] | select(.State == "running") | .Tags[]
  | select(.Key == "role" and (.Value | startswith("phabricator_"))) | .Value]
  | unique | join(", ")' <<< "$instances")

# Prints the running prod hosts of a role.
hosts() {
  jq -r --arg role "$1" '
    .instances[]
    | select(.State == "running")
    | select(any(.Tags[]; .Key == "role" and .Value == $role))
    | select(any(.Tags[]; .Key == "environment" and .Value == "prod"))
    | .PrivateIpAddress' <<< "$instances" | sort
}

role_hosts=()
total=0
for role in "${roles[@]}"; do
  list=$(hosts "$role")
  [[ -n "$list" ]] || die "no running prod hosts with role $role. Roles found: $known."
  role_hosts+=("$list")
  total=$(( total + $(wc -l <<< "$list") ))
done

LOGS=$(mktemp -d "${TMPDIR:-/tmp}/rolling-deploy.XXXXXX")
readonly LOGS

# Prints the instance ID, AWS profile and region of a host. `fli` names AWS
# profiles after their accounts.
ssm_target() {
  jq -r --arg ip "$1" '
    .instances[]
    | select(.State == "running" and .PrivateIpAddress == $ip)
    | "\(.InstanceId) \(.Account) \(.Region)"' <<< "$instances" | head -n 1
}

# Runs a shell script as root on a host through SSM Run Command, for at most
# $3 seconds, and prints what it wrote to stdout. SSM returns only the first
# 24,000 characters of that.
ssm_run() {
  local host="$1" script="$2" limit="$3"
  local instance profile region parameters id result status='' failures=0 deadline

  read -r instance profile region <<< "$(ssm_target "$host")"
  if [[ -z "$region" ]]; then
    echo "cannot find the instance of $host." >&2
    return 1
  fi
  local -a ssm=(aws --profile "$profile" --region "$region" ssm)

  parameters=$(jq -n --arg script "$script" --arg limit "$limit" \
    '{commands: [$script], executionTimeout: [$limit]}')
  id=$("${ssm[@]}" send-command \
    --instance-ids "$instance" \
    --document-name AWS-RunShellScript \
    --comment "rolling_deploy.sh ${TARGET_SHA:0:12}" \
    --timeout-seconds "$SSM_START_TIMEOUT" \
    --parameters "$parameters" \
    --query Command.CommandId --output text) || return 1

  # The command's result does not exist for a moment after it is sent, so a
  # request for it may fail a few times.
  deadline=$(( SECONDS + SSM_START_TIMEOUT + limit + 60 ))
  while :; do
    sleep 2
    if result=$("${ssm[@]}" get-command-invocation --command-id "$id" \
         --instance-id "$instance" --output json 2> "$LOGS/$host.poll"); then
      failures=0
      status=$(jq -r .Status <<< "$result")
      case "$status" in
        Pending|InProgress|Delayed|Cancelling) ;;
        *) break ;;
      esac
    elif (( ++failures >= 10 )); then
      echo "cannot read the result of SSM command $id: $(tail -n 1 "$LOGS/$host.poll")" >&2
      return 1
    fi
    if (( SECONDS > deadline )); then
      echo "SSM command $id has not finished (${status:-no status yet}); no longer waiting for it." >&2
      return 1
    fi
  done

  jq -j '.StandardOutputContent // ""' <<< "$result"
  if [[ "$status" != Success ]]; then
    echo "SSM command $id ended as $(jq -r .StatusDetails <<< "$result"): $(
      jq -r '.StandardErrorContent // ""' <<< "$result" | tail -n 1)" >&2
    return 1
  fi
}

# Prints the phlab commit a host runs, or "none", into its .current file.
read_current() {
  local command="sudo git -C $REMOTE_PHLAB rev-parse HEAD 2>/dev/null || echo none"

  if [[ "$TRANSPORT" == ssm ]]; then
    ssm_run "$1" "$command" "$SSM_READ_TIMEOUT"
  else
    ssh -n -o ConnectTimeout=10 -o BatchMode=yes "$1" "$command"
  fi > "$LOGS/$1.current" 2> "$LOGS/$1.err" || true
}

# Every host must answer and have phlab, before any is touched. Every SSH
# connection goes through the jumphost, whose sshd drops new ones while too
# many are still being set up, so ask $BATCH at a time and retry once alone.
all_hosts=()
for list in "${role_hosts[@]}"; do
  while read -r host; do all_hosts+=("$host"); done <<< "$list"
done
for (( i = 0; i < ${#all_hosts[@]}; i += BATCH )); do
  for host in "${all_hosts[@]:i:BATCH}"; do
    read_current "$host" &
  done
  wait
done
for host in "${all_hosts[@]}"; do
  [[ "$(tail -n 1 "$LOGS/$host.current")" =~ ^([0-9a-f]{40}|none)$ ]] || read_current "$host"
done

unreachable=() missing=()
echo "Rolling phlab ${TARGET_SHA:0:12} out to $total hosts over $VIA, $BATCH at a time. Logs in $LOGS"
for i in "${!roles[@]}"; do
  echo "  ${roles[$i]}:"
  while read -r host; do
    current=$(tail -n 1 "$LOGS/$host.current")
    if [[ "$current" =~ ^[0-9a-f]{40}$ ]]; then
      echo "    $host at ${current:0:12}"
    elif [[ "$current" == none ]]; then
      echo "    $host has no phlab"
      missing+=("$host")
    else
      echo "    $host cannot be reached: $(grep -v '^\*\*' "$LOGS/$host.err" | tail -n 1)"
      unreachable+=("$host")
    fi
  done <<< "${role_hosts[$i]}"
done
(( ${#unreachable[@]} == 0 )) ||
  die "cannot reach ${unreachable[*]} over $VIA; get access, use $OTHER, or leave their roles out."
(( ${#missing[@]} == 0 )) ||
  die "${missing[*]} have no phlab in $REMOTE_PHLAB; leave their roles out."

# The commits that ship, from the oldest commit any host runs.
echo 'Commits this deploys:'
oldest=''
for current in $(cat "$LOGS"/*.current | sort -u); do
  if ! git -C "$PHLAB" cat-file -e "$current^{commit}" 2>/dev/null; then
    echo "  (a host runs ${current:0:12}, which is not in this checkout; check by hand)"
  elif ! git -C "$PHLAB" merge-base --is-ancestor "$current" "$TARGET_SHA"; then
    echo "  NOTE: hosts at ${current:0:12} roll back:"
    git -C "$PHLAB" log --oneline "$TARGET_SHA..$current" | sed 's/^/    /'
  elif [[ -z "$oldest" ]] || git -C "$PHLAB" merge-base --is-ancestor "$current" "$oldest"; then
    oldest="$current"
  fi
done
if [[ -n "$oldest" ]]; then
  git -C "$PHLAB" log --oneline "$oldest..$TARGET_SHA" | sed 's/^/  /'
fi

if [[ -z "$yes" ]]; then
  [[ -t 0 ]] || die 'stopping before any host is touched. Run again with --yes to deploy.'
  # At the end of input (Ctrl-D) `read` fails, which counts as a "no".
  read -r -p 'Deploy? [y/N] ' answer || { echo; answer=''; }
  [[ "$answer" == [yY] ]] || die 'stopped; no host was touched.'
fi

# Puppet prints the commands of failed resources, database passwords too. This
# `sed` expression removes them.
readonly REDACT='s/(--password=)("[^"]*"|[^[:space:]]*)/\1<redacted>/g'
# How much of the end of puppet's output a host prints over SSM, in bytes. With
# up to 4,000 bytes of error lines before it and the lines after it, this stays
# under the 24,000 characters that SSM returns.
readonly SSM_OUTPUT_TAIL=16000

# What `deploy` runs on a host, after a line that sets `phlab`, `limit` and
# `redact`. It prints puppet's output, then the lines that `deploy` checks:
# MUPPET_EXIT, SHA, and STOPPED for each service that no longer runs.
#
# Over SSH `limit` is empty, and puppet's output is passed on as it comes. SSM
# keeps what a command prints and returns only the start of it, so there the
# passwords are removed on the host, and only puppet's error lines and the last
# $limit bytes of its output are printed.
IFS= read -r -d '' REMOTE_DEPLOY <<'EOF' || true
[ -z "$limit" ] || exec 2>&1
running() { systemctl list-units --type=service --state=running --no-legend --plain | awk '{ print $1 }' | grep -v ^user@; }
before=" $(running | tr '\n' ' ') "
if [ -z "$limit" ]; then
  sudo muppet -v; echo "MUPPET_EXIT=$?"
else
  esc=$(printf '\033')
  output=$({ sudo muppet -v 2>&1; echo "MUPPET_EXIT=$?"; } | sed -E "$redact")
  errors=$(printf '%s\n' "$output" | grep -E "^(${esc}\[[0-9;]*m)?Error:|PhutilLockException" | head -c 4000)
  [ -z "$errors" ] || printf '%s\n' "$errors"
  echo "[puppet's output, or the last $limit bytes of it]"
  printf '%s\n' "$output" | tail -c "$limit"
fi
echo "SHA=$(sudo git -C "$phlab" rev-parse HEAD)"
after=" $(running | tr '\n' ' ') "
for unit in $before; do
  case "$after" in *" $unit "*) ;; *) echo "STOPPED $unit=$(systemctl is-active "$unit")" ;; esac
done
EOF
readonly REMOTE_DEPLOY

# Runs puppet on one host and checks phlab's commit, and that no service that
# was running before has stopped or failed, in one SSM command or SSH session.
# Returns 2 when the only problem is that `bin/storage upgrade` lost
# Phabricator's database lock to another host, which a run on its own fixes.
deploy() {
  local host="$1" role="$2"
  local log="$LOGS/$host.log" problems='' sha stopped limit='' script

  [[ "$TRANSPORT" != ssm ]] || limit="$SSM_OUTPUT_TAIL"
  script="phlab='$REMOTE_PHLAB' limit='$limit' redact='$REDACT'"$'\n'"$REMOTE_DEPLOY"

  if [[ "$TRANSPORT" == ssm ]]; then
    ssm_run "$host" "$script" "$SSM_DEPLOY_TIMEOUT" > "$log" 2>&1 || true
  else
    ssh -n -o ConnectTimeout=10 "$host" "$script" 2>&1 | sed -E "$REDACT" > "$log" || true
  fi

  sha=$(sed -n 's/^SHA=//p' "$log")
  stopped=$(sed -n 's/^STOPPED //p' "$log" | tr '\n' ' ')

  grep -q '^MUPPET_EXIT=0$' "$log" || problems+=' muppet failed;'
  # Puppet may colour its "Error:" lines.
  if grep -q -E $'^(\e\\[[0-9;]*m)?Error:' "$log"; then
    problems+=' puppet reported errors;'
  fi
  [[ "$sha" == "$TARGET_SHA" ]] || problems+=" phlab at ${sha:0:12} not ${TARGET_SHA:0:12};"
  [[ -z "$stopped" ]] || problems+=" no longer running: ${stopped% };"

  if [[ -n "$problems" ]]; then
    if grep -q 'PhutilLockException' "$log" &&
       [[ "$sha" == "$TARGET_SHA" && -z "$stopped" ]]; then
      echo "lock $host ($role): bin/storage upgrade lost the database lock; will retry alone"
      return 2
    fi
    echo "FAIL $host ($role):$problems see $log"
    return 1
  fi
  echo "ok   $host ($role) at ${sha:0:12}"
}

# Deploys a batch of hosts of one role in parallel, then retries one at a time
# any that only lost the database lock, and stops the rollout if any failed.
batch() {
  local role="$1"; shift
  local batch_hosts=("$@") pids=() retry=() failed=0 i rc

  echo "== $role: $*"
  for host in "$@"; do
    deploy "$host" "$role" &
    pids+=("$!")
  done
  for i in "${!pids[@]}"; do
    rc=0
    wait "${pids[$i]}" || rc=$?
    case "$rc" in
      0) ;;
      2) retry+=("${batch_hosts[$i]}") ;;
      *) failed=1 ;;
    esac
  done
  if [[ "$failed" == 0 ]]; then
    for host in "${retry[@]+"${retry[@]}"}"; do
      deploy "$host" "$role" || failed=1
    done
  fi
  if [[ "$failed" == 1 ]]; then
    die 'stopping; fix the failed hosts above, then run again.'
  fi
}

start=$SECONDS

for i in "${!roles[@]}"; do
  list=()
  while read -r host; do list+=("$host"); done <<< "${role_hosts[$i]}"
  first=0
  if (( i == 0 )); then
    batch "${roles[$i]}" "${list[0]}"
    first=1
  fi
  for (( j = first; j < ${#list[@]}; j += BATCH )); do
    batch "${roles[$i]}" "${list[@]:j:BATCH}"
  done
done

echo "All $total hosts at ${TARGET_SHA:0:12} in $(( SECONDS - start ))s."
