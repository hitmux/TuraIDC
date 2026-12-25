---
status: active
updated: 2026-12-24
owner: platform-security
---

# 生产迁移部署与安全加固执行计划（ZJMF → TuraIDC）

## 背景

本计划覆盖从旧系统（智简魔方财务 ZJMF）向 TuraIDC 迁移的生产服务器部署方案，以及上线前必须完成的安全加固基线（Phase 0）：

- **生产入口栈**：`Cloudflare (CF) → 宿主机边缘 Nginx + Coraza（OWASP CRS v4）→ SafeLine（雷池 WAF，本机回环 127.0.0.1:10080~10083）→ 本机内部 Nginx（127.0.0.1:8080~8083）→ 原生 TuraIDC（PHP-FPM API 站点 + 三端静态 dist 站点）`（暂不引入 `open-appsec`）。
- **四项核心安全能力**：
  1. 注册/登录/发码 Cloudflare Turnstile 验证（复用已内置插件 [TurnstileCaptchaService.php](../../../../backend/plugins/captcha/turnstile/lib/TurnstileCaptchaService.php) 与 [CaptchaPolicyService.php](../../../../backend/app/Services/Auth/CaptchaPolicyService.php)）；
  2. 邮箱后缀白名单与防并发 Gmail 马甲（吸收旧站精确域名白名单 + 禁 `+` / Gmail 禁 `.`，并用 `users.canonical_email` 索引消除全表扫描）；
  3. 高性能邮箱黑名单彻底禁封（Canonical 归一化 + OPcache 静态威胁库 O(1) `isset()` + Redis 动态黑名单 + 拉黑即联动停号/清 Sanctum Token/吊销 API Key 与上游凭据 + 手机号登录反查关联邮箱）；
  4. 高性能危险 IP 拦截与边缘联动（前置 `BlockDangerousIps` 中间件，OPcache 静态段 + `redis_volatile` 动态封禁 + WAF/黑名单撞库自动晋升 + 异步回推 SafeLine / Cloudflare）。

关联文档：

- [从智简魔方财务系统迁移](../../../guide/migrate/zjmf-finance.md)
- [裸机源码部署](../../../guide/deploy/bare-metal.md)
- [四端 Nginx 伪静态配置](../../../guide/maintain/nginx-rules.md)
- [安全开发规范](../../../develop/security.md)
- [MySQL 版本兼容基线](../../../develop/mysql-compatibility.md)

## 范围与验收

- [ ] Phase 0 后端安全能力完成并通过正反向自动化测试（含 MySQL 5.7/8.x 兼容检查）。
- [ ] 提供生产边缘防护配置模板（Nginx 真实 IP 清洗、Coraza OWASP CRS v4 豁免规则、SafeLine 策略模板）。
- [ ] 独立并存目录拉起原生 TuraIDC（PHP-FPM + 三端静态 `dist` + 独立 MySQL/Redis），`/api/health` 与 `/api/ready` 探活通过。
- [ ] 使用旧站一致性 `mysqldump` 演练 10 步迁移 + `canonical_email` 回填 + 存量黑名单联动封杀 + 账务对账通过。
- [ ] 全链路灰度验收（SEO、报价、支付回调、老用户重置密码登录、服务控制台/VNC、Turnstile、邮箱白名单、邮箱黑名单、危险 IP 拦截与边缘联动）全部通过。
- [ ] 低峰停写切流，保留旧站容器与数据库冷备至少 7~14 天。

## 实施步骤

### Phase 0：安全能力开发与发布准备（切流前完成）

1. 新增幂等迁移：为 `users` 增加 `canonical_email` 索引列，新建 `security_email_blocks` 与 `security_ip_blocks`（首 `timestamp` 显式可空，索引键 ≤ 191 字符，兼容 MySQL 5.7.44 与 8.x）。
2. 实现 `EmailCanonicalizer`、`EmailPolicyService`、`IpBlockService`、`EdgeWafSyncService`、`SyncBlockedIpToEdgeJob` 及 `BlockDangerousIps` 中间件（挂于 `api` 组 `WebApplicationFirewall` 之前）。
3. 接入客户端登录、验证码登录、注册、发邮箱码、重置密码、换绑邮箱、已登录兜底中间件与 `UserService::toggleStatus`（同步吊销 Sanctum Token），并补齐管理端策略与黑名单 API、Artisan 运维与防自锁逃生命令。
4. 运行后端测试、API 清单导出、文档校验与前端统一构建（`pnpm run build:frontends`），记录待发布提交 SHA 与产物校验值。

### Phase 1：生产宿主机并行拉起原生 TuraIDC 基础栈（不停旧站）

1. 宿主机防火墙仅允许 Cloudflare 回源 IP 访问 80/443（或启用 Authenticated Origin Pulls mTLS），防止绕过 CF 伪造 `CF-Connecting-IP`。
2. 保持旧站容器（`18080/18081` + 宿主机 MariaDB）不受影响；在独立目录（如 `/opt/turaidc`）按 [裸机源码部署](../../../guide/deploy/bare-metal.md) 部署原生栈（主基线：CentOS Stream 10 + SELinux Enforcing + Remi PHP 8.4-FPM + Nginx + Valkey；数据库兼容基线对齐 MySQL 5.7.44 与 8.x，应用后端仅监听 Unix socket / `127.0.0.1`，不直接暴露公网）。
3. 显式生成并离线备份 `APP_KEY`（后续切库/重建严禁换钥）；配置 `APP_URL` / `FRONTEND_URL` / `CLIENT_CONSOLE_URL` / `ADMIN_URL`（统一 HTTPS）、`CLIENT_SESSION_COOKIE_DOMAIN`、`SESSION_SECURE_COOKIE=true`、`SEO_SITE_URL`、`REDIS_PASSWORD` 与 `TURAIDC_EXTERNAL_LIVENESS_LOOP=true`。
4. 执行 `php artisan app:doctor`、`node backend/scripts/production_preflight.mjs --env backend/.env`、部署 `deploy/nginx/backend-api.conf.example` 与三端 CSP 片段（`deploy/nginx/frontend-csp-{www,console,admin}.conf`）、`pnpm run build:frontends`，并携带 API `Host` 头验证 `/api/health` 与 `/api/ready`；配置每分钟 `schedule:run`、独立 `turaidc-scheduler-liveness.timer` 与 `turaidc-vnc-relay.service`。

### Phase 2：旧系统（ZJMF）全量演练迁移

按 [从智简魔方财务系统迁移](../../../guide/migrate/zjmf-finance.md) 执行并补齐安全数据迁移：

1. 使用 `--single-transaction --routines --triggers` 导出旧站快照。将可信 dump 恢复到隔离的 MySQL 实例，使用查询结果集核对表、字段和行数。使用保留 `shd_` 表名的原始 dump 运行 `mofang_to_turaidc_migrator.py`，先执行 `--dry-run` 并核对计数，再对干净目标库执行 `--truncate`。
2. 执行 `app:reorganize-product-groups`、`mofang_config_options_migrator.py`、`app:fix-os-versions`，确保三级目录、`service_type_code`、`products.pricing` 扁平格式、`config_options` 数组与 OS `大类^版本` 全部正确。
3. 执行 `app:sync-upstreams`（使用 OpenSSL legacy provider 或 `--api-keys-file` 解密旧站 DES-CBC 上游密钥）、`app:migrate-real-name`、`services:backfill-upstream-bindings`。
4. 执行安全基线回填与存量清理：
   - `php artisan security:email-ban backfill-canonical`（回填全部 `users.canonical_email`）
   - `php artisan security:email-ban compile-feed --input=...`（离线编译 OPcache 静态邮箱黑名单哈希表）
   - 导入旧站永久封禁邮箱并执行 `php artisan security:email-ban enforce-existing`（自动停用命中存量账号、吊销 Token 与 API 凭据）
5. 登录新管理端配置：SMTP 发信插件（建议配置多 SMTP 轮询以应对老用户集中重置密码高峰）、短信插件、支付网关插件、**Cloudflare Turnstile 插件**（填入覆盖 4 域名的密钥并点击「检测」）、开启邮箱后缀白名单策略。
6. 执行 `php artisan optimize:clear && php artisan app:warmup-site-cache`，并运行行数对账与 `audit:ledger-consistency`、`reconcile:account-balance`、`audit:payment-boundary`。

> **老用户登录说明**：当前 [AuthService.php](../../../../backend/app/Services/Auth/AuthService.php) 禁止旧站 `###+MD5` 密码直接登录，强制老用户通过「忘记密码」重置为 bcrypt。切流前需发布公告并确认邮件发信配额充足。

### Phase 3：入口防护栈编排（CF + 宿主机边缘 Nginx/Coraza CRS v4 + SafeLine + 内部 Nginx）

参考仓库模板 `deploy/security/` 完成四层边界配置：

1. **Cloudflare**：4 个域名启用 Proxied 与 Full (Strict)；边缘拦截大规模威胁 IP/ASN/Tor；**禁止**对 `/api/v2/client/login`、`/register`、`/auth/*` 挂默认 HTML 质询页（避免 SPA JSON 请求失败）。
2. **宿主机 L2 Coraza（OWASP CRS v4.30.0）**：
   - **推荐同构方案（Caddy + `coraza-caddy`）**：使用 `deploy/security/coraza-waf/`（`Dockerfile`、`docker-compose.yaml.example`、`conf/Caddyfile.example`、模块化规则 `rules/{00,10,20,25,90}-*.conf`、systemd 单元与非特权 `audit.log` 轮转脚本及 `verify-staging.py` 隔离回环测试套件），与现有生产 L2 容器架构（`setpriv` 降权 `1010:1010` + 仅保留 `CAP_NET_BIND_SERVICE` + `read_only: true`）完全同构。修改外部 `rules/*.conf` 后须重启/重建容器使 `coraza-caddy` 重编译规则。
   - **Nginx + Coraza 兼容方案**：使用 `deploy/security/nginx-turaidc-edge.conf.example`、`deploy/security/nginx-turaidc-edge-real-ip.conf.example` 与单文件 `deploy/security/coraza-crs-v4-turaidc-exclusions.conf`（并在 `@owasp_crs/*.conf` 之后追加 `coraza-waf/rules/90-turaidc-after-crs.conf`）。
   - **核心拦截与防误报口径**：PL1 阻断 + PL2 检测可见性（预置异常分防 CRS v4.30 `980099` 报错）；放行 `PUT/DELETE/PATCH` 并从 `restricted_extensions` 移除 `.com/`；对静态三端强制只读方法限制（仅额外放行 `POST /.safeline/challenge/v2/*`）；取消所有业务/回调/ZJMF 路径整段 `ctl:ruleEngine=Off`，改为严格 HTTP 方法约束 + 精确字段/头豁免；补齐 1 MiB 流式非 multipart 上限、10 MiB 非媒体上传上限、重复 `Content-Type`、前导空白参数名、恶意上传文件名、Laravel/旧 ZJMF 探针快丢与凭据端点审计 `H` 段脱敏；定向豁免 SafeLine JWT Cookie 与 TuraIDC 认证加密 Cookie。
3. **L3 SafeLine CE 9.4（本机回环）**：使用 `deploy/security/safeline-l3/IF_backend_{api,frontends}_l2.conf.example` 仅监听 `127.0.0.1:10080~10083`，强校验 `$realip_remote_addr == "127.0.0.1"` 与 `location ^~ /.safeline/ { return 404; }` 兜底封闭，`api` 站点配置 `/ws/vnc` `3600s` WebSocket 透传与 `t1k_body_size 1024k`；控制面策略与频控对齐 `deploy/security/safeline-turaidc-policy.example.yaml`（CE 9.4 `operator`/`paths` 契约，API 站点全部使用 `action: deny`）。

### Phase 4：灰度验收清单（不动现网流量）

- 首页/产品页 SEO（模拟 Googlebot 验证无 `noindex`、`robots.txt`/`sitemap.xml` 正常）、报价接口 200、小额真实支付回调入账、老用户忘记密码重置登录、旧服务控制台电源/VNC 控制。
- Turnstile 无 token/伪造/重放均返回 `42220` + `captcha_required: true`，正常验证放行且 `remoteip` 为真实客户端 IP。
- 邮箱后缀白名单拦截非白名单域、`+` 别名、Gmail 点号及同源并发马甲。
- 邮箱黑名单拦截大小写/空格/双引号/Gmail 点号/`+tag`/`googlemail.com` 全变体，且手机号登录反查关联黑名单邮箱同样拒绝；拉黑在线用户后其 Token 与 API Key 立即失效。
- 危险 IP 拦截覆盖精确 IP、CIDR、高频触发自动封禁，白名单与 CLI 逃生命令可用，异步回推边缘接口可用。

### Phase 5：低峰切流窗口（预计停写 10~20 分钟）

1. **T-30m**：停止旧站续费/扣费/同步定时任务。
2. **T-0**：在 SafeLine/旧站 Nginx 开启维护页暂停新订单/注册写入，导出旧站最终一致性全量快照并离线存档。
3. **T+3m ~ T+12m**：用最终快照重跑 Phase 2 脚本 + 存量黑名单封杀 + 缓存预热 + 核心行数与余额快检。
4. **T+15m**：切换 SafeLine / Nginx 上游指向原生 TuraIDC 站点（本机回环 PHP-FPM API 与三端静态 `dist`），核对第三方支付与上游回调地址，完成线上冒烟。
5. **T+20m**：解除维护页对外开放；旧站容器与数据库冷备保留 ≥ 7~14 天。

### Phase 6：上线后观察与收紧

1. **0 ~ 24 小时**：重点监控 SMTP 发信队列（老用户重置密码高峰）、支付回调日志、上游操作日志、SafeLine 与 Coraza `DetectionOnly` 命中日志。
2. **第 3 ~ 7 天**：复核 Coraza CRS v4 误报白名单无遗漏后，将 `SecRuleEngine` 切换为 `On`。
3. 接入 `backend/scripts/backup_mysql.sh` 与文件备份任务（详见 [备份与恢复](../../../guide/maintain/backup.md)）定时离线备份数据库、`APP_KEY` 与上传目录，并确认定时 `security:ip-ban flush-hits` 与独立 `turaidc-scheduler-liveness.timer` 运行正常。

## 风险与回滚

- **主要风险**：
  1. 真实 IP 头未在 Nginx 边界清洗导致代理头伪造，使 IP 封禁、Turnstile `remoteip` 和自荐风控全部失效；
  2. Coraza CRS v4 直接开拦截误杀支付回调、工单日志或强密码登录；
  3. 老用户忘记密码重置高峰触发 SMTP 发信限流；
  4. 管理员出口 IP 被误封自锁。
- **缓解与逃生**：
  - Nginx 边界强制清空外部代理头；CRS v4 先跑 72h `DetectionOnly`；管理员出口 IP 写入 `SECURITY_IP_ALLOWLIST` 并保留 `php artisan security:ip-ban remove <ip>` / `clear-temp` CLI 逃生命令；Turnstile 保留 `php artisan captcha:scene admin_login off` 逃生命令。
- **秒级回滚（< 3 分钟）**：
  - 触发条件：切流后出现大规模账单/余额异常、支付无法入账、上游失控且 15 分钟内无法定位修复，或核心登录注册不可用。
  - 执行动作：SafeLine / Nginx 上游切回旧站 `127.0.0.1:18080` → 启动旧站 `idc-cloud-app` 与旧站 cron → 解除维护页；完整保留 TuraIDC 快照，对切流窗口内少量新订单/支付按流水人工核对补偿后再安排二次切流。

## 进度

- [x] 输出生产迁服与多层防护部署计划并落盘至 `docs/internal/execution-plans/active/`。
- [x] 提供 Nginx / Coraza CRS v4 / SafeLine 生产配置模板（`deploy/security/`）。
- [x] 落地 Phase 0 后端安全能力（迁移、模型、邮箱白名单/黑名单、危险 IP 拦截、边缘联动、管理端 API、Artisan 命令）。
- [x] 完成正反向安全测试、既有回归测试、API 清单同步与 `pnpm run docs:check`。

## 决策日志

| 日期       | 决策                                                                                                                                                                                      | 原因                                                                                                                                                                    |
| ---------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 2026-12-05 | 入口栈采用 CF + SafeLine + Nginx/Coraza(CRS v4)，暂不启用 open-appsec                                                                                                                     | 降低多引擎叠加延迟与误报排查复杂度，保留清晰的边缘→语义→规则→应用四层边界。                                                                                             |
| 2026-12-05 | 静态威胁库沿用旧站 OPcache PHP 哈希表 + 动态黑名单走 MySQL/Redis                                                                                                                          | 静态库 0 RTT 亚微秒查找，动态库支持管理端即时封禁与全渠道吊销，兼顾极限性能与实时运营。                                                                                 |
| 2026-12-05 | `users` 新增 `canonical_email` 索引列替代运行时正则/函数全表扫描                                                                                                                          | 同时兼容 MySQL 5.7.44 与 8.x，避免 Gmail 防马甲注册在用户增长后退化为全表扫描。                                                                                         |
| 2026-12-12 | 目标部署形态全面切换为原生服务（PHP-FPM + 静态 `dist` + systemd/cron）                                                                                                                    | 仓库已移除 Docker 体系，统一原生部署、独立 `scheduler:liveness` 探针与 `backup_mysql.sh`。                                                                              |
| 2026-12-20 | 同机 WAF 链路反转为 CF → 边缘 Nginx/Coraza(CRS v4) → SafeLine → 内部 Nginx，并确立 CentOS Stream 10 + SELinux 为主部署基线                                                                | 边缘 Nginx 直面 CF 单值 `CF-Connecting-IP` 清洗更无歧义，Coraza 前置分担常规特征流量且 SafeLine 仅监听本机回环；生产主机基线对齐 CentOS Stream 10 + SELinux Enforcing。 |
| 2026-12-24 | 在 PR #68 基线上深度适配生产 L2（Caddy + Coraza v3.8.1 + CRS v4.30.0）与 L3（SafeLine CE 9.4）双防线，移除回调/ZJMF 整路径 `ruleEngine=Off` 并补齐四端方法/体限/Cookie/日志与 L4 规则对齐 | 既与现有生产 L2+L3 运行架构无缝对接，又消除 CRS `911100`/`980099`/SafeLine Cookie/日志汇总等真实误报并大幅扩大高置信非法请求拦截面。                                    |
