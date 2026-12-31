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

Der normale Compose-Start startet keinen Receiver und steuert keine Produktionsdienste.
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

## Aktiven Receiver wechseln

Auf dem Entwicklungsrechner `./move-to-dev.sh --dry-run` oder `./move-to-prod.sh --dry-run` ausführen. Die Vorschau zeigt nur den Ablauf, ohne SSH oder Docker aufzurufen. Ohne `--dry-run` schalten die Skripte den Receiver um. Sie übertragen weder Code noch Anmeldedaten oder Chats. Die Weboberflächen bleiben unabhängig davon erreichbar. Eingehende Nachrichten landen in der Datenbank der aktiven Umgebung.

Voraussetzungen für den echten Wechsel:

- SSH-Alias `vps` für den Deployment-Benutzer mit den vorhandenen sudo-Rechten. Nur von diesem Entwicklungsrechner aus wechseln.
- Für Dev eine eigene, bereits gekoppelte Sitzung in `receiver/baileys_auth_info`, passende Secrets in `receiver/.env` und `backend/.env` sowie `npm ci` mit Node 22 in `receiver/`. Die Skripte koppeln kein Gerät. Nie einen zweiten Receiver zum Koppeln parallel starten.
- Auf dem VPS muss ein Administrator für `whatsapp-receiver.service` einmalig mit `sudo systemctl edit whatsapp-receiver.service` folgende Startbedingung hinterlegen. Den Pfad an das tatsächliche Home des SSH-Benutzers anpassen. Danach `sudo systemctl daemon-reload` ausführen.

```ini
[Unit]
ConditionPathExists=!/home/openclaw/.whatsapp-dev-active
```

`move-to-dev.sh` prüft die geladene Bedingung, legt das Sperrverzeichnis an und stoppt den VPS-Receiver. Erst wenn Dienst und Port inaktiv sind, startet der Dev-Receiver über `dev/receiver.yaml`. Die Sperre verhindert auch nach einem VPS-Neustart, dass beide Receiver laufen. Bei einem Verbindungsfehler bleibt sie bestehen. Zurück mit `./move-to-prod.sh`: Das Skript stoppt zuerst den Dev-Receiver, prüft den Zustand, entfernt die Sperre und startet den VPS-Receiver. Beide Richtungen prüfen die WhatsApp-Verbindung. Nicht manuell starten, die Sperre entfernen oder während des Dev-Betriebs deployen.

Test ohne echte Dienste: `bash dev/test-switch.sh`.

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
