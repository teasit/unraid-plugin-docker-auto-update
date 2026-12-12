#!/bin/bash
# SPDX-License-Identifier: GPL-2.0-or-later
#
# Runs the real check.php, Api.php and background loop against a fake Unraid (test/php/fake). It
# writes to /usr/local/emhttp, /boot, /var/run and /usr/local/bin, so it refuses to run outside a
# throwaway container:
#   docker run --rm -v "$PWD":/src:ro -w /src php:8.3-cli bash test/php/integration.sh
# shellcheck disable=SC2016 # the PHP snippets are meant to be in single quotes
set -euo pipefail
if [[ ! -f /.dockerenv && ${DAU_ALLOW_INTEGRATION:-} != 1 ]]; then
  echo "integration.sh changes system folders; run it in a container (see the header)" >&2
  exit 2
fi

src=$(cd "$(dirname "$0")/../.." && pwd)
fake=$src/test/php/fake
t=/tmp/dau-test
emhttp=/usr/local/emhttp
plugin=$emhttp/plugins/docker-auto-update
cfg=/boot/config/plugins/docker-auto-update/docker-auto-update.cfg
state=/var/local/docker-auto-update/state.json
rc=$plugin/scripts/rc.docker-auto-update

passed=0
failed=0
pass() { passed=$((passed + 1)); }
fail() {
  failed=$((failed + 1))
  echo "FAIL $*" >&2
}
expect() { # what expected actual
  if [[ $2 == "$3" ]]; then pass; else fail "$1: expected [$2], got [$3]"; fi
}
expect_in() { # what needle file
  if grep -qF -- "$2" "$3" 2>/dev/null; then pass; else fail "$1: [$2] not in $3"; fi
}
expect_not_in() { # what needle file
  if grep -qF -- "$2" "$3" 2>/dev/null; then fail "$1: [$2] in $3"; else pass; fi
}
count() { # file [needle]
  if [[ -f $1 ]]; then grep -cF -- "${2:-}" "$1" || true; else echo 0; fi
}
result() { php -r '$s = json_decode((string) @file_get_contents($argv[1]), true); echo $s[$argv[2]]["result"] ?? "-";' "$state" "$1"; }
checked() { php -r '$s = json_decode((string) @file_get_contents($argv[1]), true); echo $s[$argv[2]]["checked"] ?? 0;' "$state" "$1"; }
check() { php -q "$plugin/scripts/check.php"; }
api() { # METHOD 'a=b&c=d' → JSON reply
  php -r '$_SERVER["REQUEST_METHOD"] = $argv[1]; parse_str($argv[2], $_POST); include $argv[3];' "$1" "$2" "$plugin/include/Api.php"
}
set_cfg() { # containers [notify] [interval]
  printf 'INTERVAL="%s"\nNOTIFY="%s"\nCONTAINERS="%s"\n' "${3:-1}" "${2:-all}" "$1" >"$cfg"
}
wait_for() { # seconds command...
  local limit=$(($1 * 10))
  shift
  for ((i = 0; i < limit; i++)); do
    if "$@"; then return 0; fi
    sleep 0.1
  done
  return 1
}

# --- a fake Unraid --------------------------------------------------------------------------
# shellcheck disable=SC2114 # deleting system folders is fine: this only runs in a throwaway container
rm -rf "$t" "$emhttp" /boot /var/local/docker-auto-update /var/run/docker-auto-update*
mkdir -p "$t" "$emhttp/webGui/include" "$emhttp/webGui/scripts" \
  "$emhttp/plugins/dynamix.docker.manager/include" "$emhttp/plugins/dynamix.docker.manager/scripts" "$(dirname "$cfg")"
cp -R "$src/src/usr/local/emhttp/plugins/docker-auto-update" "$emhttp/plugins/"
chmod 755 "$plugin/scripts/"*
cp "$fake/Wrappers.php" "$emhttp/webGui/include/"
cp "$fake/DockerClient.php" "$emhttp/plugins/dynamix.docker.manager/include/"
install -m 755 "$fake/update_container" "$emhttp/plugins/dynamix.docker.manager/scripts/"
install -m 755 "$fake/notify" "$emhttp/webGui/scripts/"
install -m 755 "$fake/logger" "$fake/pgrep" /usr/local/bin/
cp "$fake/docker.json" "$t/docker.json"
echo '{"library/nginx:latest":{"local":"sha256:old","remote":"sha256:nginx","status":"false"}}' >"$t/status.json"

# --- nothing to do --------------------------------------------------------------------------
touch /var/run/dockerd.pid
check
expect "no containers ticked: Docker code not loaded" 0 "$(count "$t/loaded")"

set_cfg partyslop
rm /var/run/dockerd.pid
check
expect "Docker stopped: Docker code not loaded" 0 "$(count "$t/loaded")"
touch /var/run/dockerd.pid

touch "$t/busy"
check
expect "Unraid busy updating: Docker code not loaded" 0 "$(count "$t/loaded")"
rm "$t/busy"

# --- first pass -----------------------------------------------------------------------------
touch "$t/mismatch-mirror" "$t/fail-flaky"
set_cfg partyslop,web,stale,immich_server,broken,mirror,flaky,gone,pinned
check
expect "updated in settings order, untouched 'other'" "partyslop stale mirror flaky" "$(paste -sd' ' "$t/updates")"
expect "partyslop" updated "$(result partyslop)"
expect "web" current "$(result web)"
expect "stale (pulled, not recreated)" updated "$(result stale)"
expect "immich_server (Compose)" unmanaged "$(result immich_server)"
expect "broken" no-remote "$(result broken)"
expect "mirror" updated "$(result mirror)"
expect "flaky" failed "$(result flaky)"
expect "gone" missing "$(result gone)"
expect "pinned" pinned "$(result pinned)"
expect "other is not in the state" - "$(result other)"
expect_in "Docker tab status fixed for web" '"library/nginx:latest":{"local":"sha256:nginx","remote":"sha256:nginx","status":"true"}' "$t/status.json"
expect_in "notified the update" "-s|partyslop updated|" "$t/notify"
expect_in "notified the failure" "-s|flaky update failed|" "$t/notify"
expect_in "failure is a warning" "-i|warning|" "$t/notify"
expect_in "logged the update" "partyslop: updated to part..-new" "$t/syslog"
expect_in "logged the failure" "flaky: update failed (exit 1)" "$t/syslog"
expect_in "logged the registry problem" "broken: cannot look up example/broken:latest" "$t/syslog"
expect_in "logged the Compose container" "immich_server: not created from an Unraid template" "$t/syslog"
expect_in "logged the missing container" "gone: container not found" "$t/syslog"
expect_in "logged the pinned image" "pinned: example/pinned@sha256:abc is pinned" "$t/syslog"
expect "Docker code loaded once" 1 "$(count "$t/loaded")"

# --- second and third pass: no repeats ------------------------------------------------------
check
check
expect "no update repeated" 4 "$(count "$t/updates")"
expect "partyslop now current" current "$(result partyslop)"
expect "stale now current" current "$(result stale)"
expect "mirror: no update loop when digests keep disagreeing" "done" "$(result mirror)"
expect "flaky: waits after a failure" backoff "$(result flaky)"
expect "registry problem logged once" 1 "$(count "$t/syslog" "broken: cannot look up")"
expect "digest disagreement logged once" 1 "$(count "$t/syslog" "mirror: already updated")"
expect "failure logged once" 1 "$(count "$t/syslog" "flaky: update failed")"

# --- notification setting -------------------------------------------------------------------
sed -i 's/"sha256:partyslop-new"/"sha256:partyslop-newer"/' "$t/docker.json"
set_cfg partyslop failures
check
expect "newer image updated again" 5 "$(count "$t/updates")"
expect "NOTIFY=failures: no update notice" 1 "$(count "$t/notify" "partyslop updated")"
sed -i 's/"sha256:partyslop-newer"/"sha256:partyslop-newest"/; s/"sha256:flaky-new"/"sha256:flaky-newer"/' "$t/docker.json"
set_cfg partyslop,flaky none
notices=$(count "$t/notify")
check
expect "a newer image retries a failed update at once" 7 "$(count "$t/updates")"
expect "NOTIFY=none: no notice for the update or the failure" "$notices" "$(count "$t/notify")"

# --- Api.php --------------------------------------------------------------------------------
set_cfg partyslop
rm -f /var/run/docker-auto-update/wake
expect "toggle on" '{"containers":["partyslop","newbox"]}' "$(api POST 'action=toggle&container=newbox&enabled=1')"
expect_in "toggle saved" 'CONTAINERS="partyslop,newbox"' "$cfg"
expect "ticking a box wakes the loop" yes "$([[ -e /var/run/docker-auto-update/wake ]] && echo yes)"
expect "toggle off" '{"containers":["newbox"]}' "$(api POST 'action=toggle&container=partyslop&enabled=0')"
expect "invalid name" '{"error":"invalid container name"}' "$(api POST 'action=toggle&container=a,b&enabled=1')"
expect "settings" '{"config":{"INTERVAL":15,"NOTIFY":"none","CONTAINERS":["newbox"]}}' "$(api POST 'action=settings&interval=15&notify=none')"
expect_in "settings saved" 'INTERVAL="15"' "$cfg"
expect "invalid interval" '{"error":"invalid settings"}' "$(api POST 'action=settings&interval=7&notify=none')"
expect "check now" '{"ok":true}' "$(api POST 'action=check')"
expect "unknown action" '{"error":"unknown action"}' "$(api POST 'action=nope')"
expect "GET refused" '{"error":"POST only"}' "$(api GET 'action=check')"

# --- background loop ------------------------------------------------------------------------
set_cfg web
rm -f "$state"
expect "rc status before start" 1 "$(
  "$rc" status >/dev/null
  echo $?
)"
"$rc" start >/dev/null
if wait_for 10 test -f "$state"; then pass; else fail "daemon ran no check after start"; fi
expect "rc status after start" 0 "$(
  "$rc" status >/dev/null
  echo $?
)"
expect "second start is refused" "docker-auto-update: already running" "$("$rc" start)"
first=$(checked web)
checked_again() { [[ $(checked web) != "$first" ]]; }
sleep 1.1
touch /var/run/docker-auto-update/wake
if wait_for 10 checked_again; then pass; else fail "daemon ignored the wake file"; fi
pid=$(cat /var/run/docker-auto-update/daemon.pid)
"$rc" restart >/dev/null
if wait_for 10 test -s /var/run/docker-auto-update/daemon.pid; then pass; else fail "no pid after restart"; fi
expect "restart replaced the process" yes "$([[ $(cat /var/run/docker-auto-update/daemon.pid) != "$pid" ]] && echo yes)"
expect "old process gone" no "$(kill -0 "$pid" 2>/dev/null && echo yes || echo no)"
pid=$(cat /var/run/docker-auto-update/daemon.pid)
"$rc" stop >/dev/null
expect "stopped" no "$(kill -0 "$pid" 2>/dev/null && echo yes || echo no)"
expect "rc status after stop" 1 "$(
  "$rc" status >/dev/null
  echo $?
)"

echo "integration: $passed passed, $failed failed"
((failed == 0))
