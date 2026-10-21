#!/bin/bash
# Switch from DEV to PROD environment
# Stops all DEV services and starts PROD services
#
# PROD layout (since 2026-10-21, nothing runs as root):
#   receiver      -> openclaw PM2 `whatsapp-receiver` (port 3000)
#   backend API   -> nginx 127.0.0.1:8000 -> php8.4-fpm pool `whatsapp` (www-data)
#   queue workers -> supervisor `whatsapp-queue-worker:*` (www-data)
#   websockets    -> systemd `reverb` (www-data)
# Dev and prod share one linked WhatsApp device: never run both receivers at once.

set -e

PROD=/var/www/html/whatsapp-bot

echo "=== Switching to PROD environment ==="

# Stop DEV services
echo "Stopping DEV services..."

# Stop DEV PM2 processes by name.
# Not `pm2 delete all`: that would also kill unrelated user processes (agent-monitor dashboard).
for name in dev-backend dev-receiver dev-queue dev-frontend dev-reverb; do
    pm2 delete "$name" >/dev/null 2>&1 || echo "$name not running"
done

# Kill any remaining dev frontend process
pkill -f "vite.*5173" 2>/dev/null || true

# The dev receiver must be gone before the prod one connects (440 conflict otherwise)
sleep 2
if pgrep -f "^node .*whatsapp_dev/receiver" >/dev/null; then
    echo "ERROR: dev receiver still running - not starting PROD receiver"
    exit 1
fi

echo "DEV services stopped."

# Start PROD services
echo "Starting PROD services..."

sudo systemctl start php8.4-fpm reverb
sudo supervisorctl start 'whatsapp-queue-worker:*' >/dev/null

if [ ! -L /etc/nginx/sites-enabled/whatsapp-backend-local ]; then
    sudo ln -s /etc/nginx/sites-available/whatsapp-backend-local /etc/nginx/sites-enabled/
    sudo nginx -t && sudo systemctl reload nginx
fi

# Receiver: restart the existing PM2 entry, or create it
if pm2 describe whatsapp-receiver >/dev/null 2>&1; then
    pm2 restart whatsapp-receiver >/dev/null
else
    pm2 start "$PROD/receiver/index.js" --name whatsapp-receiver --cwd "$PROD/receiver" >/dev/null
fi
pm2 save >/dev/null

sleep 5

echo ""
echo "=== PROD environment is now running ==="
pm2 list
sudo supervisorctl status 'whatsapp-queue-worker:*'
echo ""
echo "reverb:      $(systemctl is-active reverb)"
echo "backend /up: $(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8000/up) (want 200)"
echo "receiver:    $(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:3000/status) (want 200)"
