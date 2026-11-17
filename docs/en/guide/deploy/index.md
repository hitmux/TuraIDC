---
source: guide/deploy/index.md
sourceHash: f80a3303eb7dfb41a858704df620e3e88ef2c4a4d71f115460702c3b99e4b001
translatedAt: 2026-11-15
---

# Deployment and Installation

Choose a deployment method below, then configure the required scheduled tasks, queue groups, and readiness probe after deployment.

<DeploymentSelector />

## After Deployment

1. **Verify dependent services**: ensure the application and database are running.
2. **Enable scheduling**: follow [Deployment and Scheduling](scheduling.md) to configure scheduled tasks, queue groups, probes, and the VNC Relay process.
3. **Run a health check**: under `backend/`, run `php artisan app:doctor` to verify PHP, extensions, and disabled functions.
4. **Test before launch**: use a test account to run the order → payment → automatic provisioning → notification flow.

## Requirements

- The database must be compatible with MySQL 5.7.44 at minimum; 8.3 or later is recommended. SQL must support both versions.
- Do not use `php artisan serve` in production; run the backend through PHP-FPM.

## Related Documentation

- [Initial configuration](../configure/index.md): configure the site, notifications, payment, and upstream after deployment.
- [Maintenance and upgrades](../maintain/index.md): backup, upgrade, and log archiving.
- [Developer documentation](../../develop/index.md): local development, frontend builds, and test commands.
