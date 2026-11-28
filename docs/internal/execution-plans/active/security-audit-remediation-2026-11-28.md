---
status: active
updated: 2026-11-28
owner: security-remediation
---

# 2026-11-28 安全审计与缺陷修复执行计划

本计划记录 TuraIDC 2026-11-28 全栈安全审计与高优缺陷整改批次（P0 / P1 / P2 及低危加固）的实施范围、并行分工、回滚边界与验证门禁。所有修复以仓库运行代码、MySQL 5.7/8.x 兼容基线及自动化回归测试为准，不记录武器化利用载荷、凭据或生产数据。

## 1. 目标、分工与修改边界

本轮由 5 个工程实施角色并行修复、2 个只读验证角色独立复核并执行完整验证矩阵，文档角色维护本执行计划与文档校验：

| 角色              | 负责域与文件边界                                                                             | 核心编号                                                                                                                                                                           |
| ----------------- | -------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `fix-finance`     | 财务、支付、订单、优惠券、退款、续费与 `auto_refund` / `demo_pay` / `zjmf_finance`           | `SEC-C1`、`SEC-C2`、`SEC-C3`、`SEC-H7`、`SEC-H8`、`BUG-H4`、`BUG-H5`、`BUG-H6`（支付侧）、`SEC-M4`、`SEC-M6`、`BUG-M3`、低危加固                                                   |
| `fix-auth`        | 浏览器会话、认证、RBAC、ZJMF 上游开通/停机/推送、实名认证、Open API 与路由中间件             | `BUG-H1`（后端）、`SEC-H1`、`SEC-H3`（上游侧）、`SEC-H5`（上游侧）、`BUG-H2`、`SEC-M1`~`M3`、`SEC-M14`、`SEC-M15`、`BUG-M6`、低危加固                                              |
| `fix-console`     | 实例控制台、生命周期自动化、开通/升级/流量包履约、日志归档设置、SEO 渲染与上游同步命令       | `SEC-C4`、`BUG-C1`、`SEC-H2`、`SEC-H3`（同步侧）、`SEC-H4`、`SEC-H5`（开通侧）、`SEC-H6`、`BUG-H3`、`BUG-H6`（履约侧）、`SEC-M5`、`SEC-M7`、`SEC-M8`、`BUG-M1`、`BUG-M2`、`BUG-M5` |
| `fix-plugins`     | AI 助手、9 个出站插件客户端、插件运行时/安装器、邮件重试、`zjmf_bridge` 与 `deploy/docker/*` | `SEC-H9`、`SEC-H10`、`SEC-H11`、`BUG-H7`（后端）、`BUG-H8`、`SEC-M11`~`M13`、`SEC-M16`、`BUG-M4`、低危加固                                                                         |
| `fix-frontend`    | `shared/`、`frontend-user-v4-console/`、`frontend-user-v3-www/`、`frontend-admin-v3/`        | `BUG-H1`（前端）、`BUG-H7`（前端）、`SEC-H12`、`SEC-M9`、`SEC-M10`、`BUG-M7`~`M9`、低危加固                                                                                        |
| `verify-backend`  | 只读复核 4 个后端批次 diff、静态安全项与全量 `php artisan test`                              | 全量后端 P0/P1/P2 与低危验收                                                                                                                                                       |
| `verify-frontend` | 只读复核 `shared/` 及三端 diff，执行 `typecheck:shared`、`test:shared` 与三端生产构建        | 全量前端与共享运行时验收                                                                                                                                                           |

硬性边界：

- 数据库只增不删表、列或索引，所有 SQL 同时兼容 MySQL 5.7.44 与 8.x（禁用窗口函数、CTE，注意 JSON 提取与隐式时间戳行为）。
- 支付与账务记录只流转状态，不物理删除；第三方外呼不放进数据库长事务内。
- 前端严格隔离框架（`frontend-admin-v3` 与 `frontend-user-v4-console` 仅使用 TDesign，`frontend-user-v3-www` 仅使用 Element Plus），不新增违规说明卡片或指标卡片。
- 本轮仅交付本地代码修复与隔离自动化验证，不含生产配置变更、数据订正或真实外部渠道操作。

## 2. P0（严重 / Critical）修复批次

P0 涉及资金双倍入账、退款未收口实例、跨租户 IDOR、生命周期任务中断以及浏览器会话锁定，作为最高优先级关闭：

| 编号     | 责任角色                   | 问题摘要                                                                                                                                   | 修复要点                                                                                                                                                                                                                                                                                            |
| -------- | -------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `SEC-C1` | `fix-finance`              | `PaymentService` 回调与查单缺少 `PaymentStatus::REFUNDED` 终态门禁，且超时判断早于状态校验，存在重复入账风险                               | 回调/查单/充值落账入口锁内外均拦截 `REFUNDED`（及适用场景 `CANCELLED`）；超时检查前优先拒绝 `REFUNDED`/`PARTIALLY_REFUNDED` 账单；`creditCapturedPaymentToBalance()` 拒绝已退款或已有退款记录的支付单                                                                                               |
| `SEC-C2` | `fix-finance`              | `PaymentService` 组合支付分两事务存在锁窗口，`restoreReservedMixBalance()` 缺少已支付终态守卫                                              | 统一余额、组合支付与账单取消锁键为 `lock:pay:invoice:{$invoice->id}`；余额预留与混合 `PENDING` 支付单创建合并至单事务（网关预创建外呼留事务外）；`restoreReservedMixBalance()` 锁内拒绝 `PAID`/`REFUNDED`/`PARTIALLY_REFUNDED`                                                                      |
| `SEC-C3` | `fix-finance`              | `auto_refund` 在 `refund_type=auto` 直接结算余额而未停机/终止实例，且 `submit()` 首次退款校验存在并发竞态                                  | `settleImmediately()` 退余额前先完成本地及上游终止（失败或不支持则转 `STATUS_PENDING_REVIEW` 交人工审核）；`submit()` 以 `lock:auto_refund:user:{$userId}` 串行化首次退款判定与建单                                                                                                                 |
| `SEC-C4` | `fix-console`              | `ServiceSnapshotService` 与 `LegacyCloudOperations` 快照删除/恢复及按 `disk_id` 创建缺少实例归属校验                                       | 删除与恢复前拉取当前 `$hostId` 快照列表校验归属；按 `$diskId > 0` 创建快照前在服务层与底层操作层均校验磁盘归属当前实例                                                                                                                                                                              |
| `BUG-C1` | `fix-console`              | `ServiceLifecycleAutomationService::sendSuspendNotifications()` `$count` 未初始化，0 通知时抛出 `TypeError` 阻断 `cancelExpiredServices()` | 在 `chunkById` 前初始化 `$count = 0`，确保 0 通知场景正常返回 `0` 且不中断后续过期注销流程                                                                                                                                                                                                          |
| `BUG-H1` | `fix-auth`、`fix-frontend` | S2-05 HttpOnly 会话过期/撤销后引发登录锁定：陈旧 Cookie 导致 HTTP 419，前端陈旧 `lastActiveKey` 持续判定超时                               | 后端 `BrowserSessionController::show()` 清理无效会话 Cookie，`BrowserSessionTransport` 不因陈旧 Cookie 在匿名认证入口报 419 并在 401 时清理 Cookie，`BrowserSessionService` 按 PAT `expires_at` 封顶 TTL；前端 `shared/runtime/session.ts` 未登录时清理 `lastActiveKey` 并改用 `isSessionExpired()` |

## 3. P1（高危 / High）修复批次

### 3.1 安全高危（SEC-H1 ~ SEC-H12）

| 编号      | 责任角色                  | 问题摘要                                                                           | 修复要点                                                                                                                                                                                    |
| --------- | ------------------------- | ---------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `SEC-H1`  | `fix-auth`                | `AdminStaffService` 管理员 RBAC 权限提升与角色变更未失效旧会话                     | `ensureAssignableRole()` 强制目标角色权限为操作者子集；禁止非超管修改/停用权限非子集的成员及超管；禁用或变更 `role_id` 时立即吊销旧 Token                                                   |
| `SEC-H2`  | `fix-console`             | `ServiceSecurityGroupService` 允许租户修改/删除共享默认安全组及其规则              | 删除安全组与增删规则统一使用 `assertSecurityGroupBoundToCurrentHost()` 替代可见性校验                                                                                                       |
| `SEC-H3`  | `fix-console`、`fix-auth` | 远端同步与下游接口双路径自助解停绕过                                               | `ServiceDetailService::syncServiceFromRemote()` 在本地带停机原因时保留 `SUSPENDED`；记录 `provision_data['suspended_origin']`，`UpstreamProvisionService::unsuspend()` 仅放行下游发起的停机 |
| `SEC-H4`  | `fix-console`             | 5 个控制台变更服务缺少 `canExecuteConsoleActions` 状态准入校验                     | 快照、ISO、NAT、安全组、控制区 5 个服务的所有变更方法统一接入 `canExecuteConsoleActions($service)`                                                                                          |
| `SEC-H5`  | `fix-auth`、`fix-console` | `UpstreamProvisionService::create()` 及开通流程允许 `UNPAID`/`OVERDUE` 触发开通    | `UpstreamProvisionService::create()` 改为白名单强制关联账单 `InvoiceStatus::PAID`（及订单 `OrderStatus::PAID`）；`ProvisionService` 补齐已付断言                                            |
| `SEC-H6`  | `fix-console`             | `SettingService`/`LogArchiveService` 允许数据库设置覆盖归档二进制与凭据文件路径    | 禁止 Web/DB 写入 `pt_archiver_binary` 与 `pt_archiver_defaults_file`；`LogArchiveService::resolveSettings()` 仅读服务端配置并校验白名单路径                                                 |
| `SEC-H7`  | `fix-finance`             | 本地 `select` 配置项计价与上游开通解析器对隐藏项/非法值处理不一致                  | `HandlesOrderCalculation` 对非隐藏子项执行严格白名单匹配（不匹配抛 42200）；`ProductConfigOptionPresenter` 与 `ZjmfProvisionService` 拒绝隐藏项与任意数值透传                               |
| `SEC-H8`  | `fix-finance`             | `UserService::refundInvoice()` 跳过返佣回扣，`refundOrder()` 校验与冲正存在 TOCTOU | `refundInvoice()` 补齐推广返佣可退校验与冲正；锁内原子校验/冲正 `ReferralReward`；`ReferralService::createWithdrawal()` 将待审唯一性检查移入账户行锁事务内                                  |
| `SEC-H9`  | `fix-plugins`             | AI `TalksToGateway` 与 9 个可配置插件客户端绕过 `OutboundEndpointPolicy`           | `UpdateAiSettingsRequest` 校验 `base_url` 合法性；`TalksToGateway`（含 SSE）及 9 个插件客户端统一接入 `OutboundEndpointPolicy::httpOptions()` 并禁重定向/代理、固定公网 IP                  |
| `SEC-H10` | `fix-plugins`             | `AiToolExecutor` 绕过 `enabled_tools` 白名单且确认阶段未重验实时策略               | `dispatch()` 与 `confirm()` 均校验 `config->enabledTools()`；确认时重验全局/渠道开关、会话未删除及有效 `permission_mode`                                                                    |
| `SEC-H11` | `fix-plugins`             | `ResetServicePasswordTool` 明文密码落库并暴露给 `ai.view`，风险级别偏低            | 风险级别提升为 `RISK_DANGEROUS`；待确认期加密、落库与完成后立即脱敏清理明文密码；`AiAdminController::showConversation()` 输出经 `SensitiveDataSanitizer::sanitize()` 净化                   |
| `SEC-H12` | `fix-frontend`            | `checkout-resume` 页面由 URL `checkout_payload` GET 触发自动建单                   | 来源于 `route.query.checkout_payload` 时禁止挂载自动提交，改为展示确认摘要并要求用户显式点击提交；同时补齐 `retrying` 加载状态切换                                                          |

### 3.2 高优缺陷（BUG-H2 ~ BUG-H8）

| 编号     | 责任角色                      | 问题摘要                                                                           | 修复要点                                                                                                                             |
| -------- | ----------------------------- | ---------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------ |
| `BUG-H2` | `fix-auth`                    | `Client/V2/AuthController` 绑定手机/邮箱发码在公开路由读取默认 `web` guard 恒为空  | `sendPhoneCode()`、`sendEmailCode()` 与 `resolveCodeOwnerId()` 统一改用经状态与软删校验的 `$request->user('sanctum')`                |
| `BUG-H3` | `fix-console`                 | 流量包、升级与 REST 购物车开通存在 3 处并发竞态                                    | 流量包补订单级锁与锁内刷新；升级锁内首行刷新 `$order`；REST 购物车锁内刷新 `$order`/`$service` 并复验幂等再清车开通                  |
| `BUG-H4` | `fix-finance`                 | `payOrderByBalance()` 记录 `source_id=order.id` 与同用户其他 `invoice.id` 流水碰撞 | 写入统一改记 `invoice.id`；`FinanceDocumentService` 与 `PaymentService` 查旧 `order_id` 回退时避开与同用户独立账单 ID 冲突           |
| `BUG-H5` | `fix-finance`                 | `ServiceRenewService` 先判定覆盖自动退款再检查本单是否已履约，且缺少服务级锁       | 先检查当前账单已履约态再检查更新续费单；成功事务内清 `fulfillment_pending = false`；加 `lock:renew:service:{$serviceId}` 与行锁      |
| `BUG-H6` | `fix-console`、`fix-finance`  | 升级与流量包履约异常被静默吞掉并清除 `fulfillment_pending`                         | 履约失败分支落库错误与 `PROCESSING` 后重抛受控异常；`PaymentService::provisionPaidOrder()` 复核订单确为 `COMPLETED` 才返回成功并通知 |
| `BUG-H7` | `fix-plugins`、`fix-frontend` | `QuotePriceTool` 缺少 `quote_token`；前端流式中断 `AbortError` 误触发回退重发      | `QuotePriceTool::run()` 补回 `quote_token`；前端吞并用户中止 `AbortError`、4xx 不回退非流式，且首次对话回退沿用已存 `conversationId` |
| `BUG-H8` | `fix-plugins`                 | `PluginRuntimeRegistry` 吞掉 `MailDeliveryException`；无效收件人触发健康 SMTP 冷却 | `executePlugin()` 原样重抛 `MailDeliveryException`；`MultiSmtpRoundRobinService` 循环前规范化收件人，不可重试异常直接抛出不冷却账号  |

## 4. P2（中危与低危加固）修复批次

### 4.1 中危安全项（SEC-M1 ~ SEC-M16）

| 编号      | 责任角色       | 修复内容                                                                                                                                                                |
| --------- | -------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `SEC-M1`  | `fix-auth`     | `/verification/init` 与 `/verification/restart` 增加 `throttle:5,1`；`VerificationService::initVerification()` 加锁前置校验免费次数/余额并先扣减/预留再外呼（失败补偿） |
| `SEC-M2`  | `fix-auth`     | `AuthService::adminLogin()` 与管理员改密/重置密码在事务内 `AdminUser::lockForUpdate()` 串行化                                                                           |
| `SEC-M3`  | `fix-auth`     | `AdminRoleService::update()` / `delete()` 校验目标角色既有权限均为操作者可授予子集                                                                                      |
| `SEC-M4`  | `fix-finance`  | `AutoRefundService::cancel()` / `settle()` 加申请单级锁与行锁事务，禁止 `cancel()` 覆盖已结算状态                                                                       |
| `SEC-M5`  | `fix-console`  | `ServiceUpgradeService::createInvoiceForUser()` 强制校验 `amount_total` 存在且为合法数值                                                                                |
| `SEC-M6`  | `fix-finance`  | 优惠券限领/首单校验锁 `User` 行；`reserveOwnedCouponForInvoice()` 纳入 `OVERDUE` 账单；发放不重置已使用券为 `OWNED`                                                     |
| `SEC-M7`  | `fix-console`  | `ServiceNatService::deleteNatForwardingForUser()` 校验目标规则 ID 归属当前实例 `$natContext['list']`                                                                    |
| `SEC-M8`  | `fix-console`  | `SeoRenderService::renderHead()` 转义 `$logoUrl` / `$canonical` 并校协议；修正详情类型判定与 JSON-LD 过滤缺陷                                                           |
| `SEC-M9`  | `fix-frontend` | `shared/` 导出 `sanitizeHttpUrl` / `resolveSafeInternalPath` 覆盖三端外链与跳转；加固 `htmlSanitizer.js`、商品 `v-html`、AI Markdown 链接校验与 VNC 窗口凭据隔离        |
| `SEC-M10` | `fix-frontend` | `v4-console` `login-as.vue` 改用受信任管理端 Origin 白名单校验 `openerOrigin`，不再信任任意 `document.referrer`                                                         |
| `SEC-M11` | `fix-plugins`  | AI 网关出站前在 `redact_pii` 开启时脱敏用户输入、历史消息与 `systemPrompt()` 邮箱（保留库内审计原文）                                                                   |
| `SEC-M12` | `fix-plugins`  | `PluginConfigRepository`、`PluginLifecycleRunner`（兼支持 `plugin.json`）与 `PluginInstaller` 调度声明统一做插件目录 containment 校验                                   |
| `SEC-M13` | `fix-plugins`  | `zjmf_bridge` 强制执行 `write_enabled`（关闭时不签写 scope 并拒绝写端点）；`POST /zjmf_api_login` 补 `throttle:30,1`                                                    |
| `SEC-M14` | `fix-auth`     | 禁止客户端重新启用被管理员禁用的 API Key，且启用前复核审批状态与 Open API 总开关                                                                                        |
| `SEC-M15` | `fix-auth`     | `PushController`/`PushService::ticketReplySync()` 按当前用户 `user_id` 限定绑定并拒绝旧版 identity-only MD5                                                             |
| `SEC-M16` | `fix-plugins`  | `CorptchaCaptchaService::verify()` 始终采用服务端配置的 `purpose`，不信任客户端传参                                                                                     |

### 4.2 中危缺陷项（BUG-M1 ~ BUG-M9）

| 编号     | 责任角色       | 修复内容                                                                                                          |
| -------- | -------------- | ----------------------------------------------------------------------------------------------------------------- |
| `BUG-M1` | `fix-console`  | `AutoRenewService` 将 `AutomationLog::recordOnce()` 移入锁内或抢锁失败/未扣费提前返回时清理记录                   |
| `BUG-M2` | `fix-console`  | `BillingAutomationService::recoverStuckFulfillments()` 修正 MySQL 5.7/8.x 下 JSON `false` 的 SQL 排除条件         |
| `BUG-M3` | `fix-finance`  | `OrderService::markUnpaidManually()` 存在真实余额扣款流水时拒绝直接清零 `paid_amount`                             |
| `BUG-M4` | `fix-plugins`  | `AiQuotaService::record()` 与 `AiConversationService::recordUsage()` 改为原子插入/递增并防日额度并发冲突          |
| `BUG-M5` | `fix-console`  | `SyncUpstreamsCommand::decryptDesKey()` 改由标准输入传递二进制密文给 `openssl`，消除截断与换行剥离缺陷            |
| `BUG-M6` | `fix-auth`     | `UpstreamApiController::enable()` 补齐与 `UpdateUpstreamApiPolicyRequest` 一致的 `ip_allowlist`/`expires_at` 校验 |
| `BUG-M7` | `fix-frontend` | `v4-console` `request.ts` 401/40100 拦截器排除登录接口跳转并透传服务端错误消息                                    |
| `BUG-M8` | `fix-frontend` | `v4-console` `useGeeTestCaptcha.ts` 失败/超时重置脚本 Promise 并移除失败脚本节点                                  |
| `BUG-M9` | `fix-frontend` | `admin-v3` `TrafficPackages.vue` 卸载时停止轮询/计时器，并按启动时捕获的 `group.id` 写回结果                      |

### 4.3 低危加固项

- **支付网关（`fix-finance`）**：`DemoPayService::matchesMerchantId()` 拒绝空值商户号并采用 `hash_equals()` 比对。
- **认证与运维路由（`fix-auth`）**：`updateAlipayAccount()` 对非 bcrypt 旧密码哈希返回 42200 而非 500；`DcimController`/`DcimService::refreshAllPowerStatus()` 去重并限制单次最多 50 个 ID；`/health` 与 `/ready` 排除浏览器会话中间件。
- **容器与安全响应头（`fix-plugins`）**：Docker 前端 Nginx 补齐 CSP、`X-Frame-Options: SAMEORIGIN`、`X-Content-Type-Options: nosniff`；后端 Nginx 为 `/media/` 与 `/uploads/` 补齐 `nosniff`；`deploy/docker/backend/entrypoint.sh` 转义 `.env` 特殊字符并校验 `$DB_DATABASE` 仅含 `^[a-zA-Z0-9_]+$`。
- **前端细节加固（`fix-frontend`）**：`v4-console` `dashboard` 外链补 `rel="noopener noreferrer"`；`login-as.vue` 修正重试按钮引导；`useConsoleVnc.ts` `'window'` 模式仅向目标窗口写凭据。

## 5. 风险与回滚预案

1. **数据库与只增迁移约束**：若 `SEC-M14` 等项引入新增迁移，仅允许新增列/索引并兼容 MySQL 5.7.44 与 8.x；代码回滚时保留结构，绝不通过删表、删列或删索引回滚。
2. **会话与认证兼容（`BUG-H1`、`SEC-H1`、`SEC-M2`）**：浏览器会话 Cookie 清理与 `shared/runtime/session.ts` 需前后端配套发布；管理员角色变更/禁用即时吊销 Token 不可逆，回滚后需重新登录。
3. **自动退款与履约状态机（`SEC-C3`、`BUG-H5`、`BUG-H6`）**：若上游终止失败导致自助退款转入 `STATUS_PENDING_REVIEW`，或升级/流量包履约失败保留 `fulfillment_pending`，均属保守降级而非资金流失；回滚前须核对处于待人工审核或待恢复状态的单据，避免重复退款或重复开通。
4. **出站策略与 AI 白名单（`SEC-H9`、`SEC-H10`、`SEC-M13`）**：若既有自托管站点将上游、AI 网关或插件目标指向私网地址，升级后将被 `OutboundEndpointPolicy` 拒绝；回滚或例外放行不得关闭全局防线，须按既有出站策略单独评审配置。
5. **应急回滚方式**：本次所有改动落在独立任务分支并通过同仓 PR 合并；出现线上回归时，按受影响模块整批 `git revert` 对应合并提交并重新执行前后端构建、缓存刷新（`php artisan optimize:clear`、`config:cache`、`route:cache`）与健康检查，不撤销基础安全校验（如支付终态门禁、RBAC 子集校验与 SSRF 防护）。

## 6. 验证矩阵

每批改动须按职责完成定向回归，再由验证角色串行跑通全量验证门禁：

| 验证范围             | 执行命令                                                                                           | 责任角色                          |
| -------------------- | -------------------------------------------------------------------------------------------------- | --------------------------------- |
| 文档与计划索引       | `pnpm run docs:check`                                                                              | `plan-docs`                       |
| 后端定向安全回归     | `cd backend && php artisan test tests/Feature/Security/<Batch>AuditRemediationTest.php` + `php -l` | 4 个后端实施角色                  |
| Docker 入口脚本语法  | `bash -n deploy/docker/backend/entrypoint.sh`                                                      | `fix-plugins`                     |
| 后端全量回归与安全查 | `cd backend && php artisan test` + 对照 `docs/develop/security.md` 第 8 节静态核查                 | `verify-backend`                  |
| 共享层类型与单测     | `pnpm run typecheck:shared && pnpm run test:shared`                                                | `fix-frontend`、`verify-frontend` |
| 三端生产构建         | `frontend-admin-v3`、`frontend-user-v3-www`、`frontend-user-v4-console` 分别执行 `pnpm run build`  | `verify-frontend`                 |

### 6.1 本地实测验证结果

截至 2026-11-28，5 个工程批次实现与 2 个只读验证角色复核已全部完成，实际观测结果如下：

1. **后端复核、静态自检与回归（`verify-backend`）**
   - 逐批核验全部 P0/P1/P2 及低危加固项均已落地；首轮全量回归检出的 8 处代码/夹具回归（`PaymentService` `$paymentId` 捕获、`AutoRefundService::cancel` 异常落库回滚、`queryGatewayPaymentStatus`/`queryAlipayStatus` 终态字段、`ServiceRenewInvoiceOnlyIdempotencyTest`、`AdminRbacPrivilegeEscalationTest`、`ProvisionService` 匿名 `Order` 兼容、`ServiceConsoleAreaService::proxyModuleAction` 短路、`V2ClientRenewAgentDiscountTest`，以及 `AiQuotaService`/`AiConversationService` 7 处 `DB::raw(...)` 改为参数化 `increment`/`decrement`/`incrementEach`）均已修复并复核通过。
   - `docs/develop/security.md` 第 8 节静态核查通过：`hash_hmac` 均有空密钥守卫、签名比对无不安全 `==`/`===`、`backend/plugins/` 无新增原始 SQL、无新增危险函数（`SyncUpstreamsCommand` 已移除 `@exec` 改用 `Process::input()`）、无删表/删列/删索引迁移、无调试语句残留；`bash -n deploy/docker/backend/entrypoint.sh` 通过。
   - 回归执行环境：宿主机 `/usr/local/bin/php` 为 PHP 7.4 包装器且缺少 `.env` `APP_KEY`，使用 `/usr/bin/php`（PHP 8.4.28）按 `phpunit.xml.dist` 运行 `vendor/bin/phpunit`，全量覆盖 2,889 项用例：
     - `Unit` 套件：`748 tests, 8,342,695 assertions, 2 skipped`（0 failures / 0 errors）。
     - `Plugins` + `Feature`（2,141 tests）：全量检出 8 处回归并闭环；终轮复跑全部 13 组已修复与新建安全回归套件（`OriginalRefundReconciliationTest`、`ClientAutoRefundTest`、`EpayGatewayPluginTest`、`ServiceRenewInvoiceOnlyIdempotencyTest`、`ProvisionServiceHostnameTest`、`ClientServiceConsoleAreaDependencyAccessTest`、`V2ClientRenewAgentDiscountTest`、`AdminRbacPrivilegeEscalationTest`、`AiAssistantTest` 及 4 份 `tests/Feature/Security/*AuditRemediationTest.php`）：**OK（170 tests, 966 assertions, 0 failures, 0 errors）**。
   - 既有环境残留说明（非本轮代码引入）：共享测试库 `idc_test` 存在历史累积的数百条 `product_groups` 残留记录，导致 `BackfillTrafficPackageCatalogTest::repair_config_fills_blank_matching_fields_and_modes`（`settings.item_value` 1406 超长）与 `ZjmfBridgeProductTest::test_hosts_cates_returns_first_second_third_group_tree_with_business_type`（响应体 114KB > 50KB）2 项失败；需在干净测试库或隔离 CI 库复验。
2. **前端与共享运行时复核与构建（`verify-frontend`）**
   - 审查覆盖 38 个修改文件与 3 个新增文件，确认 `BUG-H1`、`BUG-H7`、`SEC-H12`、`SEC-M9`、`SEC-M10`、`BUG-M7`~`M9` 与低危加固完整落地，无 UI 框架混用，四套语言包 key 对齐。
   - `pnpm run typecheck:shared`：通过（`tsc -p tsconfig.json --noEmit`，0 errors）。
   - `pnpm run test:shared`：通过（26/26 pass，5 suites，含 `runtime.test.mjs`、`sanitizer.test.mjs`、`url.test.mjs`、`ai-runtime.test.mjs`）。
   - `frontend-admin-v3` `pnpm run build`：通过（`vue-tsc --noEmit && vite build --mode production`，9.31s）。
   - `frontend-user-v3-www` `pnpm run typecheck` 及带非空 `VITE_PUBLIC_SITE_URL` / `VITE_CONSOLE_SITE_URL` 的 `pnpm run build`：通过（`vite.config.js` 生产构建守卫要求非空 `VITE_CONSOLE_SITE_URL`）。
   - `frontend-user-v4-console` `pnpm run build`：通过（`vue-tsc --noEmit && vite build --mode production`，8.03s）。
3. **文档校验（`plan-docs`）**
   - `pnpm run docs:check`：通过（`Documentation check passed.`，0 errors）。
4. **尚未验证边界（`not verified`）**
   - 干净测试库与 MySQL 5.7.44 / 8.x 双版本全量 CI 回归、真实外部支付/上游/AI/SMTP 联调、浏览器端到端（E2E）回归及生产增量部署尚未在本批次本地执行，留待 PR CI 与生产发布阶段完成。

## 进度

- [x] 建立 2026-11-28 安全审计与缺陷修复执行计划并登记文档索引与 `docs/catalog.json`。
- [x] `fix-finance` 完成财务/支付/退款/续费批次修复与定向回归（含首轮复测 4 处闭环）。
- [x] `fix-auth` 完成会话/认证/RBAC/上游/Open API 批次修复与定向回归（含 `AdminRbacPrivilegeEscalationTest` 对齐）。
- [x] `fix-console` 完成控制台/生命周期/履约/日志归档/SEO 批次修复与定向回归（含首轮复测 3 处闭环）。
- [x] `fix-plugins` 完成 AI 助手/出站 SSRF/插件安全/邮件/`zjmf_bridge`/Docker 批次修复与定向回归（含参数化增量替换）。
- [x] `fix-frontend` 完成 `shared/` 与三端安全及缺陷修复与共享单测。
- [x] `verify-backend` 完成全量后端静态自检、代码复核与 2,889 项回归覆盖及 13 组终轮安全复跑。
- [x] `verify-frontend` 完成共享单测与三端生产构建验收。
- [ ] PR 提交、远端 CI（干净测试库）全绿与生产增量部署验收。

## 决策日志

| 日期       | 决策                                                                            | 原因                                                                        |
| ---------- | ------------------------------------------------------------------------------- | --------------------------------------------------------------------------- |
| 2026-11-28 | 按业务域拆分为 5 个并行实施批次与 2 个只读验证角色，严格隔离文件所有权          | 避免跨批次修改冲突，保证 P0/P1/P2 高并发推进且由非作者角色独立复核          |
| 2026-11-28 | `auto_refund` 自动结算前强制执行实例终止，失败或不支持时降级为人工审核          | 根治已退余额但服务继续运行的资金与资源双损漏洞，同时避免外部故障导致误结算  |
| 2026-11-28 | 日志归档 `pt_archiver_binary` 与 `defaults_file` 退出 DB 设置，仅保留服务端配置 | 阻断高权限后台设置被滥用为任意命令执行或凭据路径篡改面                      |
| 2026-11-28 | `checkout-resume` 对 URL 透传的 `checkout_payload` 取消 GET 自动建单            | 防止恶意链接或重复刷新静默触发账单/订单创建，保留同源 `sessionStorage` 体验 |
| 2026-11-28 | `api_keys` 管理员禁用沿用 `status='admin_disabled'`，AI 额度改用参数化增量 API  | 避免新增表结构破坏兼容性并消除 `backend/plugins/` 原始 SQL 告警             |
| 2026-11-28 | 如实记录共享库 `idc_test` 2 处历史脏数据失败，不掩盖本地环境限制                | 区分本轮代码回归与测试库残留污染，留待隔离 CI 干净库完成最终全绿验证        |

## 关联文档

- [工作规则](../../governance/WORKING_RULES.md)
- [安全开发规范](../../../develop/security.md)
- [MySQL 兼容基线](../../../develop/mysql-compatibility.md)
- [测试指南](../../../develop/testing.md)
- [执行计划索引](../README.md)
- [2026-11-17 安全整改](security-audit-remediation-2026-11-17.md)
