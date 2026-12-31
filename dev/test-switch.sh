#!/usr/bin/env bash
# Run both scripts and the remote shell body against local fakes only.
set -euo pipefail
cd "$(dirname "$0")/.."
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
mkdir -p "$work"/{dev,bin,receiver/baileys_auth_info}
cp move-to-{dev,prod}.sh "$work/"
cp dev/switch.sh "$work/dev/"
cd "$work"
export HOME=$work XDG_RUNTIME_DIR=$work/dev PATH="$work/bin:$PATH" LOG=$work/events
cat > bin/fake <<'MOCK'
#!/usr/bin/env bash
set -eu
case ${0##*/} in
  ssh) exec bash -s -- "${!#}" ;;
  busctl) printf '"ConditionPathExists" false true "%s/.whatsapp-dev-active"' "${GUARD:-$HOME}" ;;
  sudo) [[ $3 != start || ! -d $HOME/.whatsapp-dev-active ]]; printf 'prod %s\n' "$3" >> "$LOG" ;;
  systemctl) if [[ $1 == show ]]; then printf '%s\n' "${PROD_STATE:-inactive}"; fi ;;
  ss) : ;;
  curl) printf '{"whatsapp":{"connected":true}}' ;;
  docker)
    case " $* " in
      *' up '*' --no-deps '*) printf 'dev start\n' >> "$LOG"; exit "${START_RC:-0}" ;;
      *' stop receiver '*) printf 'dev stop\n' >> "$LOG" ;;
      *' ps -a '*) printf '%s\n' "${DEV_STATE:-exited}" ;;
    esac ;;
  *) exit 99 ;;
esac
MOCK
chmod +x bin/fake
for name in ssh busctl sudo systemctl ss curl docker; do ln -s fake "bin/$name"; done
reject() { if "$@" >/dev/null 2>&1; then printf 'Unexpected success: %s\n' "$*" >&2; exit 1; fi; }
./move-to-prod.sh --dry-run
./move-to-dev.sh --dry-run
reject ./move-to-dev.sh
reject ./move-to-prod.sh --typo
printf '{}' > receiver/baileys_auth_info/creds.json
GUARD=/absent reject ./move-to-dev.sh
[[ ! -e $LOG ]]
PROD_STATE=active reject ./move-to-dev.sh
[[ $(<"$LOG") == 'prod stop' ]]
: > "$LOG"
START_RC=1 reject ./move-to-dev.sh
[[ -d .whatsapp-dev-active && $(<"$LOG") == $'prod stop\ndev start' ]]
: > "$LOG"
DEV_STATE=restarting reject ./move-to-prod.sh
[[ -d .whatsapp-dev-active && $(<"$LOG") == 'dev stop' ]]
: > "$LOG"
./move-to-dev.sh
./move-to-prod.sh
[[ ! -d .whatsapp-dev-active && $(<"$LOG") == $'prod stop\ndev start\ndev stop\nprod start' ]]
printf 'Switch tests passed.\n'
