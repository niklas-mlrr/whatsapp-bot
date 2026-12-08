#!/bin/bash
# Switch from PROD to DEV environment
#
# Stops the PROD receiver, queue workers and reverb (systemd units, NOPASSWD rule
# deploy/sudoers/whatsapp-deploy). The PROD backend API (nginx + php8.4-fpm) stays up:
# it is stateless, uses port 8000 (dev uses 8001) and php8.4-fpm also serves phpMyAdmin.
#
# Dev and prod share one linked WhatsApp device: never run both receivers at once.
# The dev receiver only starts with --with-receiver: a dev session copy that is older than
# prod's desyncs the Signal sessions of the shared device (re-pair dev first if in doubt).

set -e

DEV=/home/openclaw/projects/school/whatsapp_dev
WITH_RECEIVER=0
[ "${1:-}" = "--with-receiver" ] && WITH_RECEIVER=1

echo "=== Switching to DEV environment ==="
echo "Stopping PROD services..."
sudo -n systemctl stop whatsapp-receiver.service
sudo -n systemctl stop whatsapp-queue.target
sudo -n systemctl stop whatsapp-reverb.service

# The prod receiver must be gone before the dev one connects (440 conflict otherwise)
sleep 2
if systemctl is-active --quiet whatsapp-receiver.service || ss -tln | grep -q '127.0.0.1:3000 '; then
    echo "ERROR: prod receiver still running - not starting DEV services"
    exit 1
fi
echo "PROD services stopped."

echo "Starting DEV services..."
cd "$DEV"

# Stop existing DEV PM2 processes by name to avoid duplicates.
# Not `pm2 delete all`: that would also kill unrelated user processes (agent-monitor dashboard).
for name in dev-backend dev-receiver dev-queue dev-frontend dev-reverb; do
    pm2 delete "$name" >/dev/null 2>&1 || true
done

if [ $WITH_RECEIVER -eq 1 ]; then
    pm2 start ecosystem.config.cjs
else
    pm2 start ecosystem.config.cjs --only dev-backend,dev-queue,dev-frontend,dev-reverb
    echo "dev-receiver NOT started (use --with-receiver; see the warning at the top of this script)"
fi
pm2 save >/dev/null

echo ""
echo "=== DEV environment is now running ==="
pm2 list
