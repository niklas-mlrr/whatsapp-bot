#!/usr/bin/env bash
# Deploy the WhatsApp bot on the VPS (prod checkout /var/www/html/whatsapp-bot), as openclaw.
#
#   deploy/deploy.sh                 git pull --ff-only from origin, then update what changed
#   deploy/deploy.sh --from <repo>   pull from another repo/path instead (e.g. the dev checkout)
#   deploy/deploy.sh --check         no pull: health checks + config drift report only
#
# What it does, depending on the changed paths (git diff old..new):
#   backend/composer.lock      composer install --no-dev, restart reverb
#   backend/**                 php artisan migrate --force, php artisan queue:restart
#   backend/config/**          restart reverb
#   receiver/package-lock.json npm ci --omit=dev
#   receiver/**                restart whatsapp-receiver, wait until WhatsApp is connected again
#   frontend/**                npm ci (lock changed), type-check, vite build into dist.new, swap (umask 022)
#   deploy/** (not this file)  report only: root configs are installed by a sudo script
# Service restarts use the NOPASSWD rule deploy/sudoers/whatsapp-deploy.
set -euo pipefail

ROOT=/var/www/html/whatsapp-bot
B=$ROOT/backend
D=lukas-messenger.de
FROM=""
CHECK_ONLY=0
while [ $# -gt 0 ]; do
  case $1 in
    --from) FROM=$2; shift 2 ;;
    --check) CHECK_ONLY=1; shift ;;
    -h|--help) sed -n '2,20p' "$0"; exit 0 ;;
    *) echo "unknown option: $1" >&2; exit 2 ;;
  esac
done

[ "$(id -un)" = openclaw ] || { echo "run as openclaw" >&2; exit 1; }
cd "$ROOT"

say() { printf '%s %s\n' "$1" "$2"; }
fail=0
check() {  # check <label> <expected> <command...>
  local label=$1 want=$2; shift 2
  local got=""
  for _ in $(seq 1 20); do
    got=$("$@" 2>/dev/null || true)
    [ "$got" = "$want" ] && { say "[ok]" "$label"; return 0; }
    sleep 0.5
  done
  say "[FAIL]" "$label: got '$got', want '$want'"; fail=1
}

CURL=(curl -sk --max-time 5 --resolve "$D:443:127.0.0.1" -H 'Connection: close')
receiver_connected() { curl -s --max-time 3 http://127.0.0.1:3000/status | python3 -c 'import json,sys; print(json.load(sys.stdin)["whatsapp"]["connected"])'; }
reverb_key() { (cd "$B" && php artisan tinker --execute 'echo config("reverb.apps.apps.0.key");' 2>/dev/null | tail -1); }
ws_handshake() {
  "${CURL[@]}" --http1.1 --max-time 2 -o /dev/null -w '%{http_code}' -H 'Connection: Upgrade' -H 'Upgrade: websocket' \
    -H 'Sec-WebSocket-Version: 13' -H 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==' \
    "https://$D/app/$REVERB_KEY?protocol=7&client=js&version=8.4.0"
}

health() {
  echo "-- health"
  REVERB_KEY=$(reverb_key)
  check "backend /up -> 200" 200 curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8000/up
  check "dashboard https://$D/ -> 200" 200 "${CURL[@]}" -o /dev/null -w '%{http_code}' "https://$D/"
  check "/api/me without token -> 401" 401 "${CURL[@]}" -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "https://$D/api/me"
  check "WebSocket handshake -> 101" 101 ws_handshake
  for u in whatsapp-reverb.service whatsapp-receiver.service whatsapp-queue@1.service whatsapp-queue@2.service \
           whatsapp-queue@3.service whatsapp-queue@4.service; do
    check "$u active" active systemctl is-active "$u"
  done
  check "receiver connected to WhatsApp" True receiver_connected
}

config_drift() {
  echo "-- server configs vs deploy/"
  local pairs=(
    "deploy/nginx/whatsapp-bot.conf /etc/nginx/sites-available/whatsapp-bot"
    "deploy/nginx/whatsapp-backend-local.conf /etc/nginx/sites-available/whatsapp-backend-local"
    "deploy/nginx/snippets/security-headers.conf /etc/nginx/snippets/security-headers.conf"
    "deploy/php-fpm/whatsapp.conf /etc/php/8.4/fpm/pool.d/whatsapp.conf"
    "deploy/systemd/whatsapp-reverb.service /etc/systemd/system/whatsapp-reverb.service"
    "deploy/systemd/whatsapp-queue@.service /etc/systemd/system/whatsapp-queue@.service"
    "deploy/systemd/whatsapp-queue.target /etc/systemd/system/whatsapp-queue.target"
    "deploy/systemd/whatsapp-receiver.service /etc/systemd/system/whatsapp-receiver.service"
    "deploy/cron.d/whatsapp-bot-scheduler /etc/cron.d/whatsapp-bot-scheduler"
    "deploy/fail2ban/jail.d/whatsapp-login.conf /etc/fail2ban/jail.d/whatsapp-login.conf"
    "deploy/fail2ban/filter.d/whatsapp-login.conf /etc/fail2ban/filter.d/whatsapp-login.conf"
  )
  local drift=0 p repo live
  for p in "${pairs[@]}"; do
    repo=${p% *}; live=${p#* }
    if [ ! -r "$live" ]; then say "[WARN]" "$live missing or unreadable"; drift=1
    elif ! cmp -s "$repo" "$live"; then say "[WARN]" "$live differs from $repo"; drift=1; fi
  done
  [ $drift -eq 0 ] && say "[ok]" "all readable configs match deploy/ (sudoers is root-only, not compared)"
  return 0
}

if [ $CHECK_ONLY -eq 1 ]; then
  config_drift; health
  exit $fail
fi

# ---- pull ---------------------------------------------------------------------------------
if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
  echo "prod checkout has local changes, refusing to pull:" >&2; git status --short --untracked-files=no >&2; exit 1
fi
OLD=$(git rev-parse HEAD)
if [ -n "$FROM" ]; then git pull --ff-only "$FROM" main; else git pull --ff-only; fi
NEW=$(git rev-parse HEAD)
if [ "$OLD" = "$NEW" ]; then echo "already at $NEW"; config_drift; health; exit $fail; fi
echo "== deploy ${OLD:0:7} -> ${NEW:0:7}"
git log --oneline "$OLD..$NEW" | sed 's/^/   /'
CHANGED=$(git diff --name-only "$OLD" "$NEW")
changed() { grep -qE "$1" <<<"$CHANGED"; }

# ---- backend ------------------------------------------------------------------------------
restart_reverb=0
mkdir -p "$B/storage/tmp"   # sys_temp_dir/upload_tmp_dir of the FPM pool and queue workers
if changed '^backend/composer\.lock$'; then
  (cd "$B" && composer install --no-dev --no-interaction --optimize-autoloader)
  restart_reverb=1
fi
if changed '^backend/'; then
  (cd "$B" && php artisan migrate --force && php artisan queue:restart)
  say "[ok]" "migrations + queue:restart (workers exit after their current job; systemd starts them again)"
fi
changed '^backend/config/' && restart_reverb=1
if [ $restart_reverb -eq 1 ]; then
  sudo -n systemctl restart whatsapp-reverb.service && say "[ok]" "reverb restarted"
fi

# ---- receiver -----------------------------------------------------------------------------
if changed '^receiver/package-lock\.json$'; then
  (cd "$ROOT/receiver" && npm ci --omit=dev)
fi
if changed '^receiver/'; then
  sudo -n systemctl restart whatsapp-receiver.service
  echo "   waiting for the receiver to reconnect (up to 90 s)"
  for _ in $(seq 1 45); do [ "$(receiver_connected 2>/dev/null)" = True ] && break; sleep 2; done
  if id -nG | grep -qw systemd-journal; then
    n405=$(journalctl -u whatsapp-receiver.service --since "-3 min" -o cat | grep -c '"reason":"405"' || true)
    say "[info]" "405 reconnects in the last 3 min: $n405 (want 0)"
  fi
fi

# ---- frontend -----------------------------------------------------------------------------
if changed '^frontend/'; then
  (
    umask 022   # nginx (www-data) must read dist; the openclaw umask 027 gave 403s before
    # npm workspace: the lockfile and node_modules live in frontend/
    if changed '^frontend/(vue-project/)?package(-lock)?\.json$'; then (cd "$ROOT/frontend" && npm ci); fi
    cd "$ROOT/frontend/vue-project"
    npm run type-check
    rm -rf dist.new
    npx vite build --outDir dist.new --emptyOutDir
    rm -rf dist.old
    [ -d dist ] && mv dist dist.old
    mv dist.new dist && rm -rf dist.old
  )
  say "[ok]" "frontend built and swapped in"
fi

# ---- configs ------------------------------------------------------------------------------
if changed '^deploy/' && changed '^deploy/(nginx|php-fpm|systemd|cron\.d|fail2ban|sudoers)/'; then
  say "[WARN]" "deploy/ configs changed: they need the sudo installer, deploy.sh does not touch /etc"
fi
config_drift
health
exit $fail
