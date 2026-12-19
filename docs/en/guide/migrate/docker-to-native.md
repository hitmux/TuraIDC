---
source: guide/migrate/docker-to-native.md
sourceHash: ae2571108fc8881f3b959283a502991395d4308b7e4757b022bd132d1402c348
translatedAt: 2026-12-12
---

# Migrating from Legacy Docker to Native Deployment

This guide covers migrating existing TuraIDC deployments that previously ran on the legacy `deploy/docker/` stack (Docker Compose / 1Panel) to native deployment with a controlled maintenance window and data-consistent rollback procedure.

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

| Key                              | Legacy Docker example                   | Native deployment value                                                                                                            |
| -------------------------------- | --------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------- |
| `DB_HOST`                        | `mysql` (container service name)        | `127.0.0.1` or local/remote MySQL host                                                                                             |
| `REDIS_HOST`                     | `redis` (container service name)        | `127.0.0.1` or local/remote Redis host                                                                                             |
| `SEO_FRONTEND_SHELL_URL`         | `http://frontends:8081/index.html`      | **Remove this variable** (defaults to local `file://.../frontend-user-v3-www/dist/index.html`; empty values also fall back safely) |
| `TURAIDC_EXTERNAL_QUEUE_WORKER`  | `true` (in-container Supervisor worker) | **`false` or remove** (otherwise native `schedule:run` skips `queue:drain` and queues stop)                                        |
| `QUEUE_CONNECTION`               | `redis`                                 | **`database`** (native production default; drain legacy Redis queues before cutover)                                               |
| `SESSION_DRIVER`                 | `redis`                                 | **`file`** (native production default)                                                                                             |
| `TURAIDC_EXTERNAL_LIVENESS_LOOP` | `true` / unset                          | Set to `true` when running `scheduler:liveness` via an independent systemd timer                                                   |
| `APP_KEY`                        | Existing key (or `storage/app/app.key`) | **Keep unchanged**                                                                                                                 |
| `APP_URL` and public URLs        | Existing URLs                           | Keep unchanged (consistent scheme, root-only `APP_URL`, distinct frontend URLs)                                                    |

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

1. **Configure native Nginx and security headers**: apply `deploy/nginx/backend-api.conf.example`, `deploy/nginx/frontend-csp-{www,console,admin}.conf`, and [Nginx Rewrite Rules for the Four Sites](../maintain/nginx-rules.md) to point the four sites to `backend/public` and the three `dist/` directories, then run `nginx -t && systemctl reload nginx`.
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
   - For both 4-domain and single-domain subpath HTTPS deployments, run `node backend/scripts/production_preflight.mjs --env backend/.env --nginx-conf /etc/nginx/sites-enabled/<api-site.conf>` to validate production environment variables, Cookie/CORS policies, and the actual PHP-FPM socket;
   - Record the cutover timestamp before opening traffic (`date '+%Y-%m-%d %H:%M:%S' > /root/turaidc-cutover-at.txt`), then switch edge reverse proxies (Nginx / SafeLine / Cloudflare) to the native sites and lift the maintenance page;
   - Verify marketing site SEO, login/registration, existing orders and invoices, attachment downloads, payment callbacks, and the VNC console;
   - Schedule `backend/scripts/backup_mysql.sh` for daily MySQL backups and replicate `backend/.env`, `storage/app/private/`, `public/uploads/`, and `public/media/` off-host.

## 5. Controlled Rollback Procedure (Zero Lost Transactions)

> [!CAUTION] Never restart the legacy database directly once live writes have occurred
> The legacy and native stacks use separate databases. Once the maintenance page has been lifted and any payment, recharge, refund, order, or upstream provisioning write has occurred, **never** start the old Docker containers and reopen traffic while planning to reconcile later. Doing so drops new payments and orders from the live database, causes auto-increment ID collisions, and lets legacy schedulers double-charge or double-provision already processed invoices and services.

Choose the rollback branch strictly based on whether external writes occurred:

### 5.1 Branch A: Maintenance Page Never Lifted (Verified Zero New Writes)

If a blocker is found during internal checks while the maintenance page remained active and no business writes occurred on the native database:

1. **Stop all native writers**: comment out `/etc/cron.d/turaidc` and stop `turaidc-scheduler-liveness.timer`, `turaidc-vnc-relay`, and `php8.4-fpm`.
2. **Verify zero business delta**: confirm no rows were inserted or modified since the pre-cutover snapshot in `orders`, `invoices`, `payments`, `payment_callbacks`, `recharge_records`, `refunds`, `account_transactions`, `services`, `service_provision_attempts`, and `tickets`.
3. **Restart the legacy Docker containers and switch upstream back**:

```bash
# Include turaidc-redis as well if Redis ran in Docker
docker start turaidc-mysql turaidc-redis turaidc-app turaidc-frontends
```

- If containers were removed while volumes remain, run `docker compose up -d` from `/tmp/turaidc-legacy-docker/deploy/docker` (or `git checkout "$OLD_COMMIT"`).
- Point edge Nginx / SafeLine back to the legacy container ports, confirm `/api/health` and `/api/ready` pass, and lift the maintenance page.

### 5.2 Branch B: Live Traffic or Transactions Already Occurred (Consistency Gate)

If traffic was served on the native stack, **every step below is mandatory before reopening traffic**:

1. **Freeze writes on both stacks (keep maintenance mode enabled)**:
   - Immediately restore the maintenance page on edge Nginx / SafeLine / Cloudflare to halt new orders, payments, and user writes;
   - Stop all native write processes: comment out `/etc/cron.d/turaidc`, run `systemctl stop turaidc-scheduler-liveness.timer turaidc-vnc-relay php8.4-fpm` (or `php8.3-fpm`), and confirm no active write transactions remain in native MySQL (`SHOW PROCESSLIST`);
   - Keep legacy Docker `turaidc-app`, `turaidc-frontends`, and legacy schedulers **stopped** to prevent split-brain writes.
2. **Capture forensic snapshots of both databases and verify schema compatibility**:
   - Export full snapshots (with `sha256sum`) from both the frozen native MySQL and the legacy Docker MySQL for audit evidence;
   - Compare `migrations` across both databases: if the native upgrade applied schema or data migrations incompatible with the legacy container code, **do not overwrite the legacy database directly**—prefer rolling forward under maintenance mode, or validate a lossless downgrade in an isolated restore database first.
3. **Synchronize incremental data and persistent files back to the legacy stack**:
   - Once schema compatibility is confirmed, treat the **frozen native database as the authoritative source of truth** (never discard post-cutover rows): import a consistent dump of the frozen native database into the legacy Docker MySQL after first verifying table and financial row counts in an isolated staging database;
   - Sync any files created or updated during the cutover window under `/opt/turaidc/backend/storage/app/`, `public/uploads/`, and `public/media/` back into the legacy container volumes;
   - Flush stale cache and legacy queue keys in the legacy Redis instance (`FLUSHDB`) so legacy workers cannot serve stale data or replay pre-cutover jobs.
4. **Complete payment reconciliation and job idempotency verification (hard gate)**:
   - **Payment and balance reconciliation**: starting from `/root/turaidc-cutover-at.txt`, cross-check every record in `payments`, `payment_callbacks`, `recharge_records`, `refunds`, `invoices`, `orders`, `account_transactions`, and `user_accounts` against external payment gateway statements (Alipay/WeChat/etc.), confirming every settled payment matches invoice/order/balance state with zero duplicates or gaps;
   - **Upstream job idempotency check**: inspect `jobs`, `failed_jobs`, `service_provision_attempts`, `service_upstream_bindings`, `services`, and `schedule_task_runs` to confirm every upstream provision, renewal, suspend, or terminate action already dispatched during the window is finalized or deduplicated so legacy schedulers will not re-execute it.
5. **Reopen traffic under verification**:
   - Only after data consistency, payment reconciliation, and idempotency checks all pass, start the legacy Docker containers;
   - Verify `/api/health` and `/api/ready`, spot-check post-cutover orders, invoices, and user balances while still behind the maintenance page;
   - Switch edge upstreams back to the legacy containers, lift the maintenance page, and preserve the frozen native snapshot and reconciliation audit trail.

## Related Documentation

- [Bare-Metal Source Deployment](../deploy/bare-metal.md): native services and independent liveness probe setup.
- [BaoTa Panel Deployment](../deploy/bt-panel.md): panel-managed site creation and rewrite rules.
- [Backup and Restore](../maintain/backup.md): native MySQL backup script and restore drills.
- [Deployment and Scheduling Guide](../deploy/scheduling.md): scheduling, queues, and trusted proxy contract.
