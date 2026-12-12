---
source: guide/migrate/docker-to-native.md
sourceHash: dffa191b922a47c38dcfdb729a1f2a416a7de67ab4b34218dabadc2fff3dadb5
translatedAt: 2026-12-12
---

# Migrating from Legacy Docker to Native Deployment

This guide covers migrating existing TuraIDC deployments that previously ran on the legacy `deploy/docker/` stack (Docker Compose / 1Panel) to native deployment with a safe maintenance window and a fast rollback path.

> [!WARNING] Back up before pulling new commits
> **Do not run `git pull` directly inside an active Docker deployment directory** and restart containers immediately. Newer commits remove `deploy/docker/`. Record the pre-migration commit SHA first (`git rev-parse HEAD`), prepare the native environment in a separate directory (such as `/opt/turaidc`), and keep the old containers and volumes untouched as cold backup for at least 7–14 days.

## 1. Pre-Migration Preparation and Rollback Anchor

### 1.1 Record the Pre-Migration Commit

```bash
# Record the current commit SHA in the legacy Docker repository for instant rollback
cd /opt/turaidc-docker
git rev-parse HEAD > /root/turaidc-pre-native-commit.txt
```

If `git pull` was already run and removed `deploy/docker/`, you can still restore the legacy compose files from git history, or export data directly using the `docker exec` / `docker cp` commands below (without relying on `docker-compose.yml`):

```bash
# Run only if you need to recover legacy compose or backup scripts after pulling
OLD_COMMIT=$(cat /root/turaidc-pre-native-commit.txt)
git archive "$OLD_COMMIT" deploy/docker | tar -x -C /tmp/turaidc-legacy-docker
```

### 1.2 Provision the Native Runtime in a Separate Directory

Following [Bare-Metal Source Deployment](../deploy/bare-metal.md) or [BaoTa Panel Deployment](../deploy/bt-panel.md), prepare a separate directory (for example `/opt/turaidc`):

- Nginx + PHP 8.3/8.4 PHP-FPM + MySQL 8.0 (or compatible 5.7.44) + Redis 6+ + Node.js 20+
- Check out the updated codebase and run `composer install --no-dev --optimize-autoloader` and `php artisan app:doctor`
- Do not enable native cron / systemd timers or switch edge reverse-proxy traffic yet

## 2. Freeze Writes and Export Docker Data and Secrets

Schedule a low-traffic maintenance window (typically 10–20 minutes) and execute in order:

### 2.1 Back Up Runtime Configuration, Drain Queues, and Freeze Writes

> [!IMPORTANT] Back up `.env` before stopping `turaidc-app`
> The legacy Docker Compose stack mounts `/var/www/backend` as `tmpfs`, so stopping the container removes `/var/www/backend/.env` inside the container. Back up `deploy/docker/.env` from the host directory first (or run `docker cp` while `turaidc-app` is still running) before calling `docker stop`.

```bash
TS=$(date +%Y%m%d-%H%M%S)
MIGRATE_DIR="/backup/turaidc-docker-to-native-$TS"
mkdir -p "$MIGRATE_DIR" && chmod 700 "$MIGRATE_DIR"

# 1) Enable the maintenance page on edge Nginx / SafeLine / Cloudflare to stop new orders and sign-ups,
#    and wait for in-flight Redis queue jobs in the legacy container to drain
# 2) Back up the host deploy/docker/.env (also check storage/app/app.key if a legacy auto-generated key was used)
cp /opt/turaidc-docker/deploy/docker/.env "$MIGRATE_DIR/docker.env"
chmod 600 "$MIGRATE_DIR/docker.env"
# If comparing against the container's rendered .env, run docker cp BEFORE stopping the container:
docker cp turaidc-app:/var/www/backend/.env "$MIGRATE_DIR/backend.env" && chmod 600 "$MIGRATE_DIR/backend.env"

# 3) Stop the legacy application and frontend containers (keep MySQL running for export)
docker stop turaidc-app turaidc-frontends
```

Replace `turaidc-app`, `turaidc-frontends`, `turaidc-mysql`, and `turaidc-redis` with your actual container names (`docker ps -a`).

### 2.2 Export the Database and Persistent Files

```bash
set -o pipefail

# 1) Export a consistent database snapshot (use MYSQL_PWD and pipefail to prevent silent empty archives)
docker exec turaidc-mysql sh -c \
  'MYSQL_PWD="$MYSQL_PASSWORD" mysqldump --single-transaction --routines --triggers --set-gtid-purged=OFF -u"$MYSQL_USER" "$MYSQL_DATABASE"' \
  | gzip > "$MIGRATE_DIR/database.sql.gz"
gzip -t "$MIGRATE_DIR/database.sql.gz"
gunzip -c "$MIGRATE_DIR/database.sql.gz" | head -n 5 | grep -q "MySQL dump\|MariaDB dump"

# 2) Export persistent volume directories: private attachments/log archives, public uploads, and media
docker cp turaidc-app:/var/www/backend/storage/app "$MIGRATE_DIR/storage-app"
docker cp turaidc-app:/var/www/backend/public/uploads "$MIGRATE_DIR/public-uploads"
docker cp turaidc-app:/var/www/backend/public/media "$MIGRATE_DIR/public-media"
```

> [!CAUTION] Never rotate `APP_KEY` during migration
> `APP_KEY` encrypts upstream credentials, verification records, and internal tokens stored in the database. The native `backend/.env` **must keep the exact same `APP_KEY`** from the legacy container, or encrypted database fields become permanently unreadable.

## 3. Import into the Native Environment and Build Frontends

### 3.1 Import Database and Persistent Files

```bash
# 1) Import into native MySQL (create database first)
mysql -u root -p -e "CREATE DATABASE IF NOT EXISTS turaidc CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
gunzip -c "$MIGRATE_DIR/database.sql.gz" | mysql -u root -p turaidc

# 2) Restore uploaded and private directories and fix ownership
cp -a "$MIGRATE_DIR/storage-app/." /opt/turaidc/backend/storage/app/
cp -a "$MIGRATE_DIR/public-uploads/." /opt/turaidc/backend/public/uploads/
cp -a "$MIGRATE_DIR/public-media/." /opt/turaidc/backend/public/media/
chown -R www-data:www-data /opt/turaidc/backend/storage /opt/turaidc/backend/bootstrap/cache \
  /opt/turaidc/backend/public/uploads /opt/turaidc/backend/public/media
```

### 3.2 Update Container-Specific Keys in `backend/.env`

Copy `$MIGRATE_DIR/backend.env` to `/opt/turaidc/backend/.env` (mode `600`) and adjust the container-specific keys below for native services:

| Key                              | Legacy Docker example                   | Native deployment value                                                                     |
| -------------------------------- | --------------------------------------- | ------------------------------------------------------------------------------------------- |
| `DB_HOST`                        | `mysql` (container service name)        | `127.0.0.1` or local/remote MySQL host                                                      |
| `REDIS_HOST`                     | `redis` (container service name)        | `127.0.0.1` or local/remote Redis host                                                      |
| `SEO_FRONTEND_SHELL_URL`         | `http://frontends:8081/index.html`      | Leave empty (defaults to local `file://.../frontend-user-v3-www/dist/index.html`)           |
| `TURAIDC_EXTERNAL_QUEUE_WORKER`  | `true` (in-container Supervisor worker) | **`false` or remove** (otherwise native `schedule:run` skips `queue:drain` and queues stop) |
| `QUEUE_CONNECTION`               | `redis`                                 | **`database`** (native production default; drain legacy Redis queues before cutover)        |
| `SESSION_DRIVER`                 | `redis`                                 | **`file`** (native production default)                                                      |
| `TURAIDC_EXTERNAL_LIVENESS_LOOP` | `true` / unset                          | Set to `true` when running `scheduler:liveness` via an independent systemd timer            |
| `APP_KEY`                        | Existing key (or `storage/app/app.key`) | **Keep unchanged**                                                                          |
| `APP_URL` and public URLs        | Existing URLs                           | Keep unchanged (consistent scheme, root-only `APP_URL`, distinct frontend URLs)             |

### 3.3 Run Migrations, Rebuild Caches, and Build Frontends

```bash
cd /opt/turaidc/backend
php artisan migrate --force
php artisan optimize:clear
php artisan config:cache && php artisan route:cache

# Build the three independent frontend dist/ bundles from the single source of truth backend/.env
cd /opt/turaidc
pnpm install --frozen-lockfile --shamefully-hoist
pnpm run build:frontends
```

## 4. Start Native Services, Cut Over, and Verify

1. **Configure native Nginx and security headers**: apply `deploy/nginx/backend-api.conf.example`, `deploy/nginx/frontend-csp.conf`, and [Nginx Rewrite Rules for the Four Sites](../maintain/nginx-rules.md) to point the four sites to `backend/public` and the three `dist/` directories, then run `nginx -t && systemctl reload nginx`.
2. **Start scheduling, independent liveness probe, and VNC Relay**:
   - Configure `/etc/cron.d/turaidc` (per-minute `schedule:run`)
   - Enable `turaidc-scheduler-liveness.timer` per [Bare-Metal Source Deployment](../deploy/bare-metal.md) and set `TURAIDC_EXTERNAL_LIVENESS_LOOP=true`
   - Start `turaidc-vnc-relay.service` (if VNC is enabled)
3. **Run local readiness checks before cutover**: run `php artisan schedule:run` once to record an initial heartbeat (or wait for cron), then verify the endpoints:

```bash
# HTTP vhost (for example bare-metal port 80)
curl -s -H "Host: api.example.com" http://127.0.0.1/api/health
curl -s -H "Host: api.example.com" http://127.0.0.1/api/ready

# TLS-only vhost (for example deploy/nginx/backend-api.conf.example on port 443)
curl -sk --resolve api.example.com:443:127.0.0.1 https://api.example.com/api/ready
```

4. **Run preflight validation and live smoke checks**:
   - For 4-domain HTTPS deployments, run `node backend/scripts/production_preflight.mjs --env backend/.env` to validate production environment and security invariants (for single-domain subpath deployments, verify with `pnpm run build:frontends -- --dry-run` and `php artisan app:doctor`);
   - Switch edge reverse proxies (Nginx / SafeLine / Cloudflare) to the native sites and lift the maintenance page;
   - Verify marketing site SEO, login/registration, existing orders and invoices, attachment downloads, payment callbacks, and the VNC console;
   - Schedule `backend/scripts/backup_mysql.sh` for daily MySQL backups and replicate `backend/.env`, `storage/app/private/`, `public/uploads/`, and `public/media/` off-host.

## 5. Executable Rollback Path (< 3 Minutes)

If a blocking issue appears after cutover (payment callback failure, broken login/provisioning, decryption errors) and cannot be resolved immediately, roll back to the legacy Docker stack in order:

1. **Re-enable the maintenance page and halt native schedulers**:
   - Turn the edge maintenance page back on;
   - Disable native cron (comment out `/etc/cron.d/turaidc`) and run `systemctl stop turaidc-scheduler-liveness.timer turaidc-vnc-relay`.
2. **Restart the untouched legacy Docker containers**:
   - Because Step 2 only stopped the containers and left their volumes intact, start them directly:

```bash
# Include turaidc-redis as well if Redis ran in Docker
docker start turaidc-mysql turaidc-redis turaidc-app turaidc-frontends
```

- If containers were removed while volumes remain, run `docker compose up -d` from `/tmp/turaidc-legacy-docker/deploy/docker` (or `git checkout "$OLD_COMMIT"`).

3. **Point edge upstreams back and lift the maintenance page**:
   - Point edge Nginx / SafeLine back to the legacy container ports;
   - Confirm `/api/health` and `/api/ready` pass on the legacy stack, then lift the maintenance page.
4. **Preserve the native state for reconciliation**:
   - Keep the native database and logs intact so any orders or payments processed during the cutover window can be reconciled before scheduling a second cutover.

## Related Documentation

- [Bare-Metal Source Deployment](../deploy/bare-metal.md): native services and independent liveness probe setup.
- [BaoTa Panel Deployment](../deploy/bt-panel.md): panel-managed site creation and rewrite rules.
- [Backup and Restore](../maintain/backup.md): native MySQL backup script and restore drills.
- [Deployment and Scheduling Guide](../deploy/scheduling.md): scheduling, queues, and trusted proxy contract.
