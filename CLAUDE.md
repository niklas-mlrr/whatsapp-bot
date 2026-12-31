# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview
A full-stack WhatsApp bot dashboard. It consists of a Node.js receiver (WhatsApp client using Baileys), a Laravel backend for data storage and API, and a Vue 3 frontend for the dashboard.

## Architecture
- **Receiver (Node.js):** Acts as the WhatsApp client. Receives messages from WhatsApp and forwards them via HTTP POST webhooks to the Laravel backend.
- **Backend (Laravel):** Manages the database, provides REST APIs for the frontend, handles incoming webhooks from the receiver, and manages real-time events via Laravel Reverb/Soketi.
- **Frontend (Vue 3):** A TypeScript + Tailwind SPA that provides a dashboard to view and manage WhatsApp messages.

## Common Commands

Use Docker Compose from the project root. See README.md for first setup.
- Start: `docker compose up -d`. Stop: `docker compose stop`.
- Backend: `docker compose exec backend php artisan test`.
- Frontend: `docker compose exec frontend npx vitest run`.
- Receiver tests only: `cd receiver && npm ci && npm test` with Node 22.
  Leave the receiver off. Never copy a linked session or stop production for dev.

## Development Notes
- **Environment:** Secrets are managed via `.env` files in `backend/` and the `receiver/` directory. Use `generate-secrets.sh` for production secret generation.
- **Webhooks:** The receiver and backend must share a matching `WEBHOOK_SECRET` and `RECEIVER_API_KEY`.
- **Real-time:** Laravel Reverb (WebSocket); config in `backend/config/reverb.php` and the `REVERB_*` env vars.
- **Production:** server configs and the deploy script live in `deploy/` (see `deploy/README.md`); prod runs as the users `whatsapp` (PHP) and `whatsapp-rx` (receiver).
- **Logging:** 
  - Backend: `backend/storage/logs/laravel.log`
  - Receiver: `logs/app.log` (if `LOG_TO_FILE=true`)
