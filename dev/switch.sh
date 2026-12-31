#!/usr/bin/env bash
set -euo pipefail
cd -- "$(dirname -- "$0")/.."
fail() { printf '%s\n' "$*" >&2; exit 1; }
case ${1:-} in
  dev) plan='Check dev pairing and stack, block VPS restarts, stop and verify prod, then start and verify dev.' ;;
  prod) plan='Stop and verify dev, unblock VPS restarts, then start and verify prod.' ;;
  *) fail 'Use move-to-dev.sh or move-to-prod.sh.' ;;
esac
if [[ $# == 2 && $2 == --dry-run ]]; then
  printf 'Dry run: %s\n' "$plan"
  if [[ $1 == dev && ! -s receiver/baileys_auth_info/creds.json ]]; then
    printf 'Not ready: no paired dev session. Production would stay active.\n'
  fi
  exit 0
fi
[[ $# == 1 ]] || fail "Usage: ./move-to-$1.sh [--dry-run]"
exec 9>"${XDG_RUNTIME_DIR:-$HOME}/.whatsapp-switch.lock"
flock -n 9 || fail 'Another receiver switch is in progress.'
compose=(docker compose -f compose.yaml -f dev/receiver.yaml)

# Only the receiver changes on the VPS. The marker must also survive a VPS reboot.
vps() {
  ssh -o BatchMode=yes -o ConnectTimeout=10 vps bash -s -- "$1" <<'REMOTE'
set -euo pipefail
unit=whatsapp-receiver.service
marker=$HOME/.whatsapp-dev-active
exec 8>"$HOME/.whatsapp-switch.lock"
flock -n 8 || exit 1
if [[ $1 == dev ]]; then
  conditions=$(busctl get-property org.freedesktop.systemd1 /org/freedesktop/systemd1/unit/whatsapp_2dreceiver_2eservice org.freedesktop.systemd1.Unit Conditions)
  if [[ $conditions != *"\"ConditionPathExists\" false true \"$marker\""* ]]; then
    printf 'Missing systemd restart guard. See README.md. Production not stopped.\n' >&2
    exit 1
  fi
  mkdir -p "$marker"
  sudo -n systemctl stop "$unit"
  [[ $(systemctl show -p ActiveState --value "$unit") == inactive ]]
  listeners=$(ss -H -ltn 'sport = :3000')
  [[ -z $listeners ]]
else
  if [[ -d $marker ]]; then rmdir "$marker"; fi
  sudo -n systemctl start "$unit"
  for i in {1..30}; do
    if systemctl is-active --quiet "$unit" && curl -fsS --max-time 2 http://127.0.0.1:3000/status 2>/dev/null | python3 -c 'import json,sys; sys.exit(json.load(sys.stdin)["whatsapp"]["connected"] is not True)' 2>/dev/null; then
      exit 0
    fi
    sleep 2
  done
  exit 1
fi
REMOTE
}

if [[ $1 == dev ]]; then
  [[ -s receiver/baileys_auth_info/creds.json ]] || fail 'No paired dev session. Production not stopped.'
  "${compose[@]}" run --rm --no-deps receiver node -e '
    const creds = require("./baileys_auth_info/creds.json");
    require.resolve("@whiskeysockets/baileys");
    if (!creds.me?.id) process.exit(1);' 2>/dev/null || fail 'Dev pairing or dependencies missing. Production not stopped.'
  "${compose[@]}" up -d --wait db backend queue reverb frontend
  "${compose[@]}" exec -T backend php -r '
    for ($i = 0; $i < 15; $i++) {
      if (@file_get_contents("http://127.0.0.1:8001/up") !== false) exit(0);
      sleep(1);
    }
    exit(1);' || fail 'Dev API not ready. Production not stopped.'
  vps dev || fail 'Could not verify production shutdown. Dev not started. Check VPS or run ./move-to-prod.sh.'
  "${compose[@]}" up -d --no-deps --wait --wait-timeout 75 receiver || fail 'Dev connection not confirmed. Production stays blocked. Run ./move-to-prod.sh to recover.'
else
  "${compose[@]}" stop receiver
  states=$("${compose[@]}" ps -a --format '{{.State}}' receiver)
  while read -r state; do
    case $state in
      ''|exited|created) ;;
      *) fail 'Dev receiver shutdown not confirmed. Production not started.' ;;
    esac
  done <<< "$states"
  vps prod || fail 'Production connection not confirmed. Check the VPS receiver.'
fi
printf '%s receiver connected.\n' "$1"
