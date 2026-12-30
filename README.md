# TuraIDC-HitmuxED

> **[Hitmux Cloud](https://cloud.hitmux.com) 专属适配版 TuraIDC** —— 基于开源项目 [25Cloud/TuraIDC](https://github.com/25Cloud/TuraIDC) 构建与维护，面向 [Hitmux Cloud](https://cloud.hitmux.com) 业务场景、生产架构与安全基线深度适配的 IDC / 云服务业务与财务经营系统。

[![CI](https://github.com/hitmux/TuraIDC-HitmuxED/actions/workflows/ci.yml/badge.svg)](https://github.com/hitmux/TuraIDC-HitmuxED/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/PHP-%5E8.6-777BB4?style=flat-square)](backend/composer.json)
[![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square)](backend/composer.json)
[![Go](https://img.shields.io/badge/Go-1.24%2B-00ADD8?style=flat-square)](go-subsystems/go.mod)
[![Vue](https://img.shields.io/badge/Vue-3-4FC08D?style=flat-square)](package.json)
[![License](https://img.shields.io/badge/license-AGPL--3.0--or--later%20%2F%20Commercial-blue?style=flat-square)](LICENSE)

---

## 定位与 Hitmux Cloud 适配要点

本仓库（[`hitmux/TuraIDC-HitmuxED`](https://github.com/hitmux/TuraIDC-HitmuxED)）在保持 TuraIDC 核心业务闭环（商品计费、订单开通、余额财务、工单通知、分销返佣与 8 大插件域）的基础上，围绕 **[Hitmux Cloud](https://cloud.hitmux.com)** 生产环境持续演进：

- **品牌与站点适配**：内置 Hitmux Cloud 品牌视觉与默认资源兜底、旧站路由兼容重定向、退款协议后台配置与 SEO 渲染适配。
- **核心技术栈升级**：后端升级至 **PHP 8.6 + Laravel 13**（Sanctum 4.3、PHPUnit 12、PHPStan 严格静态分析）；前端统一使用 **Node.js 22+ / pnpm 11** 与 Vue 3 / Vite。
- **同仓 Go 边缘子系统（`turaidc-edge`）**：提供独立 Go 1.24 二进制，承担 `vnc-relay`（noVNC WebSocket 中继）、`egress-gateway`（HMAC 鉴权与 SSRF 防护出站网关）及 `ops-agent`（健康探针与日志归档）。
- **安全与并发加固**：浏览器会话 HttpOnly Cookie 化、出站请求强制公网 HTTPS 与 DNS 固定（`OutboundEndpointPolicy`）、日志自动脱敏（`SecretLogData`）、支付与工单回调防重放/防参数歧义及只读/写操作归属校验。
- **纯原生部署路线**：面向 Nginx + PHP-FPM + MySQL + Redis + systemd 原生运行，配套 `deploy/` 模板与自动化验收脚本。

## 目录结构

```text
TuraIDC-HitmuxED/
├── backend/                  # Laravel 13 API、业务服务、8 个插件域与运维脚本
├── go-subsystems/            # Go 边缘子系统（turaidc-edge: vnc-relay / egress-gateway / ops-agent）
├── frontend-admin-v3/        # 管理后台（Vue 3 + TypeScript + TDesign Vue Next，端口 5174）
├── frontend-user-v3-www/     # 官网门户（Vue 3 + Element Plus，端口 5175）
├── frontend-user-v4-console/ # 用户控制台（Vue 3 + TypeScript + TDesign Vue Next，端口 5173）
├── shared/                   # 跨前端共享运行时、会话与组件包
├── deploy/                   # 原生部署 Nginx / systemd / CI 配置模板
├── docs/                     # 项目长期文档（部署、开发与治理记录）
├── docs-web/                 # VitePress 文档站
└── site-web/                 # Astro 静态官网
```

## 环境要求

| 组件           | 版本与说明                                                                        |
| -------------- | --------------------------------------------------------------------------------- |
| PHP            | `^8.6`（必需 `pdo_mysql`、`redis`、`openssl`、`mbstring`、`fileinfo`、`json` 等） |
| Composer       | `2.x`                                                                             |
| Go             | `1.24+`（构建 `go-subsystems/cmd/turaidc-edge`）                                  |
| Node.js / pnpm | Node.js `>=22.23.4`、`pnpm 11`                                                    |
| MySQL          | `5.7.44` 或 `8.0+`（双版本兼容基线，禁用窗口函数与 CTE）                          |
| Redis          | `6.0+`（生产必需，承担队列、缓存与分布式锁）                                      |

## 快速开始

### 本地开发

```bash
# 1. 后端初始化
cd backend
cp .env.example .env
composer install
php artisan key:generate
mysql -u root -p finance < database/schema/mysql-schema.sql
php artisan migrate --force
php artisan db:seed --class=Database\\Seeders\\SettingsSeeder
php artisan app:serve

# 2. 前端三端（仓库根目录）
pnpm install --frozen-lockfile --shamefully-hoist
pnpm run dev:user-v3-www      # 官网门户 :5175
pnpm run dev:user-v4-console  # 用户控制台 :5173
pnpm run dev:admin-v3         # 管理后台 :5174

# 3. Go 边缘子系统（按需）
cd go-subsystems && go build ./cmd/turaidc-edge
```

### 生产构建与部署

生产环境统一使用**原生部署**，配置 `backend/.env`（含 `APP_URL`、`FRONTEND_URL`、`CLIENT_CONSOLE_URL`、`ADMIN_URL` 及数据库/Redis 凭据）后执行：

```bash
# 后端自检与初始化
cd backend
composer install --no-dev --optimize-autoloader
php artisan app:doctor
python3 scripts/install_db.py
php artisan config:cache && php artisan route:cache

# 构建三端前端产物（自动读取 backend/.env 中的四端地址）
cd ..
pnpm install --frozen-lockfile --shamefully-hoist
pnpm run build:frontends
```

Nginx 站点、systemd 服务、每分钟 `cron`（`php artisan schedule:run`）及 `turaidc-edge` 守护配置详见 [裸机部署指南](docs/guide/deploy/bare-metal.md) 与 [调度与部署](docs/guide/deploy/scheduling.md)。

### 常用校验

```bash
pnpm run verify:changed      # 按改动范围自动执行校验
pnpm run check:architecture  # 架构与规范红线检查
pnpm run docs:check          # 文档目录、链接与多语言校验
```

## 文档导航

- 部署运维：[裸机部署](docs/guide/deploy/bare-metal.md) · [通用部署](docs/guide/deploy/generic.md) · [调度与部署](docs/guide/deploy/scheduling.md) · [从智简魔方迁移](docs/guide/migrate/zjmf-finance.md)
- 研发规范：[系统架构](docs/develop/architecture.md) · [本地开发](docs/develop/local-development.md) · [测试指南](docs/develop/testing.md) · [后端规范](docs/develop/backend.md) · [前端规范](docs/develop/frontend.md)
- 安全与许可：[安全策略](SECURITY.md) · [开源与商业许可](docs/guide/licensing.md)

## 上游与许可

- 本项目基于 [25Cloud/TuraIDC](https://github.com/25Cloud/TuraIDC) 构建，Hitmux Cloud 专有适配部分由 Hitmux LLC 维护，通用缺陷修复与安全加固按协作机制回馈上游。
- TuraIDC 上游代码采用 [AGPL-3.0-or-later](LICENSE) 与[商业许可](LICENSE-COMMERCIAL.md)双许可模式；管理后台与用户控制台源自 [TDesign Vue Next Starter](https://github.com/Tencent/tdesign-vue-next-starter) 的代码继续遵循 MIT 许可。
- 发现安全漏洞请遵循 [SECURITY.md](SECURITY.md) 进行私密披露，切勿在公开 Issue 中披露未修复细节。
