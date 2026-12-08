# Deployment and server configuration

Production runs on the VPS from the checkout `/var/www/html/whatsapp-bot` (owned by `openclaw`).
This folder is the source of truth for every server config outside the repo; `deploy.sh --check`
reports drift between these files and `/etc`.

## Processes and users (since 2026-12-08)

| Component | Unit / config | User |
|---|---|---|
| Laravel API on `127.0.0.1:8000` | nginx `whatsapp-backend-local` -> FPM pool `whatsapp` | `whatsapp` |
| Queue workers (4) | `whatsapp-queue.target` -> `whatsapp-queue@1..4.service` | `whatsapp` |
| Reverb WebSocket `127.0.0.1:8080` | `whatsapp-reverb.service` | `whatsapp` |
| Scheduler (`sanctum:prune-expired` 03:40) | `/etc/cron.d/whatsapp-bot-scheduler` | `whatsapp` |
| Receiver (Baileys) `127.0.0.1:3000` | `whatsapp-receiver.service` | `whatsapp-rx` |
| Dashboard (static `dist/`), `/storage` | nginx `whatsapp-bot` | `www-data` (nginx) |
| Failed-login bans | fail2ban jail `whatsapp-login` on `backend/storage/logs/auth.log` | root |

Why two users: `www-data` is shared with nginx and phpMyAdmin, and `openclaw` (the old receiver
user) is in the `docker` group, which is root. The receiver parses untrusted WhatsApp payloads and
media, the backend parses webhooks and uploads; each now holds only its own secrets.

## File access

| Path | `openclaw` | `whatsapp` | `whatsapp-rx` | `www-data` |
|---|---|---|---|---|
| `backend/` code, `vendor/`, `.env` | owner | read (ACL) | - | - |
| `backend/storage/`, `bootstrap/cache/` | rw (ACL) | owner / rw | - | - |
| `backend/public/`, `storage/app/public/` | owner | read | - | read (ACL) |
| `receiver/` code, `node_modules/`, `.env` | owner | - | read (ACL) | - |
| `receiver/logs/`, `receiver/media/` | rw (ACL) | - | owner | - |
| `baileys_auth_info/` (WhatsApp session) | read (ACL) | - | owner | - |
| `frontend/vue-project/dist/` | owner | - | - | read (world) |

- Default ACLs carry these rights to new files, so `git pull`, `composer install` and `npm ci` as
  `openclaw` (umask 027) keep working. Do not `chmod -R` or copy trees with `cp` without `-a`.
- `backend/` and `receiver/` have no "other" permissions; the project root is `751` (traverse only).
- Frontend builds need umask 022 (nginx reads `dist/` as other); `deploy.sh` does that.

## Sandboxing

- FPM pool: `open_basedir` = `backend/`, own temp dir `backend/storage/tmp`, `exec`/`proc_open`/...
  disabled. Queue workers run with the same PHP settings.
- All units: `ProtectSystem=strict` (writable: only their data dirs), `ProtectHome`, `PrivateTmp`,
  `PrivateDevices`, `NoNewPrivileges`, empty capability set, `@system-service` syscall filter.
  The PHP units cannot see `receiver/` or the session; the receiver cannot see `backend/`.
- Reverb may only talk to localhost (`IPAddressDeny=any`). No `open_basedir` for Reverb (it probes
  Herd/Valet certificate paths). No `MemoryDenyWriteExecute` (PCRE JIT, V8).
- Check a unit's exposure with `systemd-analyze security whatsapp-receiver.service`.

## Deploying

```bash
cd /var/www/html/whatsapp-bot
deploy/deploy.sh                       # git pull --ff-only, then only what changed (see the header)
deploy/deploy.sh --from ~/projects/school/whatsapp_dev   # pull from the dev checkout
deploy/deploy.sh --check               # health checks + config drift, no changes
```

`openclaw` may start/stop/restart the three WhatsApp units and reload php8.4-fpm without a password
(`sudoers/whatsapp-deploy`). The commands must match exactly, including the `.service` suffix:

```bash
sudo systemctl restart whatsapp-receiver.service
sudo systemctl restart whatsapp-reverb.service
sudo systemctl restart whatsapp-queue.target
php artisan queue:restart              # graceful, no sudo
```

Logs: `journalctl -u whatsapp-receiver -f` (openclaw is in `systemd-journal`), receiver file logs in
`receiver/logs/YYYY/MM/app-DD.log`, backend in `backend/storage/logs/`.
QR code after re-pairing: `journalctl -u whatsapp-receiver -n 500 -o cat | ~/scripts/qrtool/render-qr.sh --stdin`.

## Changing a server config

Edit the file here, commit, deploy, then install it as root (backup, `nginx -t` / `php-fpm8.4 -t` /
`visudo -cf` / `systemd-analyze verify`, reload, poll the checks). The hardening scripts in
`~openclaw/hardening/` are the templates for that. `deploy.sh --check` must report no drift afterwards.

| File here | Installed as |
|---|---|
| `nginx/whatsapp-bot.conf` | `/etc/nginx/sites-available/whatsapp-bot` (certbot edits the TLS lines) |
| `nginx/whatsapp-backend-local.conf` | `/etc/nginx/sites-available/whatsapp-backend-local` |
| `nginx/snippets/security-headers.conf` | `/etc/nginx/snippets/security-headers.conf` (shared by other sites) |
| `php-fpm/whatsapp.conf` | `/etc/php/8.4/fpm/pool.d/whatsapp.conf` |
| `systemd/*` | `/etc/systemd/system/` |
| `cron.d/whatsapp-bot-scheduler` | `/etc/cron.d/whatsapp-bot-scheduler` |
| `fail2ban/{jail.d,filter.d}/whatsapp-login.conf` | `/etc/fail2ban/...` |
| `sudoers/whatsapp-deploy` | `/etc/sudoers.d/whatsapp-deploy` (0440) |

## Database

The app user has `ALL` on `whatsapp_bot.*` only: no global privileges, no `GRANT OPTION`
(checked 2026-12-08). A separate DML-only runtime user was considered and dropped: `DELETE` is as
destructive as `DROP`, so it would add little.
