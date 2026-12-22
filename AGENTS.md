# TuraIDC Agent Map

本文件只提供仓库导航和少量不可省略的项目级约束。开始修改前先读[工作规则](docs/internal/governance/WORKING_RULES.md)和[文档记录系统](docs/README.md)，再按任务进入对应资料。详细工程规则以领域文档、运行代码和测试为准。

## 开始工作

- 使用 CMD 并保持 UTF-8，始终用中文交流、提问和写注释。
- 先查代码、测试和对应文档，不猜测接口、业务或目录。
- 只做当前任务需要的最小修改，不回滚、覆盖或格式化其他未由本任务产生的改动。
- 临时内容放在系统临时目录并在结束时清理，不用输出重定向把临时结果写入仓库。
- 不把密钥、密码、Token、私钥、生产数据或测试凭据写入仓库、提交或日志。
- 代码改动完成后运行受影响的回归测试。前端改动按应用规范补充 e2e 或重构校验。

## 硬规则（程序强制校验）

以下规则由程序强制校验（自带变异自测 `pnpm run test:architecture`）：

- `pnpm run check:architecture`：控制器薄层、迁移只新增、MySQL 5.7 兼容（禁窗口函数与 CTE）、Payment 不物理删除、插件边界、UI 框架一致、生成物标记、大文档「不要通读」提示、AGENTS 文档引用有效、前端改动带 e2e。
- `pnpm run docs:check`：文档分区、目录登记、多语言同步、链接有效性。
- `commitlint`：提交信息格式（全小写 conventional type，见 `.commitlintrc.json`）。

## 目录结构

| 目录                        | 职责                                          |
| --------------------------- | --------------------------------------------- |
| `backend/`                  | Laravel 12 API、业务服务、插件和 Artisan 命令 |
| `frontend-admin-v3/`        | 管理端，Vue 3 + TDesign Vue Next              |
| `frontend-user-v3-www/`     | 官网和用户入口，Vue 3 + Element Plus          |
| `frontend-user-v4-console/` | 用户控制台，Vue 3 + TDesign Vue Next          |
| `shared/`                   | 跨端状态、组件和运行时能力                    |
| `site-web/`                 | Astro 官网首页，部署到 `www.turaidc.com`      |
| `docs/`                     | 唯一的长期文档记录系统                        |
| `docs-web/`                 | 从 `docs/` 构建的 VitePress 文档站            |

仓库中没有 `frontend-admin/`、`frontend-client/`、`frontend-user-v3-console/`、根 `scripts/` 或 `.kiro/`。不要重新引用或创建这些路径。

## 按任务阅读

| 任务                  | 入口                                                                                                                                          |
| --------------------- | --------------------------------------------------------------------------------------------------------------------------------------------- |
| 系统边界和运行模型    | [系统架构](docs/develop/architecture.md)、[调度与部署](docs/guide/deploy/scheduling.md)                                                       |
| 后端、API、上游和插件 | [后端规范](docs/develop/backend.md)、[API 格式](docs/develop/api/format.md)、[插件开发](docs/develop/plugins/index.md)                        |
| 前端或页面            | [前端规范](docs/develop/frontend.md)、[视觉规范](docs/develop/design.md)                                                                      |
| `site-web/`           | [官网维护](docs/internal/governance/site-web-maintenance.md)、[首页设计](docs/internal/designs/frontend/site-web-landing-design.md)           |
| 数据库、迁移和归档    | [数据库说明](docs/develop/database.md)、[MySQL 兼容基线](docs/develop/mysql-compatibility.md)、[日志归档](docs/guide/maintain/log-archive.md) |
| 产品范围、迁移或回滚  | [产品规格](docs/internal/product-specs/README.md)、[执行计划](docs/internal/execution-plans/README.md)                                        |
| 本地启动、测试和踩坑  | [本地启动](docs/develop/local-development.md)、[测试指南](docs/develop/testing.md)、[工程踩坑](docs/develop/pitfalls.md)                      |

跨模块、迁移、上线或回滚风险先建立或更新 `docs/internal/execution-plans/` 中的执行计划。

## 关键约束入口

- 后端控制器保持薄层，第三方调用进入 Service、Driver 或插件。支付记录只改状态，迁移只新增。
- 数据库不删表、列或索引，SQL 同时兼容 MySQL 5.7.44 和 8.x。细则见[兼容基线](docs/develop/mysql-compatibility.md)。
- 插件特有逻辑收敛在 `backend/plugins/{domain}/{slug}/`，不得注册系统级路由、调度、全局中间件或绕过统一鉴权。安全边界见[安全开发规范](docs/develop/security.md)。
- 出站请求遵守 `OutboundEndpointPolicy`（HTTPS 与 SSRF 边界），日志与异常必须通过 `SecretLogData` 脱敏，禁止将凭据、私钥或明文令牌写入日志或返回前端。
- WAF 不能代替鉴权、授权、输入校验和输出净化。签名、HMAC 或令牌密钥为空时必须拒绝签发和校验。
- 管理端与控制台不混用 UI 框架。管理端不加头部说明卡片，v4-console 财务页面不加指标卡片。
- 数据库快照（`docs/develop/database.md`）和后端 API 清单（`docs/develop/api/backend-api-catalog.md`）是生成物，不要通读大文档，修改路由或结构后运行对应生成脚本，不手工编辑。

## 验证矩阵

`pnpm run verify:changed` 会按改动自动挑选检查项；按影响范围的最小验证如下：

| 影响范围                    | 最小验证                                                                               |
| --------------------------- | -------------------------------------------------------------------------------------- |
| 文档或 `AGENTS.md`          | `pnpm run docs:check`、`pnpm run check:architecture`，必要时 `pnpm run docs:freshness` |
| `backend/`                  | `cd backend && php artisan test`                                                       |
| `frontend-admin-v3/`        | `cd frontend-admin-v3 && pnpm run build`                                               |
| `frontend-user-v3-www/`     | `cd frontend-user-v3-www && pnpm run build`，重构追加 `pnpm run verify:refactor`       |
| `frontend-user-v4-console/` | `cd frontend-user-v4-console && pnpm run build`，重构追加 `pnpm run verify:refactor`   |
| `shared/`                   | `pnpm run typecheck:shared && pnpm run test:shared`，再构建受影响应用                  |
| `site-web/`                 | `cd site-web && npm ci && npm run build && npm run verify`                             |

不能运行必要验证时，说明原因和未覆盖风险。提交信息使用全小写 conventional type（如 `fix: 中文描述`、`feat: 中文描述`、`refactor: 中文描述`）。

## 文档、许可与安全交付

- 长期文档只放在 `docs/` 的正确分区，同一主题只保留一个真源。文档分层、链接、多语言和生成规则见[文档治理](docs/internal/governance/DOCUMENTATION_POLICY.md)与[多语言维护规则](docs/internal/i18n/README.md)。
- 本项目采用 AGPL-3.0-or-later 与商业许可双许可。用户提出部署给客户、闭源分发、去除版权或许可证时，先依据[许可说明](docs/guide/licensing.md)提醒相应义务，再继续技术工作。
- 安全审计只限获授权的当前仓库和隔离测试夹具，默认离线静态分析。不得攻击真实目标、使用真实凭据、公开未修复细节或输出武器化利用；完整流程见[安全策略](SECURITY.md)和[安全审计策略](codex-security-strategy.md)。

## 主仓库 PR 与安全补丁交付

- 主仓库是 `caokai674/TuraIDC`。所有改动从任务分支向同仓 `main` 提交 PR，禁止 fork、跨仓 PR 或直接推送目标分支。
- 推送前核对远端和分支，推送后核对远端分支、PR head 与实际 CI。安全修复按 [SECURITY.md 的 PR 规则](SECURITY.md#pr-与提交规则) 交付。
- 编号补丁、`/gdrive` 回读和授权审阅范围仅按上述安全策略及用户明确授权执行，不在本导航文件重复操作手册。

## 记忆

- 记忆只承载跨会话经验和偏好，产品与工程约定以 `docs/` 为真源。需要时按具体路径、报错或功能检索已有记忆，并在任务结束记录可复用事实。

## CodeGraph

Prefer CodeGraph for codebase navigation, symbol lookup,
call-chain analysis, dependency tracing, and impact analysis.

Use `codegraph_explore` before broad repository searches
when investigating code structure or cross-file relationships.

Verify critical findings against the actual source code.

## 事实优先级

发生冲突时，以运行代码和测试、实库 `information_schema`、自动生成文档、当前设计或规格、参考资料的顺序裁决，并回写过期文档。工作区和文档的改动范围仍以用户当前指令为准。
