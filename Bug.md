# TuraIDC 安全审查问题清单

本清单记录 2026-11-22 安全审查报告的结论，审查声明的基线为 `d536e2d5ef5501915a7c1626d4bcac4a88e58355`。当前 `HEAD` 为 `359a8a912b3ed87b4fa7681a54f64b28f6c01d1c`，工作树含未提交的本地安全修复、回归、文档和 AOCI 索引修改。两者不一致，因此本页不把报告直接标记为当前版本已完成修复。三名独立只读 SubAgent 对当前源码路径进行了复核，代码行为与报告描述基本一致，仍需在目标提交或等价提交上完成正式回归和 CI 验证。

报告称审查阶段使用了五个独立只读代理。本轮文档复核另使用三个同模型 SubAgent，未运行攻击 PoC、生产请求或真实供应商联调。报告没有随附代理身份、命令、提交或 receipt，因此代理过程本身不能独立复核。前述文档复核时未执行测试。本轮本地修复已执行 PHPUnit 定向回归、Composer audit 与独立 SubAgent Review；当前实施与验证记录以[长期计划](docs/internal/execution-plans/active/security-audit-remediation-2026-11-17.md#2026-11-22-报告的当前修复批次)为准。下述源码证据保留为修复前报告，不代表当前工作树仍完全保持原缺陷。

## 1. 分级与状态

| 编号  | 等级    | 状态                         | 根因                               | 影响范围                                                  |
| ----- | ------- | ---------------------------- | ---------------------------------- | --------------------------------------------------------- |
| S1-01 | S1 高危 | 本地修复，关闭门禁未完成     | legacy 签名只覆盖身份字段          | ZJMF 工单、主机同步和凭据字段可被保留签名篡改             |
| S1-02 | S1 高危 | 本地修复，关闭门禁未完成     | AI 确认没有原子 claim              | 续费、重装、重置密码和电源操作可并发重复执行              |
| S2-01 | S2 中危 | 本地修复，关闭门禁未完成     | OTP `get` 与 `forget` 分离         | 同一验证码可能被并发消费多次                              |
| S2-02 | S2 中危 | 本地修复，关闭门禁未完成     | 验证码登录未与改密共用用户锁       | 密码重置吊销后可能重新签发 client token                   |
| S2-03 | S2 中危 | 本地修复，关闭门禁未完成     | 支付宝允许缺失或未知 `sign_type`   | 验签算法可降级，Base64 解析也不严格                       |
| S2-04 | S2 中危 | 本地修复，部署边界待验收     | stateful API 全局豁免 CSRF         | 需由实际路由、Cookie、CORS 和浏览器证据确认跨站写请求风险 |
| S2-05 | S2 中危 | 本地迁移，关闭门禁未完成     | bearer token 放在 JS 可读 Cookie   | XSS 或同级站点失陷可窃取登录态                            |
| S2-06 | S2 中危 | 本地接入策略，网络验收未完成 | 插件出站请求未统一执行 SSRF 策略   | URL 可指向私网、环回、元数据地址或恶意跳转目标            |
| S2-07 | S2 中危 | 本地修复，关闭门禁未完成     | v2 上传路由缺少上传安全 middleware | 有效上游 JWT 可绕过开关、IP 白名单和专用限流持续写入附件  |
| S2-08 | S2 中危 | 本地修复，关闭门禁未完成     | 插件市场索引的 `signature` 未验证  | 索引发布者身份不受证明，恶意条目可进入安装流程            |
| S2-09 | S2 中危 | 本地修复，关闭门禁未完成     | PECL Redis 未锁版本和摘要          | 构建时可能静默引入未审计扩展                              |
| S2-10 | S2 中危 | 本地修复，关闭门禁未完成     | Composer 镜像和归档摘要不可审计    | 镜像替换时版本标识仍可能保持不变                          |

## 2. S1 高危问题

### S1-01 · ZJMF legacy 回调可篡改业务字段

- **源码证据**：`backend/app/Services/ZjmfUpstream/ZjmfSyncSignature.php:100-133` 的 `signLegacy()` 和 `verifyLegacy()` 只覆盖 `id`、`token`、`rand_str`。`backend/app/Http/Middleware/VerifyTicketUpstreamCallbackSignature.php:52-118` 在兼容开关开启且来源命中白名单后继续处理业务载荷。Host 入口在 `backend/app/Services/ZjmfUpstream/HostSyncPushReceiver.php:171-220,279-305` 写入主机字段，工单回复入口在 `backend/app/Services/Ticket/TicketUpstreamCallbackService.php:33-60,107-170` 写入回复字段。
- **成立条件**：`ZJMF_ALLOW_INBOUND_LEGACY_SYNC_SIGNATURES=true`，请求来源命中白名单，并且攻击者能够重放或取得一份合法 legacy 请求。
- **影响**：签名不保护完整业务载荷。主机入口的域名、账号、密码、端口、IP 和状态字段，以及工单入口的回复内容和附件引用存在被篡改的可能，具体写入路径仍需按两个入口逐项回归确认。
- **根因**：兼容协议的信封签名没有绑定完整 canonical payload，也没有时间戳、nonce 和重放记录。
- **修复验收**：生产关闭入站 legacy。兼容期使用完整业务载荷 HMAC、明确时间戳、nonce、事件键和原子重放记录。相同合法签名修改 `content`、`domain`、`password` 或 `status` 必须拒绝。同 payload 重试只能返回既有结果，业务失败后不能留下不可恢复的 nonce 占用。

### S1-02 · AI 确认动作存在并发重复执行

- **源码证据**：`backend/plugins/addons/ai_assistant/src/Services/AiToolExecutor.php:93-121` 的 confirm 先检查 pending 和确认凭证，`131-148` 的状态检查不改变数据库状态，随后进入 `runAndRecord()`。`185-205` 执行 `tool->run()` 后写入 confirmed 或 failed，当前没有 `pending → processing` 的原子状态抢占。现有 invocation schema 只有 `pending/confirmed/rejected/failed/done`，幂等键尚未承担原子 claim。
- **成立条件**：同一确认令牌在工具执行窗口内被两个请求同时提交。
- **影响**：续费、重装、密码重置和电源控制等高风险动作可能重复执行。数据库幂等字段不能替代外部副作用执行前的 claim。
- **根因**：确认状态检查与工具执行不在原子 claim 之后，执行中也没有租约、调用幂等键或未知结果处置。
- **修复验收**：只有成功执行原子 `pending → processing` 的请求才能运行工具。claim 失败不得执行。工具携带唯一 invocation idempotency key。进程崩溃或外部成功而数据库写入失败时进入 `unknown` 并由对账或人工处理，不自动重复不可幂等动作。双请求并发测试必须只有一次工具调用成功。

## 3. S2 中危问题

### S2-01 · OTP 验证码消费不是原子操作

`backend/app/Services/Auth/VerificationCodeService.php:25-68` 使用 Redis `get` 后再 `forget`。应使用 Redis Lua 原子比较并删除，错误验证码不得消费合法验证码，Redis 故障应 fail-closed。测试覆盖双请求、错误码、过期码、重试次数和 Redis 故障。

### S2-02 · 密码重置与验证码登录存在令牌吊销竞态

`backend/app/Services/Auth/AuthService.php:206-225` 的验证码登录签发 token 前未锁用户，`446-455` 的重置流程锁用户、改密并删除旧 token。两条路径必须使用同一用户行锁，并明确登录验证码的失效或版本化策略。并发测试要求重置完成后的旧 token 不可恢复，登录副作用与事务边界一致。

### S2-03 · 支付宝回调允许算法降级

`backend/plugins/gateways/ali_pay/lib/AlipayClient.php:367-395` 对缺失 `sign_type` 默认 RSA2，未知值统一走 SHA1，且 `base64_decode` 未启用严格模式。只接受明确的 RSA2，严格解码并匹配服务端配置。覆盖缺失、未知、错误 Base64、重放、重复键和商户绑定。

### S2-04 · Stateful Sanctum API 的 CSRF 例外边界待运行时确认

`backend/bootstrap/app.php:122-128` 将 `api/*` 加入 `ValidateCsrfToken` 的全局 except。与此同时 Sanctum stateful middleware 会在 stateful 请求内加入配置的 CSRF middleware，并设置安全 Cookie 属性。因此当前源码不能单独证明 stateful API 一律无 CSRF，也不能只以 `SESSION_SAME_SITE=None` 作为成立条件。只有在实际路由栈、`SANCTUM_STATEFUL_DOMAINS`、Cookie domain、Origin/Referer、CORS credentials 与浏览器跨站或同站跨源请求共同证明 Cookie 会被发送且没有 CSRF token 时，才把本条标为 confirmed。验收应分别覆盖 bearer、stateful cookie、同站兄弟域和真正跨站请求。

### S2-05 · Bearer token 存储在 JavaScript 可读 Cookie

`shared/runtime/session.ts:46-65` 通过 `document.cookie` 读写 `client_token`，且共享域配置可能覆盖同级站点。短期收紧为 host-only、严格 CSP 和同源隔离，长期迁移到 HttpOnly BFF 会话。迁移测试覆盖旧会话、登出、跨子域和 XSS 防护边界。

### S2-06 · 插件配置缺少统一出站 SSRF 策略

`backend/app/Http/Requests/Admin/V2/IntegrationPlugin/UpdateIntegrationPluginConfigRequest.php:10-24` 只检查 `config` 为数组。`backend/app/Services/Integrations/Plugins/PluginConfigRepository.php:189-263` 主要做 schema 和必填校验。统一的 `OutboundEndpointPolicy` 没有覆盖 `backend/plugins/addons/auto_refund/src/Services/AutoRefundApiClient.php:115-130` 等直接使用配置 URL 的客户端。

策略必须在每次实际请求前执行，完整解析 A/AAAA，拒绝私网、环回、保留和云元数据地址，固定已验证连接 IP，禁用代理和自动重定向，并允许插件进一步收窄公网 allowlist。先建立所有出站客户端和调用点清单，再逐项证明已接入策略。测试覆盖混合解析、DNS rebinding、代理、重定向和 secret 不出网。

### S2-07 · v2 ZJMF 上传路由缺少附件安全 middleware

`backend/routes/v2-zjmf-upstream.php:103-110` 的 `/upload_image` 只有 JWT 和通用限流。`backend/routes/web.php:52-54` 的安全上传入口还包含 `verify.ticket.upstream.upload` 和专用上传限流。补齐开关、JWT/IP 约束、专用限流、MIME/大小/私有存储和归属检查，并确认 middleware 能正确识别 v2 JWT，不机械复用只认 legacy token 的逻辑。

### S2-08 · 插件市场索引没有签名验证

`backend/app/Services/Integrations/Plugins/PluginMarketService.php:42-70,471-507` 保留 `signature` 字段但未验证。归档 SHA-256 校验只能证明下载内容摘要，不能证明索引发布者。固定索引提交或采用有固定信任根的 Ed25519/minisign，签名覆盖规范化条目和归档摘要，缺签、未知 key 或摘要不匹配必须拒绝安装。

### S2-09 · 生产镜像中的 Redis PECL 扩展未锁版本

`deploy/docker/backend/Dockerfile:80-82` 使用 `pecl install redis`。应锁定扩展版本和 SHA-256，生成 SBOM，并在 CI 验证重复构建的依赖集合和摘要一致。保留旧包作为可回滚产物。

### S2-10 · Composer 使用第三方镜像且归档摘要为空

`backend/composer.json:75-87` 使用腾讯镜像，`backend/composer.lock:8-15` 的 `brick/math` 等归档存在空 `shasum`。应改用可审计的官方源或可信内部代理，锁定来源、保留可验证归档摘要并生成 SBOM。不能假设所有包都能直接补摘要，无法证明来源的包必须进入阻断清单。

## 4. 中低危与治理问题

- **G-01 插件市场 slug 路径穿越**：`PluginMarketService.php:90-152,444-455` 直接拼接 slug，缺少 `[a-z0-9_]+` 约束和删除前 realpath 根校验。应先验证 slug，再确认目标目录位于插件根目录内。
- **G-02 支付回调锁序可能死锁**：当前回调 `Payment → Invoice` 的证据存在，取消和人工处理路径仍需逐条核对。统一锁序并只对纯数据库幂等阶段做死锁重试，不能重试已经发出的非幂等上游请求。
- **G-03 代登录凭证错误 UA 会被消费**：当前代码已经先 `Cache::pull()` 再校验 UA，旧报告所述“先校验再消费”状态不适用。残余问题是错误 UA 会消耗合法凭证，需改为保存 UA hash 后原子 compare-and-delete。
- **G-04 登录验证码接口存在账号枚举**：`backend/app/Http/Controllers/Client/V2/AuthController.php:526-531,615-620` 对手机号和邮箱返回不同的未注册提示。统一响应、时序和审计记录，保留现有限流和验证码策略。
- **G-05 通用支付入口商户号校验可省略**：`backend/app/Services/Finance/PaymentService.php:1616-1624` 只在 payload 携带商户号时校验。通用入口应按网关合同强制校验，支付宝专用入口已有更严格约束。
- **G-06 main 分支缺少保护规则**：报告记录 GitHub 返回 `protected=false`、status checks enforcement 为 off。按实际 API 回读启用 PR、必需 CI、至少一名审查者、禁止 force push，并保护发布 tag。
- **G-07 SVG 出站资源类型边界过宽**：console asset 白名单按 `image/` 前缀放行 `image/svg+xml`。仅允许 JPEG、PNG、WEBP，或将 SVG 强制作为附件下载。

## 5. 复核结论与待验收门禁

独立复核已定位 S1-01、S1-02、S2-01、S2-02、S2-03、S2-07 及 G-01、G-03、G-04、G-05、G-07 的源码缺口。S2-04 仍是依赖运行配置和浏览器行为的条件性风险。S2-05、S2-06 需要补齐调用面和部署证据。S2-08、S2-09、S2-10 当前主要是供应链和构建门禁缺口，不能单凭静态配置证明生产可利用性。G-02 仍待逐路径核对，G-06 需以 GitHub API 回读结果为准。代登录问题已变化为可用性缺陷。

每条修复必须同时通过源码审查、定向回归、独立 SubAgent 复核、CI 和适用的 staging/生产门禁。单元测试、HTTP 200、配置意图或归档摘要不能单独关闭问题。本轮本地实现、定向测试与独立 Review 已开展，具体结果见长期计划；CI、staging 和生产关闭门禁尚未完成。

## 关联文档

- [根除计划](Plan.md)
- [安全策略](SECURITY.md)
- [安全审计策略](codex-security-strategy.md)
- [文档记录系统](docs/README.md)
