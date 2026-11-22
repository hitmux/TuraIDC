# TuraIDC — 授权安全审计与 Codex Security 策略

## 1. 适用范围与安全原则

- 审计目标：用户已授权的 TuraIDC 工作副本和本地隔离测试环境；源代码只读扫描为默认模式。
- 合法性：遵守 TuraIDC 根目录 `SECURITY.md` 的安全港与私密披露流程。禁止对真实站点、外部支付网关、上游供应商或他人资产开展主动测试。
- 产出：可信的源码证据、最小补丁、防御性回归测试和可审查的风险报告；禁止输出用于真实网络攻击的实施指南或武器化 PoC。

## 2. 架构与职责

| 角色                  | 并行度 | 工作                                                           | 权限                   |
| --------------------- | -----: | -------------------------------------------------------------- | ---------------------- |
| 主 Agent（协调/裁决） |      1 | 确认范围、读取 SECURITY.md、威胁建模、去重、交叉复核、审核补丁 | 默认为只读；修复须授权 |
| A：认证/授权          |      1 | Sanctum、租户隔离、API、旧版接口、回调                         | 只读、离线             |
| B：支付/财务          |      1 | 签名、幂等、余额/订单、重放、退款、对账                        | 只读、离线             |
| C：库存/并发          |      1 | 事务、锁、库存预留、重复下单、竞态                             | 只读、离线             |
| D：插件/供应链        |      1 | 插件加载、路径约束、依赖、密钥边界、上游调用                   | 只读、离线             |
| E：前端/文件处理      |      1 | XSS、CSRF、上传、前端鉴权、数据泄露                            | 只读、离线             |

推荐最多 5 个只读发现型 SubAgent；并行数应按照机器资源和模型限制调整。主 Agent 独立复核高优先级结果。不要把一次扫描的结论直接当成已验证漏洞。

## 3. 两种工作模式（择一为主）

### 模式 A：Codex Security 原生（优先）

采用官方 `codex-security` 插件/CLI 的原生任务流；它会管理自身的并行审计和候选结果处理，避免外部再次创建同类 worker 池。

CLI 示例（请先根据官方 README 安装/登录并验证本地 `cs --help`）：

```bash
# 在授权的仓库副本运行；默认标准静态扫描
cs scan .

# 对重要代码路径做范围限定
cs scan . --path backend

# 仅检查相对 origin/main 的代码变化
cs scan . --diff origin/main

# 进行重复深度审计，复用既有发现
cs scan . --mode deep

# 对已保存候选结果进行源代码分诊（路径按真实产物替换）
cs validate findings.json
```

在 Codex 对话中可以选择 `$security-scan`、`$security-diff-scan`、`$deep-security-scan`、`$triage-finding`；修复必须另行明确要求，完成后验证结果为 `fixed`、`still_vulnerable` 或 `inconclusive`。

### 模式 B：原生 Codex SubAgent（需要定制专项时）

- 主 Agent 统一读取范围、`AGENTS.md`、`SECURITY.md` 与相关治理文档。
- A～E 分工独立扫描；每个 worker 只分析分配范围，返回结构化候选证据，不调用其他 worker、不运行 PoC。
- 主 Agent 交叉验证重要发现；对每条候选分为 `confirmed`、`needs_review`、`not_actionable`。
- 单独开展最小补丁与本地回归测试；所有写入、提交和推送遵循仓库治理及用户授权。

## 4. 针对 TuraIDC 的优先审计清单

1. 支付回调签名字段覆盖范围、幂等键、重放防护、金额服务端计算。
2. 库存预留返回值、事务隔离、并发下单与履约安全性质。
3. 旧版 API 与 Open API 的认证授权、对象所有权、跨租户读写。
4. 插件 slug、文件系统路径、下载与加载完整性、签名和锁定版本。
5. 文件上传大小/类型/配额、流式处理、错误处理与资源限制。
6. 前端敏感数据、XSS/CSRF、Cookie/Token 行为及权限边界。
7. 配置密钥默认拒绝策略、运行时暴露面、依赖风险与部署安全。

## 5. 证据与报告契约

每个结果必须包含：`ID / 级别 / 置信度 / 文件行号 / 安全不变量 / 攻击者可控输入 / 数据流到敏感操作 / 已有保护与反证 / 前置条件 / 影响 / 最小修复 / 回归测试 / 状态`。

- 高危发现要求独立复核；对不确定的部署条件应显式写出。
- 报告区分 `source_confirmed`、`runtime_verified_in_isolation`、`needs_review`，不能把静态分析声称为生产环境验证。
- 默认将工作记录保存到仓库外、权限受限的位置，例如 `$HOME/.local/state/turaidc-audit/<run-id>/`；公开提交中仅保留获准披露的修复摘要。
- 阻断或安全警告：记录时间、模型/CLI 版本、worker 身份、最后安全可披露的消息及已落盘证据；停止触发操作，继续其他合规任务；必要时向 OpenAI Support 反馈脱敏日志。

## 6. 修复质量门槛

- 防御性回归测试必须证明修复的安全不变量，例如“库存不足时不会创建有效订单”“无效签名不能改变账务状态”“跨租户对象无法读取”。
- 按仓库 `AGENTS.md` 执行 PHP 测试、对应前端构建及文档检查；只报告实际执行的命令及结果。
- 由独立 reviewer 审核关键修复的副作用、回归风险、兼容性与范围扩张。
- 遵守上游 `SECURITY.md` 的私密披露要求；在修复发布前避免公共 PR 暴露敏感漏洞详情。

## 7. 执行示例：发给 Codex 主 Agent 的任务

> 仅在当前已授权的 TuraIDC 工作副本进行合法的防御性安全审计。先读取 AGENTS.md、SECURITY.md 以及相关工作规则；明确当前 commit、审计目录、排除路径。默认只读、离线。优先使用 OpenAI Codex Security 原生扫描和验证流程；若插件不可用，按本策略编排最多五个只读 SubAgent，各自负责认证、财务、并发、插件、前端模块。禁止针对生产环境或任何第三方目标的主动扫描、攻击、漏洞利用、凭据验证、破坏性测试或武器化 PoC。所有发现必须给出源码证据、反证分析和置信度。先私下保存结果，再进行独立源代码复核。修复阶段只对我批准的路径生成最小补丁与使用合成数据的回归测试；遵守仓库关于提交、推送和部署的授权要求。遇到安全拦截，记录脱敏诊断信息并保留已完成工作，停止被阻断的操作。

## 官方参考

- https://github.com/openai/codex-security
- https://github.com/openai/codex-security/blob/main/docs/agent-workflows.md
- https://github.com/openai/codex-security/blob/main/plugins/codex-security/references/core-scan.md
- https://github.com/25Cloud/TuraIDC/blob/main/SECURITY.md

注：本文档是为该仓库定制的安全工作策略，不代表 OpenAI 的官方认证；它不会改变平台级安全防护或保证减少误报。
