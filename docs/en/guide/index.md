---
source: guide/index.md
sourceHash: 73f37b2caf1aa6519671deeaef2504df256ea222236eb76ddf6be5d3661620f5
translatedAt: 2026-11-15
---

# User Documentation

This documentation is for site owners and operations staff who deploy and run TuraIDC.

For system architecture, APIs, or code changes, see the [Developer Documentation](../develop/index.md).

## Introduction

<p align="center">
    <img src="/branding/turaidc-logo.png" alt="TuraIDC Logo" width="400" />
</p>
TuraIDC is a business and financial operations system for IDC and cloud service providers. It covers product management, order billing, automatic provisioning, invoices, top-ups, referral commissions, tickets, notifications, and integrations with upstream suppliers and third-party services through its plugin architecture.

## Core Capabilities

| Area            | Capabilities                                                                 |
| --------------- | ---------------------------------------------------------------------------- |
| 🛒 Products     | Product groups, configurable options, inventory, automatic provisioning, multiple billing cycles |
| 💰 Finance      | Payments, balances, top-ups, invoices, refunds, reconciliation, transaction details |
| 👤 Users        | Registration, login, optional real-name verification, membership levels, referrals and commissions, promotional withdrawals |
| 🎫 Tickets      | Department assignment, replies, automatic timeout closure, auto-replies, upstream and downstream delivery |
| 🔔 Notifications | In-site messages, email, and SMS (configurable templates)                  |
| ⚙️ Automation   | Scheduled tasks, heartbeat monitoring, scheduled reconciliation, log archiving |
| 🔌 Plugins      | Supplier adapters, payment gateways, SMS, CAPTCHA, and email integrations |

## Comparison

Compared with some competing products, TuraIDC provides:

- **Server-side pricing**: amounts, inventory, coupons, renewals, and other values are recalculated and locked on the server to prevent concurrent tampering.
- **Complete audit logs**: important financial, order, and administrative actions are recorded and can be exported and archived.
- **Login risk controls**: soft locks at account and IP level, CAPTCHA target rate limits, and consistent validation across entry points.
- **Plugin architecture**: suppliers, payments, SMS, CAPTCHA, real-name verification, and email are integrated as replaceable plugins with clear boundaries.
- **Automation safeguards**: scheduled tasks, heartbeat monitoring, reconciliation, retries, and automatic suspension or release.
- **Open and auditable**: free use under AGPL-3.0-or-later, with an optional commercial license (CNY 200/year).

## Quick Start

1. Visit [Deployment and Installation](deploy/index.md) and choose a deployment method.
2. Visit [Deployment and Scheduling](deploy/scheduling.md) to configure scheduled tasks, queues, and the heartbeat.
3. Visit [Initial Configuration](configure/index.md) to set the site name and branding, email and SMS, payment channels, and upstream providers before listing products.
4. Use a test account to run the full order → payment → automatic provisioning → notification flow, then make the site public after it passes.
5. Configure [Backup and Restore](maintain/backup.md) as a scheduled task before selling publicly.

## Environment Health Check

After deployment, you can check the PHP version, extensions, and disabled functions at any time. Re-check after upgrading PHP or changing `php.ini`:

```bash
cd backend
php artisan app:doctor          # 必选项：版本、扩展、禁用函数
php artisan app:doctor --all    # 附带列出建议安装但不阻断的扩展
```

## Related Documentation

- [Developer Documentation](../develop/index.md): System architecture, engineering conventions, API contracts, and plugin development.
