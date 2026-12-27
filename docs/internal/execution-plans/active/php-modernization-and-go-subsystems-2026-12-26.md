---
status: 进行中
updated: 2026-12-26
owner: backend-platform
---

# 大规模现代化 PHP 升级加固与 GoLang 模块化子系统实施计划

## 背景

当前 `backend/` 约 1,531 个 PHP 文件（~26.1 万行）运行在 Laravel 12 + PHP 8.3/8.4 基线上，存在四类结构性短板：

1. **PHP 版本与类型防线滞后**：PHP 8.4 活跃支持将于 2026-12-31 结束，PHP 8.5.14（Active Support 至 2027-12-31）与 PHP 8.6.1（Active Support 至 2028-12-31，需 Laravel 13）均已发布；`backend/phpstan.neon.dist` 停留在 Level 5 且未覆盖 `plugins/`，`phpstan-baseline.neon` 积压 1,364 条豁免；仍有 186 个 PHP 文件缺 `declare(strict_types=1)`；全仓仅 1 个 `enum`、32 个 `readonly class`。
2. **核心服务膨胀与数组穿透**：`PaymentService`（5,679 行）、`ProductSyncService`（3,298 行）、`ServiceRenewService`（2,765 行）、`CouponService`（2,644 行）、`ProvisionService`（2,640 行）等承担过多职责，跨层传递大量宽关联数组。
3. **长连接与高频后台 I/O 受限于 PHP 运行模型**：`VncRelayCommand`（1,384 行）以 `stream_select()` 硬扛 WebSocket 转发，受 `FD_SETSIZE=1024` 约束硬编码 `MAX_CONNECTIONS = 256` 且在热路径中派生子进程；每分钟 cron 派生 `queue:drain` / `scheduler:half-minute` / `scheduler:liveness` / `security:ip-ban flush-hits` 加剧冷启动与 `database` 队列锁竞争。
4. **安全契约依赖人工自律**：空密钥 fail-closed、出站 SSRF/DNS Rebinding 防护、敏感参数防栈泄漏、资金幂等锁顺序尚未完全收口到强类型原语与编译/静态门禁。

### 目标

- **PHP 运行时升级至最新稳定生态**：优先评估并推进 **PHP 8.6 + Laravel 13**（若核心依赖/扩展或 CentOS Stream 10 / Debian 13 包源在 Phase 0 校验发现阻断，则先定锚 **PHP 8.5 + Laravel 12/13** 并记录升级缺口，避免空转）。
- **彻底的现代化 PHP 重构与安全加固**：全仓 `strict_types=1`、清零 PHPStan baseline 并纳入 `plugins/`、升级至 PHPStan Level 6 → 8、核心状态机 Backed Enum + `Money`/DTO 不可变值对象、统一安全签名/出站 HTTP 原语、渐进拆解核心上帝类。
- **同仓 GoLang 模块化子系统（控制面 PHP + 数据面 Go）**：在仓库顶层新建 `go-subsystems/`（单一多子命令二进制 `turaidc-edge` + 共享 `pkg/` 底座），首批替换 noVNC Relay，后续按 ROI 扩展统一出站安全代理/上游并发同步与低开销运维守护模块。
- **运行时与队列现代化**：推荐架构升级为 **Redis 队列 + 常驻 Worker + Go 守护子系统**；旧 PHP `VncRelayCommand`、`database` 队列 + `queue:drain` 等遗留模式保留源码并标记 `@deprecated` / 归档，退出默认维护与测试主线。

### 非目标

- 不将财务账务、支付、退款、订单、计费、RBAC 权限或 8 个插件域的业务逻辑迁移至 Go。
- 不破坏现有 MySQL 5.7.44 / 8.x 兼容基线、只增不删迁移铁律、`payments` 禁物理删除铁律与对外 v2 API 契约。

## 范围与验收

- [x] **Phase 0（串行门禁）**：完成 **PHP 8.6 + Laravel 13** 依赖、扩展与宿主机/CI 兼容性验证，确立最终版本锚点与性能基线（VNC 并发吞吐/延迟、OPcache JIT 开启前后对比、PHPStan 错误分布、核心队列延迟）。
- [x] **Track A1（PHP 现代基线与全仓零基线静态门禁）**：`composer.json`、`composer.lock`、`.github/workflows/ci.yml` 与部署模板已切至 PHP 8.6 + Laravel 13；100% 文件覆盖 `declare(strict_types=1)` 并由 `check_architecture.mjs` 规则 12 强制拦截回退；`plugins/` 已纳入 `phpstan.neon.dist` 并彻底清零删除历史 `phpstan-baseline.neon`（2,298 条历史豁免 → 0），同时保留零基线 Level 8 门禁 `phpstan-strict.neon`（`composer analyse:strict`）与架构规则 13（禁止新增 `App\Support\Money` 引用）。**后续迭代**：主配置 `phpstan.neon.dist` 渐进升阶至 Level 6/8。
- [x] **Track A2（领域建模、安全加固与大类拆解）**：核心状态机迁为 Backed Enum；引入不可变 `Money` 与关键业务 `readonly` DTO；收口 `SigningKey`/`SecretSigner`、`OutboundHttpClient`、`#[\SensitiveParameter]` 与资金幂等锁范式；拆解 `PaymentService`、`CouponService`、`ProvisionService`、`ServiceRenewService`、`ProductSyncService`。
- [x] **Track B1（Go 底座 + `vnc-relay` 落地与 CI 质量安全门禁）**：已建立 `go-subsystems/` 与 CI（Go 1.26、`go vet`、`golangci-lint` v2.16.0、`govulncheck` v1.11.0、`go test -race`、`go build`）；已实现 `turaidc-edge vnc-relay` 对齐全部 VNC 安全与协议契约（一次性令牌消费、Origin 白名单、`net.Dialer.Control` 防 SSRF/DNS Rebinding、首帧超时、连接/缓冲防 DoS、多跳代理 `X-Forwarded-For` 优先限流 IP 解析、优雅退出、`/healthz` + `/metrics`）；旧 PHP `VncRelayCommand` / `VncRelayEnsureCommand` 已标记 `@deprecated`。
- [x] **Track B2（Go 扩展子系统基础组件与客户端就绪）**：落地 `egress-gateway`（统一出站安全边车，支持非 UTF-8 载荷 `base64` 无损透传与服务端整批硬超时，基础组件与 `GoEgressGatewayClient` 客户端已就绪、待后续分批接入上游插件驱动）与 `ops-agent`（常驻健康探针、IP 封禁热点计数刷盘与跳过活跃/当日日志的流式历史冷归档）。
- [x] **Track C（运行时、OPcache JIT 与队列切换）**：推荐生产配置切至 **Redis 队列 + 常驻 `systemd` Worker + Go 子系统**；提供可开关的 PHP 8.6 **OPcache Tracing JIT + Preloading** 生产模板（含 CentOS Stream 10 SELinux `httpd_execmem` 兼容说明与压测基线）；`queue:drain` 与 `database` 队列驱动标记废弃/归档并移出默认 CI 维护矩阵。
- [x] **全量回归与门禁**：`pnpm run check:architecture`、`pnpm run test:architecture`、`pnpm run docs:check`（含 `--strict-i18n`）、后端测试、Go 测试与竞态检测全部通过，四语言运维与开发文档已完成同步。

## 实施步骤

采用**“串行定锚 → 多线并行 → 集成验收”**的 DAG 编排，最大化推进效率同时避免跨线冲突：

```mermaid
flowchart LR
    P0["Phase 0 串行: PHP 8.5/8.6+Laravel 13 可行性验证 & 契约冻结"]
    A1["Lane A1: PHP 版本升级 + strict_types + PHPStan 清零/升阶"]
    B1["Lane B1: go-subsystems 骨架 + turaidc-edge vnc-relay"]
    C1["Lane C1: Redis 常驻队列 Worker 与旧模式废弃标记"]
    A2["Lane A2: Enum/Money/DTO + 安全原语 + 上帝类垂直拆解"]
    B2["Lane B2: Go egress-gateway 与 ops-agent"]
    P4["Phase 4 串行: 联调压测 + CI/Systemd 收口 + 文档同步"]

    P0 --> A1
    P0 --> B1
    P0 --> C1
    A1 --> A2
    B1 --> B2
    A2 --> P4
    B2 --> P4
    C1 --> P4
```

### Phase 0：版本验证与接口契约冻结（串行，前置）

1. **最新 PHP + Laravel 生态实测**：
   - 本地安装并实测 `php8.6`（8.6.1）与 `php8.5`（8.5.14）及所需扩展（`pdo_mysql`、`pdo_sqlite`、`mbstring`、`openssl`、`redis`、`bcmath`、`pcntl`、`intl`、`sodium`）。
   - 验证 `laravel/framework`（v13）、`laravel/sanctum`、`larastan/larastan`、`phpstan/phpstan`、`phpunit/phpunit`、`sentry/sentry-laravel`、`lbuchs/webauthn`、`predis/predis`、`laravel/pint` 的 lock 解析与全量测试通过率，确认 CentOS Stream 10（Remi）与 Debian 13（Sury）包可用性。
   - 若 PHP 8.6 + Laravel 13 全链路通过，直接锁死 `php: ^8.6`；若任一核心包/扩展未就绪，立即锁定 `php: ^8.5`（同步升级 Laravel 13 做好 8.6 铺垫），不阻塞后续并行轨道。
2. **冻结 PHP ↔ Go 内部通信契约**：
   - 明确 Redis volatile 一次性令牌结构（VNC 会话载荷、TTL、Origin 与防重放消费方式）。
   - 明确本地环回内部回调协议（`/internal/v1/...`，仅 `127.0.0.1` + 共享 HMAC-SHA256 密钥 + 时间戳窗口防重放 + 空密钥 fail-closed），用于 VNC 上游链接刷新、并发拉取结果回传等控制面交互。

### Wave 1：三大独立轨道并行推进

#### Lane A1（PHP 现代基线与静态门禁）

1. 升级 `backend/composer.json`、`composer.lock` 与 `.github/workflows/ci.yml` PHP 版本，修复新版本弃用项与签名不兼容点。
2. 批量为剩余 186 个 PHP 文件补齐 `declare(strict_types=1)`；在 `backend/scripts/check_architecture.mjs` 新增“所有非模板 PHP 文件必须声明 `strict_types=1`”及“禁止新增无 `OutboundEndpointPolicy` 的裸出站调用”规则（配套变异自测）。
3. 按类别分批清零 `backend/phpstan-baseline.neon`（先补 Model PHPDoc 消除 414 条 `property.notFound`，再清理 `nullsafe.neverNull`、`nullCoalesce.offset`、`argument.type` 等），随后将 `plugins/` 加入 `phpstan.neon.dist`，推进至 Level 6 并规划 Level 8 收口。

#### Lane B1（Go 同仓工程与 `vnc-relay` 子系统）

1. 在仓库顶层创建 `go-subsystems/`（单一 Go module `github.com/caokai674/TuraIDC/go-subsystems`）：
   - `cmd/turaidc-edge/`：统一多子命令 CLI 入口（首期提供 `vnc-relay`）。
   - `pkg/config/`、`pkg/logx/`（结构化脱敏日志）、`pkg/netguard/`（`net.Dialer.Control` 强校验公网 IPv4/IPv6 防 SSRF 与 DNS Rebinding）、`pkg/internalauth/`（HMAC 签名客户端/服务端）、`pkg/telemetry/`（`/healthz`、`/readyz`、`/metrics`）。
   - `internal/vncrelay/`：基于成熟 WebSocket 库 + goroutine 并发中转、Redis 原子一次性消费令牌（`GETDEL` / Lua）、Origin 严格匹配、上游 TLS/WS 握手、首帧超时（20s）、单连接/全局内存配额、连接上限（默认提升至 2,048+，可配置）与优雅排水。
2. 在 Laravel 侧新增极薄的受签名本地内部刷新端点（仅供 Go `vnc-relay` 在上游票据过期时触发 `ServiceVncService` 刷新），前端 `/ws/vnc` 协议与 API 契约保持 100% 兼容。
3. 补齐 Go 单元测试、SSRF 阻断测试、竞态检测（`go test -race`）与压测基准；新增 `.github/workflows/ci.yml` Go CI 任务与 `deploy/systemd/turaidc-vnc-relay.service` 切换方案。
4. 将 `VncRelayCommand.php`、`VncRelayEnsureCommand.php` 标注 `@deprecated`（归档留存，不再作为默认部署或测试主线）。

#### Lane C1（队列与调度运行时现代化）

1. 确立 **Redis 队列 + 常驻 `systemd` Worker** 为默认推荐运行模式（分 `provision`、业务组、定时组三个隔离服务模板），更新 `deploy/systemd/` 与调度配置。
2. 将 `database` 队列驱动的 `queue:drain` 每分钟拉起模式及相关兼容路径标注 `@deprecated` / 归档，移出默认维护与 CI 回归主线，仅保留只读兼容代码与迁移说明。

### Wave 2：深度重构与 Go 子系统扩展（并行推进）

#### Lane A2（PHP 领域建模、安全纵深与大类拆解）

1. **核心状态机与值对象**：
   - 将订单、账单、支付、服务实例、退款、工单核心状态重构为 Backed Enum（含合法状态跃迁约束，落库值与 `shared/statusConfig.js` 保持等价）。
   - 落地不可变 `App\ValueObjects\Money` 与关键业务 `readonly` DTO，逐步淘汰高风险路径的关联数组参数。
2. **安全原语统一**：
   - 统一 HMAC / JWT 签名至 `SecretSigner`（空密钥构造即拒绝 + 固定算法白名单 + `hash_equals`）。
   - 密钥/密码/令牌入参全面标注 `#[\SensitiveParameter]`。
   - 统一出站 HTTP 封装与财务资金并发幂等锁守卫。
3. **核心上帝类按 UseCase/Action 垂直拆解**（严格一域一批、逐批回归测试）：
   - 批次 1：`PaymentService`（5,679 行）→ 拆分为创建支付、回调验签入账、原路退款、渠道对账等独立 Action。
   - 批次 2：`ProvisionService`（2,640 行）与 `ServiceRenewService`（2,765 行）。
   - 批次 3：`ProductSyncService`（3,298 行）与 `CouponService`（2,644 行）。

#### Lane B2（Go 模块化扩展：`egress-gateway` & `ops-agent`）

1. **`turaidc-edge egress-gateway`**：本地环回 HTTP/SOCKS 安全出站边车与上游并发扇出引擎，承接高并发上游状态/库存批量同步（替代 `scheduler:half-minute` / `SyncUpstreamsCommand` 同步阻塞循环），结果经签名批量接口回传 Laravel。
2. **`turaidc-edge ops-agent`**：常驻低内存运维守护模块，承接秒级健康探针、Redis 危险 IP 命中计数定期批量刷盘（替代 `security:ip-ban flush-hits`）与冷日志流式归档压缩（替代高频 PHP CLI 归档）。

### Phase 4：联调验收、CI 收口与文档同步（串行）

1. 完成 PHP + Go 端到端集成测试与同口径压测对比（VNC 并发连接数/延迟/内存、队列吞吐、上游同步耗时）。
2. 收口 `.github/workflows/ci.yml`（PHP 静态/单测/功能测试 + Go lint/test/race/vulncheck + 架构门禁 + 文档检查）。
3. 同步更新 `docs/develop/architecture.md`、`docs/develop/backend.md`、`docs/develop/security.md`、`docs/guide/deploy/scheduling.md` 及 `deploy/systemd/`，将本计划进度收口。

## 风险与回滚

- **风险 1：PHP 8.6 / Laravel 13 第三方包或扩展兼容性阻塞**
  - 缓解：Phase 0 在隔离分支实测锁文件与全量测试，不通过时立即降级定锚 PHP 8.5 + Laravel 12/13，不阻断其他轨道。
  - 回滚：版本升级独立成批提交，可整批回退 `composer.json` / `composer.lock` 与 CI 矩阵。
- **风险 2：核心财务/开通大类拆解引入隐蔽行为回归**
  - 缓解：每次只拆单一职责 Action，保留原 Service 门面方法签名与完整既有 Feature Test，不改数据库表结构与公开 API 契约。
  - 回滚：按批次（PR/commit 粒度）独立回滚，无破坏性数据迁移。
- **风险 3：Go `vnc-relay` 协议或上游兼容细节差异（如部分老旧 websockify 首帧/subprotocol 行为）**
  - 缓解：完整复现现有 `ServiceVncTokenSecurityTest`、`VncRelayPrivateIpGuardTest`、`VncRelayCommandSecurityTest` 覆盖的所有边界；Nginx `/ws/vnc` 仅切换上游端口即可在 Go 与旧 PHP Relay 间毫秒级切回。
- **风险 4：旧模式废弃后仍有存量运维脚本引用**
  - 缓解：旧命令源码保留并打印显式废弃提示，部署文档与 `deploy/systemd/` 同步提供迁移清单；待生产稳定运行一个周期后再评估彻底移除。

## 进度

- [x] 完成现状摸底与基线盘点（PHP 1,531 文件、PHPStan 1,364 条 baseline、`VncRelayCommand` 1,384 行、本地 Go 1.24.5 与 PHP 8.5/8.6 包源可用性核验）。
- [x] 建立正式执行计划并登记至 `docs/catalog.json` 与 `docs/internal/execution-plans/README.md`。
- [x] Phase 0：在独立分支 `feat/php-modernization-and-go-subsystems` 完成 **PHP 8.6.1 + Laravel 13.49.0 + PHPUnit 12.5.51 + Larastan 3.16.0 + PHPStan 2.4.1** 全链路安装、lock SHA-1 供应链校验与 PHP ↔ Go HMAC 内部契约冻结。
- [x] Wave 1（Lane A1 / B1 / C1）主体落地：
  - Lane A1：修复 PHP 8.6 / Laravel 13 / PHPUnit 12 兼容点（`Pdo\Mysql::ATTR_SSL_CA`、`PreventRequestForgery`、`Service` 显式 `$table` + 无构造反射防重入、`ZjmfFinanceTransport` 流句柄双关防护、移除 128 处废弃 `setAccessible(true)` 与 3 处 `curl_close`）；全仓 186 个缺失文件补齐 `declare(strict_types=1)` 并写入 `check_architecture.mjs` 规则 12（含变异自测）；将 8 个插件域 `plugins/` 纳入 `phpstan.neon.dist` 并新增独立零基线 Level 8 门禁 `phpstan-strict.neon`（`composer analyse:strict`）；CI 切至 PHP 8.6 并加入 `go-subsystems` 任务。
  - Lane B1：同仓建成 `go-subsystems/`（`turaidc-edge vnc-relay`、`pkg/netguard`、`pkg/internalauth`、`pkg/logx`、`pkg/telemetry`）与 Laravel 环回签名端点 `/api/internal/v1/vnc/{consume,refresh}` 及 `InternalVncRelayApiTest`；旧 PHP `VncRelayCommand` / `VncRelayEnsureCommand` 标记 `@deprecated`。
  - Lane C1：`config/queue.php` 与 `.env.example` 默认推荐切至 `QUEUE_CONNECTION=redis` + 驱动联动 `TURAIDC_EXTERNAL_QUEUE_WORKER`（兼顾存量 `database` 站平滑升级，同步更新 `production_preflight.mjs` 与 `ProductionReadinessService`），旧 `QueueDrainCommand` 标记 `@deprecated`；交付 PHP 8.6 OPcache + Preloading 生产模板（`deploy/php/turaidc-opcache-jit.ini` 默认关闭 JIT、`backend/preload.php`）。
- [x] Wave 2（PHP 强类型原语、安全纵深、11 个核心 Action 垂直拆解 + Go 扩展子系统业务集成）全部落地：
  - Lane A2：交付 `OrderStatusEnum` / `InvoiceStatusEnum` / `PaymentStatusEnum` / `ServiceStatusEnum`、不可变整数分 `Money` 值对象（含 `multiplyInt` 溢出保护）、fail-closed `SecretSigner`（已接入 `InternalHmacSigner`）、全链路 `#[SensitiveParameter]` 凭据参数加固；完成五大核心上帝类垂直拆解（`PaymentService`、`CouponService`、`ProvisionService`、`ServiceRenewService`、`ProductSyncService` 净瘦身 2,243 行，拆出 11 个 PHPStan Level 8 零错误 Action）。
  - Lane B2：交付 `turaidc-edge egress-gateway` 与 `turaidc-edge ops-agent`、独立最小权限 `/etc/turaidc/edge.env` 模板与强沙箱 `systemd` 单元、PHP 强类型 `GoEgressGatewayClient` 与 `/api/internal/v1/ops/flush-ip-ban-hits` 闭环集成，并接入 `verify_changed.mjs`。
- [x] 独立对抗式安全与架构 ReView 闭环：
  - Go & 边界安全初审检出 5 P1 / 7 P2 / 3 P3（共 15 项）全部修复（含 Go 1.24 `os.OpenRoot` 防 Symlink TOCTOU、`*url.Error` 脱敏、短写超时与停机 `WaitGroup` 门控、独立 `edge.env` 隔离），复审 15/15 `Verified Fixed` → **Pass**。
  - PHP 8.6 & 财务安全初审检出 3 P1 / 4 P2 / 2 P3（共 9 项）全部修复（存量队列驱动联动、strict_types `quote_reply_id` 强转、调账亚分值防错记、`#[SensitiveParameter]` 补全、溢出保护与字符串日期解析）。
- [x] Phase 4：四语言架构文档同步（`docs:i18n:check` 通过）、全套安全/架构/CI/PHPStan/PHPUnit/Go `-race` 门禁收口。
- [x] PR #69 全量综合复审与定向修复轮（2026-12-26）：
  - 针对 Go 子系统（`vnc-relay` / `egress-gateway` / `ops-agent`）、PHP 8.6 + Laravel 13 现代化代码与 `preload.php`、财务与鉴权路径、CI 供应链与工作流以及四语言文档开展了并行专项审查与修复。
  - 文档全量对齐（`zh-CN` / `en` / `zh-tw` / `zh-hk`）：修复 `docs/en/develop/architecture.md` 仓库目录树未翻译说明；同步 `backend.md`、`local-development.md`、`bare-metal.md`、`scheduling.md`、`generic.md`、`generic-more.md` 至 PHP 8.6 + Laravel 13、`turaidc-edge` + `/etc/turaidc/edge.env`（`INTERNAL_SUBSYSTEM_SECRET` 与内部回环 `http://127.0.0.1:8080`）及 Redis 队列 + 常驻 `systemd` Worker 推荐口径；通过 `docs:check` 与 `--strict-i18n` 校验。
  - 后续遗留跟踪（不阻断 PR #69 合入）：主配置 `phpstan.neon.dist` Level 5 → 6/8 升阶以及上游插件驱动分批接入 `GoEgressGatewayClient` 将作为独立后续技术债专项推进。
- [x] PR #69 终审阻塞与技术债彻底清零轮（2026-12-27）：
  - **全仓 PHPStan 零基线**：补齐 70 个 Eloquent 模型关联泛型与 `datetime` 属性标注、4 个 Resource `@mixin`，清零全部 2,298 条历史豁免并移除 `backend/phpstan-baseline.neon`（同步修复 `AliPay\Controller\IndexController` 未定义方法与 `ProductSiteService::siteCatalog()` 返回集合类型缺陷）。
  - **Go CI 质量与安全门禁**：`go-subsystems` 任务升级 Go 1.26，新增 `golangci-lint`（v2.16.0，`gosec`/`errorlint`/`bodyclose`/`misspell`）与 `govulncheck`（v1.11.0）零错误/零漏洞门禁。
  - **审查 P1/P2/P3 全部闭环**：公网 Nginx 封堵 `/api/internal/` + 独立 TLS 默认启用 `127.0.0.1:8080` + `VerifyInternalSubsystemSignature` 双重强校验 `REMOTE_ADDR` 与 `$request->ip()`（P1-1）；`opsagent/archiver.go` 跳过固定名活跃日志与当日日期日志防孤儿 fd 丢日志（P1-2）；`ProductionReadinessService` 补齐 Redis 队列积压校验、`production_preflight.mjs` 补齐 `queue` 与 `INTERNAL_SUBSYSTEM_SECRET` 校验、`verify-native-deploy.sh` 切换至 `QUEUE_CONNECTION=redis` 与全三 Go 子系统验收（P2-1）；`egress-gateway` 与 PHP DTO 支持非 UTF-8 `base64` 无损透传与服务端整批超时（P2-2）；统一 `Money::parseOrZero()` 并新增架构规则 13 禁止新增 `App\Support\Money` 引用（P2-3）；`vncrelay` 回环代理优先从右向左解析 `X-Forwarded-For`（P3-1）。

## 决策日志

| 日期       | 决策                                                                                                             | 原因                                                                                                                                                                                        |
| ---------- | ---------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 2026-12-26 | 升级至最新稳定 PHP 版本（Phase 0 实测通过，直接定锚 **PHP 8.6 + Laravel 13**）                                   | PHP 8.4 活跃支持即将到期；Laravel 13.49 + PHP 8.6.1 + Larastan 3.16 + PHPUnit 12.5 依赖与核心回归已验证全通。                                                                               |
| 2026-12-26 | Go 子系统采用同仓管理（`go-subsystems/`，单一多子命令二进制 `turaidc-edge`）                                     | 契约变更、联调、CI 与发布版本与主仓强同步，降低多仓漂移和部署复杂度。                                                                                                                       |
| 2026-12-26 | VNC 控制面经本地环回 HMAC-SHA256 内部 API（`/api/internal/v1/vnc/*`）与 Go 交互，而非让 Go 直读 PHP 序列化 Redis | 避免耦合 PHP `serialize()` 格式与 Laravel 13 `serializable_classes` 变更，兼顾全测试驱动与统一防重放审计。                                                                                  |
| 2026-12-26 | PHP 8.6 OPcache Tracing JIT 以可开关生产配置模板提供，不作为 Go 子系统替代品                                     | 本地 PHP 8.6.1 实测 C 扩展为主的业务路径 `disable=2253ms` vs `tracing=2247ms`（边际收益低），JIT 仅对纯 PHP 热点循环和常驻 Worker 有明显收益，且 CentOS 10 SELinux 需开启 `httpd_execmem`。 |
| 2026-12-26 | 允许升级运行时至 Redis 常驻 Worker + Go 守护；旧模式保留代码并标记废弃/归档                                      | 消除每分钟 cron 派生与 `database` 队列锁竞争，同时降低老版本维护和测试负担。                                                                                                                |
