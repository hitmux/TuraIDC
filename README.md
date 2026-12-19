<p align="center">
  <img src="./logo.png" alt="TuraIDC Logo" width="360">
</p>

<h1 align="center">图拉云 TuraIDC 业务/财务系统</h1>

<p align="center">
  <strong>新一代 IDC / 云服务经营系统</strong> · 商品 · 订单 · 计费 · 自动开通 · 财务 · 工单 · 分销 全业务闭环
</p>

<p align="center">
  <a href="https://github.com/25Cloud/TuraIDC/releases"><img src="https://img.shields.io/github/v/release/25Cloud/TuraIDC?style=flat-square&label=Release" alt="Release"></a>
  <a href="https://github.com/25Cloud/TuraIDC/stargazers"><img src="https://img.shields.io/github/stars/25Cloud/TuraIDC?style=flat-square&label=Stars" alt="Stars"></a>
  <a href="https://github.com/25Cloud/TuraIDC/network"><img src="https://img.shields.io/github/forks/25Cloud/TuraIDC?style=flat-square&label=Forks" alt="Forks"></a>
  <a href="https://github.com/25Cloud/TuraIDC/graphs/contributors"><img src="https://img.shields.io/github/contributors/25Cloud/TuraIDC?style=flat-square&label=Contributors" alt="Contributors"></a>
  <a href="https://github.com/25Cloud/TuraIDC/issues"><img src="https://img.shields.io/github/issues/25Cloud/TuraIDC?style=flat-square&label=Issues" alt="Issues"></a>
  <a href="https://github.com/25Cloud/TuraIDC/actions/workflows/ci.yml"><img src="https://github.com/25Cloud/TuraIDC/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
  <br>
  <a href="./LICENSE"><img src="https://img.shields.io/badge/license-AGPL--3.0--or--later-blue?style=flat-square" alt="License"></a>
  <img src="https://img.shields.io/badge/PHP-%3E%3D8.3-777BB4?style=flat-square" alt="PHP">
  <img src="https://img.shields.io/badge/Laravel-12-FF2D20?style=flat-square" alt="Laravel">
  <img src="https://img.shields.io/badge/Vue-3-4FC08D?style=flat-square" alt="Vue">
  <a href="https://github.com/25Cloud/TuraIDC/commits/main"><img src="https://img.shields.io/github/last-commit/25Cloud/TuraIDC?style=flat-square&label=Last%20Commit" alt="Last Commit"></a>
</p>

<p align="center">
  <a href="https://docs.turaidc.com/en/">English</a> · <a href="https://docs.turaidc.com/">文档</a> · <a href="https://docs.turaidc.com/develop/design">设计</a> · <a href="https://docs.turaidc.com/develop/architecture">架构</a>
</p>

---

面向 IDC / 云服务商的业务与财务经营系统。覆盖商品管理、订单计费、自动开通、发票、充值、分销返佣、工单、通知等完整业务闭环，提供管理后台、官网门户与用户控制台三端前端，并通过可扩展插件机制对接上游供应商与第三方服务。

## ✨ 核心能力

| 领域          | 能力                                                                   |
| ------------- | ---------------------------------------------------------------------- |
| 🛒 商品与计费 | 产品分组、产品配置项、多计费周期（月付/季付/年付）、自动续费、库存管理 |
| 📦 订单与开通 | 下单、支付回调、自动开通（对接上游供应商）、失败重试、自动挂起/释放    |
| 💰 财务       | 余额账户、充值、发票、退款、对账、账务流水与明细                       |
| 👤 用户体系   | 注册登录、实名认证（可选）、会员等级、分销与返佣、推广提现             |
| 🎫 工单系统   | 部门分配、工单回复、超时自动关闭                                       |
| 🔔 通知       | 站内信、邮件、短信（模板可配置）                                       |
| ⚙️ 自动化     | 调度任务、心跳监控、定时对账、日志归档                                 |
| 🔌 插件机制   | 供应商适配、支付网关、短信、验证码、邮件均以插件形式接入               |

## 🔗 智简魔方财务（ZJMF Finance）双向兼容

- **对接智简魔方财务系统**：作为上游供应商接入，商品目录、库存、开通、续费、网络/安全操作等通过官方 API 完整适配。
- **支持被智简魔方财务系统原生对接（实验）**：通过内置 ZJMF Bridge 插件，为存量智简魔方财务系统提供兼容 API 与签名校验，让旧生态无缝迁移，降低替换成本。
- **从智简魔方财务系统迁移**：老站业务数据（产品/用户/订单/上游/实名）完整迁移教程见 [从智简魔方财务系统迁移](https://docs.turaidc.com/guide/migrate/zjmf-finance)。

## ❌ 我们没有

部分同类商业系统的常见问题，在本项目中刻意避免：

- **没有零元购金额篡改漏洞**：订单、续费金额一律由服务端按规则重算，客户端参数（如计费乘数）无法将应付金额改为零或负值。
- **没有对接上游不鉴权漏洞**：上游凭据仅由服务端持有，客户端与匿名请求无法获得原始上游令牌（JWT），所有上游调用经过鉴权与代理。
- **没有文件任意上传**：上传接口强制认证，并校验类型、大小与配额，拒绝匿名大文件上传与内存放大。
- **没有功能锁定也没有后门**：完整开源（AGPL-3.0-or-later），无授权校验、无功能阉割、无隐藏远程控制，代码可审计、可自行部署；闭源场景的商业许可是可选的合规授权，不解锁任何功能。
- **没有跨租户越权**：资源查询与操作一律绑定当前用户所有权，越权访问统一返回 403/404。
- **没有支付回调重放**：网关回调幂等 + 交易号唯一约束，同一笔交易只入账、只履约一次。
- **没有常见注入与伪造**：SQL 参数化查询、不可信代理头不参与 IP 判定、Cookie 带安全属性并启用 CSRF 防护。

## ✅ 我们有

- **服务端权威计算**：金额、库存、优惠券、续费全部服务端重算并加锁，防止并发与篡改。
- **完整审计日志**：关键资金、订单、后台操作留痕，支持导出与归档。
- **登录风控**：账号 + IP 级软锁定、验证码目标维度限流、多入口统一校验。
- **插件化架构**：供应商、支付、短信、验证码、实名、邮件均以插件接入，边界清晰、可替换。
- **自动化兜底**：调度任务、心跳监控、定时对账、失败重试与自动挂起/释放。
- **开源可审计**：AGPL-3.0-or-later 免费使用，社区可自行审查、修复与二次开发；不愿承担 AGPL 义务的组织可选商业授权（200 元/年）。

## 🏗️ 架构总览

```mermaid
flowchart TB
    subgraph Frontend["前端三端（Vue 3 + Vite）"]
        A[管理后台<br/>admin-v3]
        B[官网门户<br/>user-v3-www]
        C[用户控制台<br/>user-v4-console]
    end

    subgraph Backend["Laravel 12 后端（REST API）"]
        D[API 层<br/>V1 / V2]
        E[业务服务层<br/>订单 / 财务 / 开通 / 工单]
        F[插件引擎<br/>8 个插件域]
        G[调度与队列<br/>Queue / Schedule]
    end

    subgraph Data["数据层"]
        H[(MySQL 5.7.44 / 8.x)]
        I[(Redis 6+)]
    end

    Frontend -->|HTTPS| D
    D --> E
    E --> F
    E --> G
    E --> H
    G --> H
    F --> H
    F --> I
    G --> I

    subgraph Upstream["上游生态（插件）"]
        J[智简魔方]
        K[KangHostx]
        L[易支付]
        M[……]
    end

    F <--> Upstream
```

## 🧩 技术栈

| 端         | 技术                                                                 |
| ---------- | -------------------------------------------------------------------- |
| 后端       | Laravel 12（PHP 8.3+）、Sanctum、MySQL 8.0+（最低兼容 5.7.8）、Redis |
| 管理后台   | Vue 3 + TypeScript + TDesign Vue Next + Vite                         |
| 官网门户   | Vue 3 + JavaScript + Element Plus + Vite                             |
| 用户控制台 | Vue 3 + TypeScript + TDesign Vue Next + Vite                         |
| 共享包     | shared（跨端会话、HTTP、状态、组件）                                 |

## 🤝 生态与合作伙伴

系统通过 **8 个插件域**对接成熟服务商与扩展生态：

| 类别       | 已适配                                                                                  |
| ---------- | --------------------------------------------------------------------------------------- |
| 上游供应商 | 智简魔方财务（ZJMF）、魔方云（MofangCloud）、雨云（RainyunRCS）、TuraOpenApi、KangHostx |
| 支付网关   | 支付宝（AliPay）、易支付（EPay）、GorixPay                                              |
| 短信服务   | 阿里云短信（Aliyun / AliyunSMS）、Stay33                                                |
| 验证码     | 极验（Geetest）、Vaptcha、Cloudflare Turnstile、Corptcha、Cap                           |
| 实名认证   | 支付宝实名（AlipayCertify）、百度人脸（BaiduFace）、LeafFace、Smapi、Stay33             |
| 邮件       | SMTP、多 SMTP 轮询（MultiSmtpRoundRobin）                                               |
| 功能扩展   | 自助退款（AutoRefund）、ZJMF Bridge 兼容、DemoStyle                                     |
| 第三方登录 | 彩虹聚合登录（Rainbow）                                                                 |

## 🤝 Trusted Partners

<p align="center">
  <em>No particular order</em>
</p>

<p align="center">
  <a href="https://www.7inet.moe/" target="_blank">
    <img src="./docs/images/7inet.svg" alt="7iNet" height="80" />
  </a><!--
  --><a href="https://www.starvm.cn/" target="_blank">
    <img src="./docs/images/starvm.png" alt="StarVM 星空云" height="80" />
  </a><!--
  --><a href="https://idc.25y.cn/" target="_blank">
    <img src="./docs/images/turaidc.png" alt="二五云" height="80" />
  </a><!--
  --><a href="https://www.idcxl.cn/" target="_blank">
    <img src="./docs/images/xianlin.webp" alt="仙林云" height="80" />
  </a><!--
  --><a href="https://cloud.shanshui.site/" target="_blank">
    <img src="./docs/images/shanshui.png" alt="山水画路" height="80" />
  </a>
</p>

## 💬 开发交流

欢迎加入 TuraIDC 开发交流 QQ 群 **1105174267**，讨论产品、架构、插件开发与部署运维。

<p align="center">
  <a href="https://qm.qq.com/q/Doa31p5M30" target="_blank">点击链接加入群聊【TuraIDC 业务财务系统】</a>
  <br>
  <img src="./docs/images/qrcode_1787147945469.jpg" alt="TuraIDC 开发交流 QQ 群二维码" width="220">
</p>

## 🗺️ Roadmap

当前版本进行中的工作（详见 `docs/internal/execution-plans/active/`）：

- 后端专家团审查修复计划（认证、财务、并发安全域）收尾
- 定时任务体系重构方案
- 日志归档系统可靠性重构方案
- 数据库专家团审查修复计划
- 调度 VNC 上游开通续费插件审查修复
- 报表中心方案
- 日志检索与归档协同
- 短信验证码链路完善
- 告警通道接入（待产品/运维确认渠道）

## 📊 项目热度

<a href="https://www.star-history.com/?repos=25Cloud%2FTuraIDC&type=date&legend=top-left">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://api.star-history.com/chart?repos=25Cloud/TuraIDC&type=date&theme=dark&legend=top-left&sealed_token=DLZeeKcw05mIrh2HqJHHcah_CJlwXqq0_AW-LpSPtWsFoVE6Px46XG3BoaMrvOmP-N-Pcp22-B-fQna7PXyJum3iYhdzpsJD0xsfA7tCvxXDdFS3-MSOeg" />
    <source media="(prefers-color-scheme: light)" srcset="https://api.star-history.com/chart?repos=25Cloud/TuraIDC&type=date&legend=top-left&sealed_token=DLZeeKcw05mIrh2HqJHHcah_CJlwXqq0_AW-LpSPtWsFoVE6Px46XG3BoaMrvOmP-N-Pcp22-B-fQna7PXyJum3iYhdzpsJD0xsfA7tCvxXDdFS3-MSOeg" />
    <img alt="Star History Chart" src="https://api.star-history.com/chart?repos=25Cloud/TuraIDC&type=date&legend=top-left&sealed_token=DLZeeKcw05mIrh2HqJHHcah_CJlwXqq0_AW-LpSPtWsFoVE6Px46XG3BoaMrvOmP-N-Pcp22-B-fQna7PXyJum3iYhdzpsJD0xsfA7tCvxXDdFS3-MSOeg" />
  </picture>
</a>

## 🧑‍💻 贡献者

[![Contributors](https://contrib.rocks/image?repo=25Cloud/TuraIDC)](https://github.com/25Cloud/TuraIDC/graphs/contributors)

## 📁 目录结构

```
TuraIDC/
├── backend/                  # Laravel 后端
│   ├── app/                  # 业务代码（模型/服务/命令/中间件）
│   ├── config/               # 配置（含可选集成占位）
│   ├── database/
│   │   ├── schema/           # 完整结构基线 mysql-schema.sql（新环境初始化）
│   │   ├── migrations/       # 增量迁移
│   │   └── seeders/          # 系统默认配置
│   ├── plugins/              # 8 个插件域（供应商/支付/短信/验证码/实名/邮件/扩展/社交登录）
│   ├── routes/               # api.php / v2-admin.php / v2-client.php / v2-open.php / v2-zjmf-upstream.php / web.php
│   └── scripts/              # 构建与运维脚本
├── frontend-admin-v3/        # 管理后台（端口 5174）
├── frontend-user-v3-www/     # 官网门户（端口 5175）
├── frontend-user-v4-console/ # 用户控制台（端口 5173）
├── shared/                   # 跨前端共享包
├── site-web/                 # Astro 开源宣传官网（www.turaidc.com）
├── docs-web/                 # VitePress 多语言文档站（docs.turaidc.com）
├── deploy/                   # 原生部署、Nginx、systemd、安全与 CI 脚本模板
├── demo/                     # 静态演示站与构建脚本
└── docs/                     # 项目长期文档记录系统
```

## 🔧 环境要求

- PHP 8.3+（必需扩展：`pdo_mysql`、`redis`、`openssl`、`mbstring`、`fileinfo`、`json`；建议 `curl`、`zip`、`gd`）
- MySQL 5.7.9+ / 5.7.44 或 8.0+（双版本兼容基线，最低支持 5.7.8；5.7 部署需在 my.cnf 设置 `explicit_defaults_for_timestamp=ON`，详见 docs/guide/deploy/generic.md）
- Redis 6.0+（生产环境必需，分布式锁依赖 Redis）
- Composer 2.x
- Node.js 20+（构建前端）

## 🧭 从智简魔方财务系统迁移

正在使用智简魔方财务（ZJMF，`shd_` 前缀）并想切换到 TuraIDC？支持将老站业务数据一键迁移：

- **产品 / 用户 / 订单 / 账单 / 工单 / 服务** 全量迁移（从 `mysqldump` 流式解析，无需源库在线）
- **上游供应商** 自动同步并解密 API 密钥，恢复实时开通 / 续费 / 控制能力
- **实名认证、商品配置项、OS 系统选择** 等细节数据完整落地
- 老用户密码 `###md5` 无缝兼容，登录后自动升级

> 📖 完整分步教程（含生产踩坑记录）：[从智简魔方财务系统迁移](docs/guide/migrate/zjmf-finance.md)

```bash
# 示例：迁移主流程（预检 → 重建分组 → 迁移数据 → 预热缓存）
python3 backend/scripts/mofang_to_turaidc_migrator.py --dry-run
php artisan app:reorganize-product-groups
php artisan optimize:clear && php artisan app:warmup-site-cache
```

## 🚀 快速开始（开发环境）

### 1. 后端

```bash
cd backend
cp .env.example .env
# 编辑 .env：DB_HOST / DB_PORT / DB_DATABASE / DB_USERNAME / DB_PASSWORD 等
composer install
php artisan key:generate

# 初始化数据库（新库）：先导入完整结构，再执行增量迁移
mysql -u root -p finance < database/schema/mysql-schema.sql
php artisan migrate --force

# 写入系统默认配置
php artisan db:seed --class=Database\\Seeders\\SettingsSeeder

# 创建管理员（role_id 需为超级管理员角色 id）
php artisan tinker
App\Models\AdminUser::create([
    'username' => 'admin',
    'password' => 'password',
    'role_id'  => 1,
    'nickname' => '管理员',
    'status'   => 1,
]);

# 启动开发服务（统一使用 app:serve，不使用 php artisan serve）
php artisan app:serve
```

### 2. 前端

```bash
# 仓库根目录安装依赖（pnpm workspace）
pnpm install --frozen-lockfile --shamefully-hoist
pnpm config set verify-deps-before-run false

# 分别启动三端（开发端口：官网 5175 / 控制台 5173 / 管理端 5174）
pnpm run dev:user-v3-www
pnpm run dev:user-v4-console
pnpm run dev:admin-v3
```

### 3. 后台进程

生产环境由每分钟 `cron` 驱动 `php artisan schedule:run`（调起 `scheduler:heartbeat`、`queue:drain` 与 `scheduler:liveness`）并配合独立 `vnc:relay` 常驻进程，详见 [部署与调度指南](docs/guide/deploy/scheduling.md)：

```bash
php artisan schedule:run
php artisan vnc:relay
```

## 🚀 快速开始（原生部署）

本项目统一采用**原生部署**路线，直接运行系统原生的 Nginx + PHP-FPM + MySQL + Redis，提供三种文档化方式：

- **裸机源码部署（推荐）**：[docs/guide/deploy/bare-metal.md](docs/guide/deploy/bare-metal.md)（Debian / Ubuntu 原生服务 + systemd + cron）
- **宝塔面板部署**：[docs/guide/deploy/bt-panel.md](docs/guide/deploy/bt-panel.md)（面板建站、SSL 与计划任务托管）
- **通用手动部署**：[docs/guide/deploy/generic.md](docs/guide/deploy/generic.md)（任意 Linux / Windows 环境）
- **从旧版 Docker 部署迁移**：[docs/guide/migrate/docker-to-native.md](docs/guide/migrate/docker-to-native.md)（数据卷导出、原生切流与回滚步骤）

### 1. 创建并配置 `backend/.env`

先复制环境变量模板、准备运行目录并生成 `APP_KEY`，再编辑 `backend/.env` 填写必填项：

```bash
cd backend
cp .env.example .env
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
  storage/logs storage/app/public bootstrap/cache public/uploads public/media
composer install --no-dev --optimize-autoloader
php artisan key:generate
```

在 `backend/.env` 中必须填写以下配置：

- **运行模式**：`APP_ENV=production`、`APP_DEBUG=false`
- **数据库与缓存**：`DB_HOST`、`DB_PORT`、`DB_DATABASE`、`DB_USERNAME`、`DB_PASSWORD`、`REDIS_HOST`、`REDIS_PORT`、`REDIS_PASSWORD`
- **初始管理员口令**：`INSTALL_ADMIN_PASSWORD`（至少 12 位强口令；留空或弱口令会被 `install_db.py` 拒绝，初始化完成后可删除该行）
- **四个公开地址**（需统一 HTTP 或 HTTPS 协议；`APP_URL` 必须为无路径根地址，三端前端支持四独立域名或单域名子路径如 `/console`、`/admin` 且互不相同；若官网与控制台同源，控制台必须带子路径）：

| 变量                           | 必填 | 说明                                       | 示例                          |
| ------------------------------ | ---- | ------------------------------------------ | ----------------------------- |
| `APP_URL`                      | 是   | API 公开根地址（无路径；单域可与官网同源） | `https://api.example.com`     |
| `FRONTEND_URL`                 | 是   | 官网地址                                   | `https://www.example.com`     |
| `CLIENT_CONSOLE_URL`           | 是   | 用户控制台地址                             | `https://console.example.com` |
| `ADMIN_URL`                    | 是   | 管理端地址                                 | `https://admin.example.com`   |
| `CLIENT_SESSION_COOKIE_DOMAIN` | 否   | 跨子域共享登录态时填父域，单域部署可不配   | `.example.com`                |

### 2. 初始化后端与构建前端

完成 `backend/.env` 配置后，执行环境自检、数据库初始化与前端构建：

```bash
# 1) 后端自检、数据库初始化与缓存（仍在 backend/ 目录执行）
php artisan app:doctor
python3 scripts/install_db.py
php artisan config:cache && php artisan route:cache

# 2) 回到仓库根目录，构建三个前端静态产物（从 backend/.env 统一读取四个公开地址并输出到各端 dist/）
cd ..
pnpm install --frozen-lockfile --shamefully-hoist
pnpm config set verify-deps-before-run false
pnpm run build:frontends
```

### 3. 配置 Web 服务、常驻进程与存活探针

- 按 [裸机源码部署](docs/guide/deploy/bare-metal.md)、[Nginx 伪静态规则](docs/guide/maintain/nginx-rules.md) 与 `deploy/nginx/` 模板配置四端站点、安全响应头与 `/ws/vnc` 转发；
- 按 [部署与调度指南](docs/guide/deploy/scheduling.md) 配置每分钟 `cron`（`php artisan schedule:run`）、独立存活探针（`php artisan scheduler:liveness`）与 `php artisan vnc:relay` 常驻进程；
- 部署完成后先执行一次 `php artisan schedule:run`（或等待 cron 首次触发写入心跳），再显式携带 API 域名 `Host` 头验证健康检查与就绪状态：

```bash
# HTTP 站点（如裸机 80 端口配置）
curl -s -H "Host: api.example.com" http://127.0.0.1/api/health
curl -s -H "Host: api.example.com" http://127.0.0.1/api/ready

# 仅监听 443 HTTPS 站点（如使用 deploy/nginx/backend-api.conf.example）
curl -sk --resolve api.example.com:443:127.0.0.1 https://api.example.com/api/ready
```

## 🏗️ 构建前端产物

`pnpm run build:frontends` 会统一读取 `backend/.env`（或同名环境变量）中的 `APP_URL` / `FRONTEND_URL` / `CLIENT_CONSOLE_URL` / `ADMIN_URL`（四个地址协议一致、`APP_URL` 无路径、三个前端地址互不相同，支持多域名及单域名子路径），依次构建三端并输出到各自 `dist/`。

## 📚 文档

- [部署指南](docs/guide/deploy/generic.md) · [运维与调度](docs/guide/deploy/scheduling.md)
- [开源与商业许可](docs/guide/licensing.md)：AGPL 强制义务、商业授权适用场景与获取方式
- [贡献指南](docs/develop/contributing.md) · [贡献者许可协议（CLA）](CLA.md)
- [商业许可（草案）](LICENSE-COMMERCIAL.md)
- [安全政策](SECURITY.md) · [行为准则](CODE_OF_CONDUCT.md)
- [文档官网维护指南](docs/internal/governance/docs-web-maintenance.md) · [变更记录](docs/internal/changelog.md)

## 📄 开源许可（双许可）

本项目采用 **AGPL-3.0-or-later + 商业许可** 的双许可模式，仓库地址：<https://github.com/25Cloud/TuraIDC>。

### 免费使用：AGPL-3.0-or-later

任何个人、组织、小企业可根据 [GNU Affero General Public License v3.0 或更高版本（AGPL-3.0-or-later）](LICENSE) **免费使用**本项目（含商业经营），但需承担 AGPL 强制开源义务：

- **修改需上线开源**：修改版通过网络向用户提供服务时，必须向这些用户提供完整源码（AGPL 第 13 条，包含自己的改动）；禁止「只部署不开源」、「内部使用」、「私有化交付」等行为。
- **不得闭源再分发**：二开后的对外服务同样受 AGPL 约束；需要闭源商用需取得[商业授权](LICENSE-COMMERCIAL.md)，您不得自行删除许可证与版权声明。
- **保留署名与许可**：不得删除 `LICENSE`、文件头版权声明、前端页脚/侧栏的版权与仓库链接，也不得把 TuraIDC 品牌包装成自研产品对外宣传。
- **依赖文件需合规**：引入新依赖前确认其许可证与 AGPL 兼容，并在改动说明里注明引入的依赖文件。
- **通用改进优先回流上游**：修 bug、做兼容、补文档请 Pull Request 到本仓库，而非长期维护私有分支。
- 获取源码：使用 `git clone https://github.com/25Cloud/TuraIDC.git`、下载 [Release 源码包](https://github.com/25Cloud/TuraIDC/releases)，或见[开源与商业许可](https://docs.turaidc.com/guide/licensing)。未修改的部署只需在站点保留官方仓库的入口（官网页脚「开源仓库」与 `/open-source` 页面即为此提供）。

### 商业使用：闭源使用的可选授权

面向不能公开源码的**敏感企业**（政企、金融、医疗等）、私有化交付与闭源二次开发场景，可购买[商业许可证（草案）](LICENSE-COMMERCIAL.md)：

- **200 元/年**，按「每个组织每个生产部署」计（多部署、OEM、白牌等可协商，具体以订单为准）；
- 授权范围内**可闭源使用、修改后不公开**，**免除 AGPL 第 13 条**网络源码提供义务；
- **不含商标授权**，不得转售、白牌或再分发源码；
- **不提供额外功能**：商业版与开源版源码相同，付费只会解决闭源使用的许可问题；
- 取得方式：在 [Issues](https://github.com/25Cloud/TuraIDC/issues) 提交「商业授权申请」，或邮件 `contact@turaidc.com`。

> ⚠️ 商业许可与 CLA 均为工程侧草案，正式对外签署前需经法务或专业律师复核。

### 贡献与规范

- 提交贡献前请签署[贡献者许可协议（CLA）](CLA.md)：个人在 PR 评论声明、组织邮件签署。CLA 明确授予项目方版权与专利许可，并**允许项目方以 AGPL-3.0-or-later 与商业许可双许可分发**——没有这条再许可授权，商业许可模式不成立。
- 参与社区请遵守[行为准则](CODE_OF_CONDUCT.md)；发现安全漏洞请按[安全政策](SECURITY.md)私下报告，**不要公开提交细节**。
- 本站官网提供「开源仓库」与「开源版本」入口，任何用户都能获取完整源码与部署文档。

> 说明：本项目管理后台与控制台基于 [TDesign Vue Next Starter](https://github.com/Tencent/tdesign-vue-next-starter) 构建；TuraIDC 自有代码采用 AGPL-3.0-or-later，TDesign 原始代码及其许可声明继续采用 MIT，详见各子目录的 `LICENSE`。
