---
source: develop/local-development.md
sourceHash: 4d75882622690df4f3ffd8085364f6d7614e1c97f70aa9dc5a5b4db1dfc431ef
translatedAt: 2026-12-26
---

# Local Development Guide

This document covers starting the backend and the three frontends locally, initializing the database, and the common verification commands; for production deployment, see the individual deployment guides.

## 1. Requirements

- PHP 8.6+
- Composer
- MySQL 8
- Redis
- Node.js 20.19+ (the package.json constraint of `frontend-admin-v3` and `frontend-user-v4-console`)
- Go 1.24+ (only required when developing or building the `turaidc-edge` subsystems under `go-subsystems/`)

Use `127.0.0.1` consistently for local integration; do not mix in `localhost`.

## 2. Backend

```bash
cd backend
composer install
php artisan key:generate
php artisan migrate
php artisan app:serve
```

### Cache and Redis Configuration

Local development defaults to `CACHE_STORE=file` (configured in `.env`), which is sufficient for a single-process runtime.

**Production must set `CACHE_STORE=redis`**:

- Distributed locks (`Cache::lock`) do not support cross-process mutual exclusion under the file driver
- Critical flows such as payment callbacks, order creation, and rebate calculation rely on Redis locks for idempotency
- When Redis is unavailable, these operations may conflict concurrently and corrupt data

Check whether Redis is running:

```bash
redis-cli ping  # 应返回 PONG
```

`php artisan app:serve` is the unified local backend entry point for this project; it starts Laravel HTTP, VNC Relay, and the business queue Worker. Do not substitute `php artisan serve` for it.

If you also need scheduling locally, run the Relay as a separate process:

```bash
cd backend
php artisan app:serve --with-schedule --without-vnc
php artisan vnc:relay
```

With scheduling enabled, `app:serve --with-schedule --without-vnc` no longer starts a separate business queue Worker; every minute `schedule:run` drives heartbeat dispatch (deduplicated per 15-minute slot) and background consumption through `queue:drain`. Workers are created separately for the three queue groups `provision`, business group, and `automation`, and the drain lock keeps the same queue from running concurrently. The Relay process exiting on its own does not affect the HTTP and scheduling entry points.

Production does not run `app:serve` as a persistent process: PHP-FPM points at `backend/public`; the recommended production setup uses **Redis queues + resident `systemd` Workers** and the in-repo Go `turaidc-edge vnc-relay` (legacy `php artisan vnc:relay` and `queue:drain` are marked `@deprecated`), with per-minute cron invoking `schedule:run` to drive heartbeat scheduling:

```bash
cd backend
php artisan schedule:run
```

## 3. Frontend

Using the pnpm workspace scripts from the repository root is recommended:

```bash
pnpm run dev:admin-v3
pnpm run dev:user-v3-www
pnpm run dev:user-v4-console
pnpm run dev:docs
```

You can also enter the subprojects:

```bash
cd frontend-admin-v3
pnpm run dev

cd frontend-user-v3-www
pnpm run dev

cd frontend-user-v4-console
pnpm run dev
```

The actual current frontend directories:

- `frontend-admin-v3`: admin side, TDesign Vue Next; the default port follows the Vite configuration.
- `frontend-user-v3-www`: official site and user entry, Element Plus.
- `frontend-user-v4-console`: new user console, TDesign Vue Next.
- `shared`: cross-frontend shared package.
- `docs-web`: standalone VitePress documentation site that reads content directly from `docs/`.

## 4. Build and Verification

```bash
# 全部当前前端
pnpm run build:frontends
pnpm run typecheck:frontends
pnpm run test:frontends
pnpm run verify:frontends

# 单项目
pnpm run build:admin-v3
pnpm run build:user-v3-www
pnpm run build:user-v4-console
pnpm run build:docs
pnpm run docs:check
```

Backend verification:

```bash
cd backend
php artisan test
```

For documentation or configuration changes, at minimum check that the content matches the current directories, scripts, and code.

## 5. Database Initialization and Migration

Initializing a new database and migrating a legacy database are high-impact operations and are not run automatically by the agent:

```bash
python backend/scripts/install_db.py
python backend/scripts/migrate_legacy_dump.py --dump "你的dump文件.sql" --dry-run
python backend/scripts/migrate_legacy_dump.py --dump "你的dump文件.sql"
```

Before running them, confirm the target database, the backup, and `.env`. Initial setup requires `INSTALL_ADMIN_PASSWORD` through `.env` or a controlled environment. An empty value blocks initialization in every environment; the script never generates and prints an administrator password to logs.

## Related Documentation

- [Testing Guide](testing.md): test environment and verification methods.
- [Deployment Guide](../guide/deploy/generic.md): the full production deployment process.
- [Current Architecture](architecture.md): the local and production runtime models.
