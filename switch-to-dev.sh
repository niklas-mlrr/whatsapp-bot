#!/bin/bash
# Switch from PROD to DEV environment
# Stops PROD services and starts DEV services
#
# Stops the PROD receiver, queue workers and reverb. The PROD backend API
# (nginx + php8.4-fpm) stays up: it is stateless, uses port 8000 (dev uses 8001)
# and php8.4-fpm also serves phpMyAdmin.
# Dev and prod share one linked WhatsApp device: never run both receivers at once.

set -e

DEV=/home/openclaw/projects/school/whatsapp_dev

echo "=== Switching to DEV environment ==="

# Stop PROD services
echo "Stopping PROD services..."

# Keep the PM2 entry so switch-to-prod.sh can restart it
pm2 stop whatsapp-receiver >/dev/null 2>&1 || echo "whatsapp-receiver not running"
sudo supervisorctl stop 'whatsapp-queue-worker:*' >/dev/null
sudo systemctl stop reverb 2>/dev/null || echo "reverb.service not running"

# The prod receiver must be gone before the dev one connects (440 conflict otherwise)
sleep 2
if pgrep -f "^node .*whatsapp-bot/receiver" >/dev/null; then
    echo "ERROR: prod receiver still running - not starting DEV receiver"
    exit 1
fi

echo "PROD services stopped."

# Start DEV services
echo "Starting DEV services..."

cd "$DEV"

# Stop existing DEV PM2 processes by name to avoid duplicates.
# Not `pm2 delete all`: that would also kill unrelated user processes (agent-monitor dashboard).
for name in dev-backend dev-receiver dev-queue dev-frontend dev-reverb; do
    pm2 delete "$name" >/dev/null 2>&1 || true
done

# Start PM2 services (backend, receiver, queue, frontend, reverb)
pm2 start ecosystem.config.cjs
pm2 save >/dev/null

echo ""
echo "=== DEV environment is now running ==="
pm2 list
