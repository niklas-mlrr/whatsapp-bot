#!/bin/bash
# Switch from DEV to PROD environment
# Stops all DEV services and starts PROD services
#
# PROD layout (since 2026-12-08, configs in deploy/):
#   receiver      -> systemd whatsapp-receiver.service (user whatsapp-rx, port 3000)
#   backend API   -> nginx 127.0.0.1:8000 -> php8.4-fpm pool `whatsapp` (user whatsapp)
#   queue workers -> systemd whatsapp-queue.target (4x whatsapp-queue@N, user whatsapp)
#   websockets    -> systemd whatsapp-reverb.service (user whatsapp)
# Dev and prod share one linked WhatsApp device: never run both receivers at once.

set -e

echo "=== Switching to PROD environment ==="
echo "Stopping DEV services..."

# Stop DEV PM2 processes by name.
# Not `pm2 delete all`: that would also kill unrelated user processes (agent-monitor dashboard).
for name in dev-backend dev-receiver dev-queue dev-frontend dev-reverb; do
    pm2 delete "$name" >/dev/null 2>&1 || echo "$name not running"
done
pm2 save >/dev/null

# Kill any remaining dev frontend process
pkill -f "vite.*5173" 2>/dev/null || true

# The dev receiver must be gone before the prod one connects (440 conflict otherwise)
sleep 2
if pgrep -f "whatsapp_dev/receiver" >/dev/null || ss -tln | grep -q '127.0.0.1:3001 '; then
    echo "ERROR: dev receiver still running - not starting PROD receiver"
    exit 1
fi
echo "DEV services stopped."

echo "Starting PROD services..."
sudo -n systemctl start whatsapp-reverb.service
sudo -n systemctl start whatsapp-queue.target
sudo -n systemctl start whatsapp-receiver.service

sleep 5
echo ""
echo "=== PROD environment is now running ==="
for u in whatsapp-reverb.service whatsapp-queue.target whatsapp-receiver.service; do
    echo "$u: $(systemctl is-active $u)"
done
echo "backend /up: $(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8000/up) (want 200)"
echo "receiver:    $(curl -s http://127.0.0.1:3000/status | head -c 200)"
