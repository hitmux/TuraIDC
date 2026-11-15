---
status: 进行中
updated: 2026-11-15
owner: platform-security
---

# 安全审查、依赖与 CI 修复计划（2026-11-08）

## 背景

根据 `Issue_idc.md` 的 TuraIDC 安全审查，集中修复上游 JWT、控制台回源、面板票据、host/sync 回调、插件市场、Docker 密钥、生产依赖和 CI 门禁问题。目标是让代码在受控测试环境中 fail-closed，并把未能在当前环境完成的生产密钥轮换、Docker 和完整后端回归保留为明确验收项。

## 范围与验收

- [x] 上游 JWT 拒绝空/短/示例 APP_KEY，强制 `iat/exp/is_api/iss/aud` 与 HS256 头校验。
- [x] 控制台静态资源代理关闭自动跳转，逐跳校验来源主机、端口、DNS 地址、大小和超时。
- [x] 控制台票据改为服务路径限定的 HttpOnly Cookie/Bearer，URL、Referer、缓存不再承载原票据。
- [x] 上游面板 HTML 净化并收紧 CSP；补充 host/sync 持久幂等与 VNC 启动 token 消费边界。
- [ ] 上游面板业务操作兼容：按维护者确认的隔离/信任边界恢复原始脚本依赖的交互，并以真实供应商模块 E2E 验收。
- [ ] Cookie 跨站部署与 legacy 回调协议兼容政策确认并完成相应测试。
- [x] 插件市场代码启用 HTTPS/仓库 allowlist、固定 commit、远程纯数据 manifest 和 archive SHA-256；保留受信任本地 `--zip` 对 legacy `config.php` 的兼容。
- [ ] 插件市场端到端发布：官方索引补真实 archive SHA-256，官方发行包补 `plugin.json`，并以实际下载/安装/回滚验收。
- [x] Docker 生产缺失或短 APP_KEY 直接退出；CI 增加依赖审计、E2E 入口、SBOM/provenance 和本地测试对齐。
- [x] Node 生产依赖升级，`pnpm audit --prod` 无已知漏洞。
- [ ] 在 PHP 8.3 + MySQL + Redis + Docker runner 完成完整 PHPUnit、Pint、PHPStan、Docker CI 和 Playwright 浏览器套件。
- [ ] 生产/staging 注入持久化 APP_KEY，轮换已在空密钥环境签发的 JWT，并完成容器重建演练。

## 实施步骤

1. 先完成认证、回源和票据的 fail-closed 代码与定向回归。
2. 增加数据库事件幂等迁移并运行迁移/Feature 测试。
3. 升级前端依赖、补 CI 审计与 E2E 门禁，运行三端构建和共享测试。
4. 在具备 PHP 8.3、MySQL、Redis、Docker 和浏览器缓存的 runner 上执行完整验收。
5. 生产部署前备份配置与数据库，注入固定 APP_KEY，做登录、Crypt、供应商凭据、VNC 和队列重建前后对照。

## 风险与回滚

- 控制台面板脚本净化可能改变第三方页面行为；回滚前需保留 CSP、净化和票据测试，不能恢复 query bearer 传递。
- 新增 host/sync 事件表只增不删；异常时回滚应用代码前保留事件数据并确认旧协议兼容窗口。
- APP_KEY 变更会使旧会话和密文失效；生产必须先备份并按轮换迁移策略执行，禁止让入口脚本随机生成替代密钥。
- 当前环境缺少 MySQL PDO、Docker daemon 和 Playwright 浏览器时，失败只能标记为环境未覆盖，不得视作产品回归结论。

## 进度

- [x] 首批安全代码与定向测试已提交（2026-11-08）；2026-11-14 的审查修订已提交，新增测试等待 CI 实际执行。
- [x] 文档、依赖锁和 CI 配置同步完成（2026-11-08）。
- [ ] 完整后端/Docker/浏览器 CI 验收。
- [ ] staging/production 密钥轮换与重建演练。
- [x] 将上游截至 `23cb07bd` 的 5 个新增提交合入本地同步分支，解决 CI 与前端 Dockerfile 冲突，保留安全修复；三端生产构建、镜像上下文与 RUN shell 语法检查通过。
- [x] 完成同步分支的受影响 E2E 验证：修正上游新增流量包测试的重复关闭操作后定向通过；另 2 条失败用例已用合并前原始测试复现，保留为现有验收缺口。
- [x] 创建上游同步合并提交并快进本地主线；提交按最新工作规则直接执行，无需用户再次确认。

## 决策日志

| 日期       | 决策                                                                 | 原因                                                                             |
| ---------- | -------------------------------------------------------------------- | -------------------------------------------------------------------------------- |
| 2026-11-08 | 控制台票据使用服务路径 HttpOnly Cookie，Bearer 作为非 iframe 回退。  | iframe URL 不能安全承载 bearer；路径隔离、no-store 和 no-referrer 可收敛泄漏面。 |
| 2026-11-08 | 插件市场远程包只接受 `plugin.json`、固定 commit 和 archive SHA-256。 | 安装阶段不能执行不可信 `config.php`，动态分支和无摘要包无法证明供应链完整性。    |
| 2026-11-08 | host/sync nonce 在数据库事务内持久消费，工单回调继续使用缓存 nonce。 | 主机状态写入需要跨实例、重启和业务失败重试都成立的原子幂等边界。                 |
| 2026-11-15 | 自己的 `main` 维护安全修复，上游更新先在同步分支合并并验收。 | 修复交付不依赖上游合并批准，保留完整上游历史与本地回退点。 |
| 2026-11-15 | 完成必要验证并给出摘要后直接提交，无需用户确认。 | 用户明确要求取消提交前确认；同步修改 `AGENTS.md` 与工作规则。 |

## 2026-11-14 人工审查与待决事项

- 审查入口：[PR #79 review](https://github.com/25Cloud/TuraIDC/pull/79#pullrequestreview-5901535545)，维护者状态为 `CHANGES_REQUESTED`。
- 已修复 CI 的 PHPStan 端口死代码/失效 baseline 与 Backend Feature Test 全零 APP_KEY；同步 main `66fefe0` 的三端构建产物 E2E、UI 漂移用例、Docker 前端构建上下文。
- 已补充对 `actions` 的同源来源校验、回调 token 密钥强度校验、CSS 重组注入保护及单元/Feature 回归用例。
- 已修复 MySQL digest：`mysql:8.0` 应使用多架构 OCI index `sha256:7dcddc01f13bab2f15cde676d44d01f61fc9f99fe7785e86196dfc07d358ae2b`；旧 digest 是 amd64 子清单。
- 官方插件索引当前缺少 archive SHA-256，发行包仅有可执行 `config.php`。远程安装仍保持 fail-closed；必须由相关仓库先发布符合格式的 `plugin.json` 与固定提交 SHA-256 再进行联调。
- 控制台上游脚本可能包含 `onclick` / 内联逻辑。恢复交互需要隔离运行时或经过审核的本地动作适配，不直接放行未审查的供应商脚本。
- 上游 PR 的 CI 曾受人工批准限制：https://github.com/25Cloud/TuraIDC/actions/runs/43592724924 （`action_required`）；自己的主线现已触发独立 CI，状态见下方同步验收记录。
- 生产升级前检查旧容器仍可读的原 `APP_KEY`，提取并持久化到宿主机配置，随后重建、验证旧密文和回调。

## 2026-11-15 上游同步验收

- 基线：自己的主线 `180af6e0`，上游 `23cb07bd`；通过本地同步分支 `sync/upstream-2026-11-15` 创建合并提交并快进本地主线。
- 合并范围：补齐三端 E2E 构建变量，前端镜像安装 `libatomic1`，补充管理端流量包、供应商与账单抽屉测试。CI 权限、原有测试门禁、镜像 digest 与后端/共享安全代码保持原样。
- 上游新增流量包测试在按 Esc 关闭弹窗后重复点击取消，实际运行超时；同步分支改为直接等待弹窗关闭，保留其余业务断言，包含商品、流量包和供应商操作的整条用例定向复测通过（33.7 秒）。
- 管理端桌面冒烟首次运行：52 条，49 条通过、3 条失败。其中 1 条为上述已修正并复测通过的流量包测试；另 2 条用户详情用例用合并前 `180af6e0` 的原始测试复现失败：实例管理按钮未完成跳转，添加实例弹窗断言失败。对照运行仍使用同一构建产物，应用源码在本次合并中未变更，不作为完整历史环境重建验收。
- 合并前主线已存在 `pnpm-lock.yaml` 的重复 `@popperjs/core@2.11.8` 快照键，阻止 frozen-lockfile 安装；本轮未重生成锁文件。三端构建使用现有本地依赖，并关闭 pnpm 运行前自动重装，不能据此声称干净安装通过。
- 文档检查未通过：合并前已有的 `guide/index.md`、`guide/deploy/index.md`、`guide/deploy/generic.md` 英文及繁体镜像未同步；这些正文与译文不在本次合并改动中。CI YAML 的格式检查在合并前后均未通过。
- 自己的主线 CI：https://github.com/caokai674/TuraIDC/actions/runs/43671214799 。已确认前端依赖安装失败、后端 Pint 失败；这次运行对应合并前的 `180af6e0`，不能代表同步分支的最终验收。
- 当前环境没有 Docker CLI，未执行完整镜像构建；本次未修改后端源码，未重新运行本地完整 PHPUnit。
