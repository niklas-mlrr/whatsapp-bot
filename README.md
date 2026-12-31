# Messenger-Weboberfläche für WhatsApp

Eine private Weboberfläche, über die ein Nutzer ohne eigenes Smartphone seine
WhatsApp-Chats nutzen kann. Nachrichten und Medien werden über ein dauerhaft
verbundenes Smartphone empfangen und gesendet; die Oberfläche macht sie im
Browser verfügbar.

## Kurzüberblick

Das Projekt entstand für einen Mitschüler, der ohne eigenes Smartphone Zugang
zu seinen Klassengruppen brauchte. Es läuft seit über einem Jahr auf einem
selbst administrierten Server mit eigener Domain und TLS.

**Was die Anwendung bietet:**

- Nachrichten und Medien in einer Weboberfläche lesen und senden
- Echtzeit-Updates für eingehende Nachrichten und Änderungen
- Chats, Kontakte, Antworten, Reaktionen und Umfragen verwalten
- Hintergrundverarbeitung für eingehende Nachrichten und Medien

**Architektur:** Eine Vue-3-Oberfläche kommuniziert mit einem Laravel-Backend.
Ein separater Node.js-Receiver bindet über Baileys ein WhatsApp-Smartphone an;
Laravel Reverb überträgt Änderungen in Echtzeit an den Browser. MySQL speichert
Chats und Nachrichten, Warteschlangen verarbeiten aufwändigere Aufgaben im
Hintergrund.

Das Projekt ist eine maßgeschneiderte Lösung für diesen Einsatz, kein
allgemeines Messenger-Produkt und keine öffentliche Demo.

## Projektstruktur

```
.
├── backend/               # Laravel-Backend
├── frontend/              # Vue-3-Frontend
├── receiver/              # Node.js-WhatsApp-Client
├── deploy/                # Serverkonfiguration (nginx, FPM, systemd, ...) + deploy.sh
├── docs/                  # Dokumentation
│   ├── ENVIRONMENT.md     # Umgebungsvariablen
│   ├── QUEUE.md           # Queue-/Worker-Setup
│   └── archive/           # Ältere Dokumentation
└── README.md
```

## Entwicklung mit Docker Compose

Die Entwicklungsumgebung startet keinen Receiver und steuert keine Produktionsdienste.
Für Tests mit WhatsApp braucht der Receiver eine eigene Kopplung. Niemals die
Anmeldedaten eines laufenden Receivers kopieren.

In der `.env` im Projektordner `MYSQL_PASSWORD` auf ein neues Zufallspasswort setzen.
Standardmäßig lauscht nur Vite auf `127.0.0.1:5173`. Für weitere Geräte die eigene
Tailscale-IP als `DEV_IP` eintragen. Bei Bedarf `DEV_USER` auf die lokale UID:GID setzen.

- `backend/.env` aus `.env.example` anlegen. Für MySQL `DB_CONNECTION=mysql`,
  `DB_HOST=db`, `DB_PORT=3306`, `DB_DATABASE=whatsapp_bot_dev`, `DB_USERNAME=dev`
  und dasselbe Passwort als `DB_PASSWORD` setzen. Eigene Zufallswerte für
  `SEED_ADMIN_PASSWORD` und `SEED_DEFAULT_PASSWORD` wählen.
- `APP_URL` auf die Vite-Adresse setzen. Für Reverb `BROADCAST_CONNECTION=reverb`,
  `REVERB_HOST=reverb`, `REVERB_PORT=8081`, `REVERB_SCHEME=http` und eigene Werte
  für `REVERB_APP_ID`, `REVERB_APP_KEY` und `REVERB_APP_SECRET` eintragen.
- In `frontend/vue-project/.env` `VITE_API_URL=/api`, `VITE_REVERB_PORT=5173`,
  `VITE_REVERB_SCHEME=http` und `VITE_REVERB_APP_KEY` passend zum Backend setzen.
  Vite leitet API und WebSocket intern weiter. Keine Secrets in `VITE_*` eintragen.

Einmalig im Projektordner mit Bash:

```bash
mkdir -p backend/{bootstrap/cache,storage/app/public,storage/framework/{cache/data,sessions,testing,views},storage/logs}
docker compose build backend
docker compose run --rm --no-deps backend composer install
docker compose run --rm --no-deps backend php artisan key:generate  # nur bei leerem APP_KEY
docker compose run --rm --no-deps backend php artisan storage:link
docker compose run --rm backend php artisan migrate --seed
docker compose run --rm --no-deps -w /app frontend npm ci
```

Mit `docker compose up -d` starten, mit `docker compose stop` anhalten.
Die Daten bleiben im MySQL-Volume. `--seed` nur für eine neue Datenbank nutzen.

## Security

Vor einem Produktions-Deployment: Secrets generieren (`generate-secrets.sh`),
`APP_DEBUG=false` setzen, `WEBHOOK_SECRET` und `RECEIVER_API_KEY`
zwischen Backend und Receiver abgleichen, `CORS_ALLOWED_ORIGINS` auf die
tatsächliche Domain einschränken. Betrieb und Rechte: [deploy/README.md](deploy/README.md).

Umgesetzt sind u. a. Webhook- und API-Key-Authentifizierung, CORS-Konfiguration,
Rate-Limiting, Input-Validierung, parametrisierte Queries und HTTPS/TLS. Die
URL-Prüfung im Receiver ist eine Allowlist-Härtung, **keine vollständige
SSRF-Abwehr** — das gehört bei jeder Weiterentwicklung mitgedacht.

## Weitere Dokumentation

- [Deployment und Serverkonfiguration](deploy/README.md)
- [Queue-/Worker-Setup](docs/QUEUE.md)
- [Ältere Dokumentation](docs/archive/) (Soketi, alte Deployment-Anleitungen)
