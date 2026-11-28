---
status: 进行中
updated: 2026-11-24
owner: TuraIDC 维护团队
---

# TuraIDC 安全问题根除计划

本计划针对 [Bug.md](Bug.md) 登记的 2 个 S1、10 个 S2 和治理缺陷。报告基线 `d536e2d5ef5501915a7c1626d4bcac4a88e58355` 不在当前仓库，当前 `HEAD` 为 `359a8a912b3ed87b4fa7681a54f64b28f6c01d1c`，工作树含未提交的本地修复、测试、文档和 AOCI 修改。本轮已按当前源码实施可独立修复项，状态与剩余门禁以长期计划的「2026-11-22 报告的当前修复批次」为准。

本文件是本次报告复核的任务入口，长期执行计划仍以 [`docs/internal/execution-plans/active/security-audit-remediation-2026-11-17.md`](docs/internal/execution-plans/active/security-audit-remediation-2026-11-17.md) 为真源。本文件的 S1/S2/G 门禁与未完成项已同步到该计划，并在 `docs/catalog.json` 保留唯一登记。两份文件的编号、状态或基线冲突时，以当前源码、测试和长期计划的实施记录为准。

## 1. 目标、边界与完成定义

- 目标是消除可篡改业务载荷、重复执行高风险动作、认证竞态、未受控出站请求、未认证上传和未验证供应链输入。
- 代码和测试夹具修改仅限当前仓库及隔离环境。生产配置和部署属于独立执行阶段，必须经过备份、staging、灰度、日志观察和可执行回滚。
- 关闭 legacy 入站兼容不等于关闭 outbound legacy fallback。两者使用独立配置和独立验收。
- S1 只有在代码、并发回归、独立复核、CI 和 staging 门禁全部通过后才可关闭。S2 还需完成相关协议、依赖或部署条件验收。状态必须区分源码确认、条件待运行时确认、构建事实未验收、局部确认和 `needs_review`。
- 外部动作不承诺 exactly-once。对不可撤销或不可幂等动作使用 invocation idempotency key、租约、`unknown` 状态和对账流程，避免“数据库写入失败后自动重跑”。

## 2. 批次顺序

| 批次            | 范围                                     | 交付目标                                      | 依赖     |
| --------------- | ---------------------------------------- | --------------------------------------------- | -------- |
| W0 立即缓解     | S1-01、S1-02                             | 可回滚缓解、永久修复设计和发布阻断            | 基线核对 |
| W1 认证并发     | S2-01、S2-02、代登录残余、S2-04、S2-05   | 原子消费、统一用户锁、CSRF 分层和会话边界     | W0       |
| W2 上传与出站   | S2-06、S2-07、slug 路径                  | 统一 SSRF 策略和完整上传 middleware           | W0       |
| W3 支付与供应链 | S2-03、S2-08、S2-09、S2-10、通用商户校验 | 严格验签、索引信任根、可审计构建              | W1       |
| W4 治理与收口   | G-04、G-06、G-07                         | 关闭剩余治理缺口，完成 CI、staging 和回滚演练 | W1-W3    |

## 3. W0 · 立即缓解与基线核对

1. 在目标提交或等价源码上复核报告所列路径、配置名、路由栈和测试入口。记录目标提交、实际 HEAD、差异和每条结论的 `confirmed`、`conditional` 或 `needs_review` 状态。
2. 生产缓解前必须备份 exact 配置、数据库和受影响 Redis 键空间，先在 staging 验证拒绝日志、健康检查和回滚。明确审批人、观察窗口、`backup_id`、回滚命令和日志指标后，生产只允许关闭 `ZJMF_ALLOW_INBOUND_LEGACY_SYNC_SIGNATURES`。保留 outbound legacy fallback 的独立开关，避免误伤已知出站兼容。
3. 在 AI 高风险工具上临时要求管理员人工二次确认或暂停执行入口。临时开关必须可回滚，不能把数据库幂等字段当作执行前 claim。目标提交、备份可恢复性或日志指标无法确认时停止，不进入后续批次。
4. 建立安全修复分支，记录数据库、Redis、配置和镜像的回滚面。不得在 `main` 直接写入或部署。

**W0 验收**：legacy 入站在关闭时无业务写入，AI 暂停策略可观测且可恢复，目标基线核对、备份哈希、staging 回滚和观察窗口记录完整。W0 只是可回滚缓解，不关闭 S1。若不能确认目标提交或任一回滚证据缺失，停止在 W0。

### 3.1 S1 永久修复与关闭门禁

W0 的配置关闭和人工暂停不能替代永久修复。S1-01 必须定义版本化入站协议，签名覆盖 canonical 完整业务载荷、协议版本、时间戳、nonce、事件键和来源上下文。重放记录与业务事件进入同一幂等事务或可恢复状态机，同 payload 重试返回既有结果，失败可安全重试，同 nonce 异载荷拒绝。legacy 关闭后不得以 outbound fallback 代替入站验收。

S1-02 必须实现 `pending → processing` 原子 claim，claim 失败不得运行工具，并记录 lease、invocation idempotency key、外部调用结果和对账入口。整改前 invocation schema 只有 `pending/confirmed/rejected/failed/done`；本轮已补新增结构迁移与恢复测试，兼容性以实际双版本结果验收。进程崩溃或外部成功而落库失败时统一进入 `unknown`，停止自动重跑，人工或对账收敛后才允许结束。

S1 关闭必须同时提供双请求或双进程并发、崩溃或超时、重复重试、真实外部副作用屏障、CI、独立复核和 staging 证据。S1-01 还必须提供生产开关回读、legacy 拒绝日志和观察窗口证据，S1-02 必须提供生产 AI 暂停或 claim 状态的有效配置回读。

## 4. W1 · 认证、令牌与 CSRF

### 4.1 OTP 原子消费

使用 Redis Lua 实现“比较验证码、删除验证码、清理 attempts”单次原子操作。错误验证码不能消费正确验证码。Redis 不可用时拒绝验证并记录可检索事件。测试覆盖双请求、错误码、过期、重试上限和 Redis 故障。

### 4.2 密码重置与验证码登录

验证码登录和密码重置共用用户行锁。密码重置在锁内更新密码版本、吊销旧 token 并使登录验证码失效或绑定版本。登录 token 的签发必须受同一事务顺序约束，不能在重置提交后重新签发旧会话。使用两个独立数据库连接模拟两种并发顺序，并在 MySQL 5.7.44 与 8.x 上分别留存结果。

### 4.3 代登录凭证

把 UA hash、凭证主体和过期时间绑定在 Redis 条目中，用 compare-and-delete 原子兑换。错误 UA 不得消耗合法凭证，成功兑换只能发生一次。保留现有路径、来源和审计约束。

### 4.4 CSRF 与 Cookie 会话

先验证实际路由栈、`SANCTUM_STATEFUL_DOMAINS`、Cookie domain、Origin/Referer、CORS credentials 和浏览器跨站或同站跨源行为。仅当运行证据证明 Cookie 会被发送且没有 CSRF token 时，才把 S2-04 标为 confirmed。随后区分 Sanctum stateful cookie 路由和 bearer/token 路由，恢复 stateful 写请求的 CSRF 校验，不得通过全局 `api/*` 规则覆盖两类路由。

host-only Cookie、CSP 和同源隔离仅为临时缓解，不能关闭 S2-05。最终关闭要求浏览器运行时不再通过 `document.cookie` 读取或写入 bearer token，认证改为 HttpOnly BFF 或等价不可读会话。旧 token 必须有版本化迁移、撤销、登出、多端兼容和跨子域回归证据。

**W1 验收**：认证并发测试通过，错误输入不泄露账号状态，不会复活被吊销 token。浏览器测试分别验证 bearer、stateful cookie、同站兄弟域和真正跨站写请求。S2-05 还必须证明 JavaScript 读取为零、旧 token 撤销、XSS/同级站点夹具和 BFF 端到端。只完成临时措施时保持“部分修复”，不得关闭条目。

## 5. W2 · 出站 SSRF、上传与路径安全

### 5.1 统一出站策略

先建立所有 URL、Host、连接客户端和调用点 inventory，至少覆盖 AutoRefund、Cap、SMAPI、Stay33、Epay、ZJMF、HostingPanel 和 VNC。每项记录解析、连接固定、代理、重定向、Host/SNI、secret 发送和测试证据。未列入 inventory 的直连一律视为未验收。

建立共享 `OutboundEndpointPolicy` 执行层，配置保存只做早期提示，每次发送 secret 前重新解析并校验。解析 A 和 AAAA 全部结果，拒绝私网、环回、链路本地、保留和云元数据地址。固定已审查连接 IP，禁用代理和自动重定向，插件 allowlist 只能进一步收窄范围。合法 HTTP、不完整 CA 或协议跳转例外必须有供应商依据、范围、owner、到期日和独立回归，不能由共享策略一刀切改变，也不能跨 origin 发送认证头或登录体。

隔离网络测试混合 DNS、DNS rebinding、恶意重定向、环境代理、TLS Host/SNI 和 secret 不出网。HTTP fake 不能代替实际受控接收端和代理观察点。

### 5.2 v2 ZJMF 上传

让 `/api/v2/zjmf/upload_image` 按正确顺序执行 JWT、配置开关/IP 白名单、专用限流、文件 MIME/大小/文件名、私有存储和账号归属检查。若现有 `verify.ticket.upstream.upload` 只识别 legacy token，增加明确的 JWT 适配 middleware，不直接套用错误的凭证语义。更新路由清单并测试关闭开关、错误 token、非白名单、超限、跨账号引用和并发清理。

路由变更后执行 `php backend/scripts/export_api_inventory.php`，核对 `docs/develop/api/backend-api-catalog.md` 仅由脚本生成，再运行 `pnpm run docs:check`。不得手工编辑 API 清单。

### 5.3 插件 slug

只接受 `[a-z0-9_]+` 的 slug。安装、升级、删除前对目标目录做 realpath 根校验，禁止通过索引条目越界移动或删除目录。恶意索引、force 安装和失败回滚均使用隔离临时目录。

**W2 验收**：每个 inventory 项的实际连接目标可证明，上传 middleware 和错误响应符合 API 契约，插件目录操作只能发生在受控根目录内。未完成 inventory、例外批准或连接层回归时，相关条目保持未验收。

## 6. W3 · 支付与供应链

### 6.1 支付回调

在支付发布前先产出 Payment、Invoice、Order、Account、Refund 以及人工处理、取消、回调、查单和退款路径的锁图与稳定顺序。锁图、MySQL 5.7.44 与 8.x 对照矩阵及双连接回归未完成前，不进入支付发布验收。死锁重试仅包围纯数据库幂等段，外部请求一旦发出不得自动重发，需进入 `unknown` 和对账。

支付宝只接受明确的 RSA2，严格 Base64 解码，拒绝缺失或未知 `sign_type`，并把验签成功的商户号、金额和订单号绑定到入账。通用支付入口强制执行网关合同要求的商户号校验。补充重复键、重放、金额、商户和异常业务码测试。

锁图和测试证据必须随批次保存，不能用单一路径的支付回调测试替代取消、人工处理、查单和退款路径。

### 6.2 插件市场

首发方案采用固定信任根的 Ed25519。规范化条目、slug、提交和 archive digest 后做签名验证。缺签、未知 key、签名不匹配、归档摘要不匹配和越界 slug 一律拒绝安装。旧索引保留可回滚快照，但不能作为成功安装的信任依据。minisign 仅作为后续替代方案，不能与首发门禁混用。

### 6.3 构建依赖

锁定 `deploy/docker/backend/Dockerfile` 中 PECL Redis 的版本、来源 URL 和 SHA-256，下载内容不匹配或版本未知时阻断。Composer 只允许官方源或可信内部代理，逐项记录 lock 包名、来源 URL、可验证摘要或阻断原因，空 `shasum` 不得静默放行。`.github/workflows/ci.yml` 必须明确 Composer audit、当前包管理器的 `pnpm audit`、PHPStan 和测试 job。Docker 发布必须保存 SBOM、源码 SHA、镜像 digest 和依赖清单，并比较重复构建结果，差异时阻断。`.github/workflows/docker-image.yml` 的 `sbom:true`、provenance 和 release-manifest 作为发布证据。skipped、cancelled、pending 或缺失 job 均不算通过。保留上一份已验收产物作为回滚点。

**W3 验收**：支付回调和锁序定向测试通过，恶意索引和未知签名无法安装，构建在干净环境可复现并输出 SBOM，镜像只引用验收摘要。S2-09 和 S2-10 的关闭记录必须包含对应门禁证据链接和产物摘要。

## 7. W4 · 治理、发布和低危收口

- 收口 G-04 账号枚举、G-06 main 分支保护和 G-07 SVG 边界。G-02 的锁图在 W3，G-03 的 compare-and-delete 在 W1，G-01 已在 W2，G-05 已在 W3，W4 只归档各项最终证据。
- 统一手机号和邮箱验证码接口的匿名响应、时序和审计字段。
- 将 SVG 白名单收窄为 JPEG、PNG、WEBP，或强制下载 SVG 并验证真实 Content-Type。
- 从 GitHub API 回读 `main` 分支保护、required checks、审查人数、force push 和发布 tag 保护，不能只记录配置意图。
- 以 staging 完整执行数据库备份、迁移、缓存清理、PHP-FPM 重启、健康检查、业务回归和日志核对。每批保存 owner、backup_id、CI run、staging receipt 和回滚命令。生产采用小流量灰度，观察认证失败、AI 工具调用、上传拒绝、出站阻断、支付回调和安装失败指标，并保存生产 receipt。
- 回滚先冻结 `schedule:run`、队列消费者和高风险外部动作，再按已验收发布清单恢复应用镜像、配置和依赖。数据库仅在结构或数据损坏且备份可验证时恢复。Redis 不做整库回滚，不恢复锁、队列、token 或 session 等易重放键，只能按键空间和用途做有证据的恢复，并在恢复后核对重复副作用和令牌失效。任何外部动作不确定时停止自动重试并进入对账。收尾验证 `scheduler:liveness`、`/api/ready`、队列、端口、日志和公网行为。

## 8. 统一验收矩阵

| 门禁     | 通过条件                                                                         |
| -------- | -------------------------------------------------------------------------------- |
| 源码     | 每个问题有最小改动、调用链覆盖和无新增敏感日志                                   |
| 定向回归 | 覆盖合法成功、拒绝、并发、重放、错误配置和失败恢复                               |
| 独立复核 | SubAgent 复核 diff、兼容入口、回滚路径和测试缺口                                 |
| 本地质量 | `cd backend && php artisan test`，受影响前端 build/E2E，依赖和静态检查按范围执行 |
| 文档     | `pnpm run docs:check`，必要时 `pnpm run docs:freshness`                          |
| CI       | 实际 GitHub Actions job 全部完成并通过，区分 queued、cancelled、failed 和 green  |
| staging  | 备份、迁移、健康、真实浏览器流程、受控网络和回滚演练通过                         |
| 生产     | 灰度观察、进程/PID、端口、日志、数据库状态和公网行为均有证据                     |

关闭记录还必须按“问题 → 源码/测试 → Actions job → artifact/receipt → 关闭条件”建立映射。S1-01/S1-02 至少绑定后端并发回归和 Feature job，S2-05 绑定浏览器 E2E 与 BFF 端到端，S2-09/S2-10 绑定 Composer/PECL lock check、Docker release-manifest 和 SBOM，上传问题绑定 API 清单生成物。CI 的 skipped、cancelled、pending 或缺失 job 均保持未通过，不能用本地 `php artisan test` 或 HTTP 200 替代。

本轮已进入本地代码修复与定向回归，并执行独立 SubAgent Review；CI、staging、生产、双版本 MySQL 和真实外部副作用仍为 `not verified`。未满足关闭门禁的条目继续保持未关闭。

## 9. 进度

- [x] 收录报告基线、严重级别、成立条件和独立只读复核声明，代理 receipt 尚未归档。
- [x] 建立 S1 优先、认证并发、上传/SSRF、供应链和治理批次。
- [ ] 核对目标提交并完成 W0 立即缓解。
- [ ] 完成 W1-W4 全部代码和验收；本地修复含 S2-04/S2-05 会话迁移已实施，相关运行验收和部署门禁按长期计划记录；G-06 受 GitHub 套餐限制。
- [ ] 完成 CI、staging、生产灰度和回滚验收。
- [x] 将本入口新增的 S1/S2/G 门禁同步到 `docs/internal/execution-plans/active/security-audit-remediation-2026-11-17.md`、`docs/internal/execution-plans/README.md` 和 `docs/catalog.json`，完成唯一真源登记。

## 10. 决策日志

| 日期       | 决策                                               | 依据                                                          |
| ---------- | -------------------------------------------------- | ------------------------------------------------------------- |
| 2026-11-22 | 重建根目录 `Bug.md` 与 `Plan.md`，不恢复旧基线台账 | 用户要求记录当前报告，旧文件针对 `04621614`，与本报告基线不同 |
| 2026-11-22 | 先关闭 inbound legacy，再设计兼容期完整 HMAC       | S1-01 可在配置开启时篡改业务字段，默认安全边界应 fail-closed  |
| 2026-11-22 | AI claim 之外增加幂等键、租约和 unknown 对账       | 原子 claim 不能证明外部副作用与数据库确认的 exactly-once      |
| 2026-11-22 | 把当前代登录结论改写为错误 UA 消费的可用性缺陷     | 独立复核确认当前代码已先 pull 后校验 UA                       |

## 关联文档

- [问题清单](Bug.md)
- [安全策略](SECURITY.md)
- [安全审计策略](codex-security-strategy.md)
- [工作规则](docs/internal/governance/WORKING_RULES.md)
- [执行计划索引](docs/internal/execution-plans/README.md)
