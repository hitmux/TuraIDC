---
status: active
updated: 2026-12-25
owner: platform-security
---

# 上游同步（cd660fc1 → e3682b67）、WAF 链路反转与 CentOS Stream 10 主兼容执行计划

## 背景

在 PR #42（`fix/project-audit-remediation`）合并至 `main` 后，基于 `origin/main`（`0916dfed`）拉出统一分支 `sync/upstream-2026-12-20`，一次性完成三项工作：

1. 同步上游 `25Cloud/TuraIDC` `main` 分支 `cd660fc1 -> e3682b67`（覆盖 v0.5.2、v0.5.3 及 SEO 增量提交 `e3682b67`），并与我方安全基线收敛。
2. 反转同机入口 WAF 链路，使宿主机边缘 `Nginx + Coraza (OWASP CRS v4)` 位于 `SafeLine`（雷池 WAF）之前。
3. 将生产部署资产主目标从 Debian 12/13 切换为 **CentOS Stream 10 + SELinux**，并在 CI 中保留双发行版验收矩阵。

关联文档：

- [生产迁移部署与安全加固执行计划（ZJMF → TuraIDC）](production-migration-and-security-hardening-2026-12-05.md)
- [支付方式展示改造（用户端不再泄漏渠道名）](payment-method-rebrand-2026-12-14.md)
- [www 内容页与选购页体验修复](www-experience-fixes-2026-12-16.md)
- [架构现状说明](../../../develop/architecture.md)
- [安全开发规范](../../../develop/security.md)
- [MySQL 版本兼容基线](../../../develop/mysql-compatibility.md)

## 8 项已确认决策

1. **统一 PR 与分支**：单分支 `sync/upstream-2026-12-20` 合并模块 A（上游同步与安全适配）、模块 B（WAF 链路反转）与模块 C（CentOS Stream 10 + SELinux 主兼容与双发行版 CI）。
2. **站长统计注入边界**：站长统计脚本仅允许在官网公开页注入，后台保存/变更需纳入超管审计，避免向控制台或管理端泄露统计代码。
3. **移除无用工作流与容器 Nginx 模板**：删除上游引入的 `edgeone-release.yml` 与已废弃的 `deploy/docker/frontends/nginx-default.conf`，架构说明改指原生部署模板 `deploy/nginx/` 与 `deploy/nginx/idc.25y.cn.rewrite.conf`。
4. **认证与登录能力全量合入并加固**：全量合入上游 2FA（TOTP + 恢复码）、OAuth2/OIDC 与 Passkey/WebAuthn（`lbuchs/webauthn ^2.2`），所有出站 OAuth/OIDC 请求强制遵守 `OutboundEndpointPolicy`（HTTPS 与 SSRF 边界），日志与异常经 `SecretLogData` 脱敏。
5. **富文本与前端安全适配**：保留我方 `RichHtmlSanitizer` 与安全收敛，合入上游 `www` 体验修复、多端 i18n 文案与商品试用/数量/初装费/付费类型/返佣率展示。
6. **WAF 同机入口链路反转**：流量链路调整为 `Cloudflare (CF) -> 宿主机边缘 Nginx + Coraza (OWASP CRS v4) -> SafeLine（雷池 WAF）-> 内部原生 Nginx / PHP-FPM API + 三端静态 dist`，保留 `CF-Connecting-IP` 与真实源站 IP 清洗边界。
7. **CentOS Stream 10 + SELinux 主兼容**：部署模板、`systemd` unit、`logrotate`、PHP-FPM socket 发现与预检脚本主支持 CentOS Stream 10（`nginx` / `php-fpm` 用户路径、SELinux 策略与 `dnf` 验收），同时保留 Debian 兼容。
8. **双发行版 CI 验收矩阵**：CI 原生部署验收任务同时覆盖 CentOS Stream 10 与 Debian 13，避免回归时破坏任一发行版部署脚本。

## 生产升级注意事项

1. **13 个新增数据库迁移**（只新增，遵循 MySQL 5.7.44 / 8.x 双版本兼容基线，升级前请先完成一致性备份并核对迁移顺序）：
   - `2026_12_14_000001_create_payment_methods_table.php`
   - `2026_12_14_000001_create_user_two_factors_table.php`
   - `2026_12_14_000002_create_user_two_factor_recovery_codes_table.php`
   - `2026_12_14_000003_create_oauth_providers_table.php`
   - `2026_12_15_000001_add_trial_to_products_table.php`
   - `2026_12_15_000002_add_trial_qualification_to_products_table.php`
   - `2026_12_15_000003_create_webauthn_credentials_table.php`
   - `2026_12_16_000001_add_allow_qty_to_products_table.php`
   - `2026_12_16_000002_add_setup_fees_to_products_table.php`
   - `2026_12_16_000003_add_pay_type_to_products_table.php`
   - `2026_12_16_000004_add_referral_reward_rate_to_products_table.php`
   - `2026_12_23_000001_backfill_legacy_product_pay_type.php`
   - `2026_12_25_000001_add_recovery_blocked_until_to_user_two_factors_table.php`
2. **L2 / L3 WAF 生产部署资产索引**：
   - `deploy/security/coraza-waf/`：L2 Caddy + `coraza-caddy` 完整资产（`Dockerfile`、`docker-compose.yaml.example`、`conf/Caddyfile{.example,.staging.example}`、分层规则 `rules/{00,10,20,25,90}-*.conf`、`turaidc-coraza-waf.service.example`、审计日志轮转 `turaidc-coraza-audit-rotate.{py,service.example,timer.example}` 与预发布验收脚本 `verify-staging.py`）；若沿用 Nginx + Coraza 方案，须在 `@owasp_crs/*.conf` 之后加载 `rules/90-turaidc-after-crs.conf`。
   - `deploy/security/safeline-l3/`：L3 SafeLine 回环接入模板（`IF_backend_api_l2.conf.example`、`IF_backend_frontends_l2.conf.example`），配合 `deploy/security/safeline-turaidc-policy.example.yaml` 使用。
3. **NTP 时钟校准**：2FA TOTP 与 Passkey/WebAuthn 挑战校验强依赖宿主机时间同步，上线前确认 `chronyd` 正常运行且时钟偏差在容忍窗口内。
4. **SELinux 上下文与布尔值（CentOS Stream 10）**：部署或更新后需通过 `semanage fcontext` + `restorecon` 正确标注代码与可写目录（`storage/`、`bootstrap/cache/`、上传目录），并按实际回源/反代/数据库与 Redis 连接需求配置 `setsebool -P`（如 `httpd_can_network_connect`），在目标生产机上执行 Enforcing 模式实机验证。
5. **`payment_methods` 默认播种**：迁移完成后确认 `payment_methods` 表默认展示目录已按预期播种/初始化，并与管理端现有已启用支付网关配置核对一致。

## 进度

- [x] 创建 `sync/upstream-2026-12-20` 并启动 `git merge --no-ff --no-commit upstream/main`（`cd660fc1 -> e3682b67`）。
- [x] 并行解决 5 条工作流冲突（1A 认证/安全/统计、1B 财务/目录/插件/迁移、1C 前端/i18n/E2E、1D 部署/WAF/CentOS、1E 文档与执行计划）。
- [x] 统筹者运行全量门禁、文档校验、后端测试与前端构建验收（首轮 24 项 CI 全绿）。
- [x] 全面 Review 问题修复（Lane 4：倒置 WAF `fastcgi_param` 与 `isSecure()` 修复、Coraza 规则补全与 `SecRuleEngine` 去覆写、SELinux `8080`/Valkey 密码/队列服务启用/firewalld 循环与 Docker 风险说明、CI 镜像 digest 钉死与 `dnf` 合并提速、`production_preflight.mjs` `http_port_t` 校验、`idc.25y.cn.rewrite.conf` 脱敏及过时文档清理）。
- [ ] 生产目标机执行 CentOS Stream 10 + SELinux Enforcing 实机验证与上线演练。

## 决策日志

- 2026-12-20：确认采用单 PR 统一交付上游同步、WAF 入口链路反转与 CentOS Stream 10 + SELinux 主兼容；保留双发行版 CI 验收矩阵。
- 2026-12-20：确认站长统计仅限官网公开页注入并纳入超管审计；移除 `edgeone-release.yml` 与 `deploy/docker/frontends/nginx-default.conf`。
- 2026-12-20：确认全量合入 2FA / OAuth / Passkey，并强制遵守 `OutboundEndpointPolicy` 与 `SecretLogData` 安全红线。
