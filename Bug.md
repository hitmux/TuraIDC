# TuraIDC 安全整改回归问题清单

本清单核对两份带具体问题的评审，以及随后通过的控制台夹具评审。源码基线为 `04621614`，分支为 `fix/security-audit-20261117`。原审计 A1–A14、B1–B11、C1–C3 的 28 项记录与外部验收继续见[历史基线](docs/internal/fix-records/2026-11-17-security-audit-baseline.md)和[长期执行计划](docs/internal/execution-plans/active/security-audit-remediation-2026-11-17.md)。

## 1. 结论与证据

- 23 条原评审意见逐项登记，其中 18 条待修或部分落实，另 5 条按现有控制或替代契约继续验收。P1/P2 沿用原评审优先级。实施与验收详见 [Plan.md](Plan.md)。
- **待修**表示当前代码仍有缺口。**部分落实**表示已有控制，但仍需明确数据或控制流边界。**已有控制**表示当前源码已有对应防护，保留验收项。**契约已变**表示当前交付路径已替代旧评审所述入口。
- 除特别注明，证据为本轮源码、配置或测试读审。前端 Nginx DNS 错误和调度锁残留已在当前基线复核。旧后端 PID 权限来自原评审。资金错入账、凭据泄露和生产故障只作为相应前提下的影响评估。
- `04621614` 修正实例详情 API 夹具、面板 UTF-8 响应及表单动作顺序。该提交的评审报告记录 4 项定向桌面 E2E、文档校验及 7 项 Actions 任务通过。该记录覆盖夹具变更与所列 CI，发布镜像、对端和生产验收各有独立证据要求。

## 2. 早期评审的 14 条意见

### R1-01 · P1 · 待修 · 前端镜像构建时解析 Compose 服务名

- **当前证据**：前端 Dockerfile 在 `USER nginx` 前执行 `RUN nginx -t`。站点配置含静态 `proxy_pass http://app:8080`，`app` 由 Compose 运行网络提供。本轮在 Dockerfile 固定的 Nginx 基础镜像中用当前站点配置执行隔离检查，再次观察到 `host not found in upstream "app"`。
- **影响**：独立构建环境无法解析 `app` 时前端镜像构建中止。保留构建期 root 检查时还要核对前端自己的 PID 文件。动态 URI 的 SEO 路由也要在运行网络中独立验证。
- **期望**：镜像能在无 Compose DNS 的构建环境产出，真实运行用户能在 Compose 中通过配置自检、启动并转发 SEO 请求。[Dockerfile](deploy/docker/frontends/Dockerfile#L79) · [站点配置](deploy/docker/frontends/nginx-default.conf#L43)

### R1-02 · P1 · 已有控制 · 后端 Nginx PID 文件归属

- **当前证据**：原评审观察到构建检查以 root 创建 `/tmp/nginx.pid`。当前 Dockerfile 已在 `nginx -t` 成功后删除该文件，入口最终以 `www-data` 启动 Supervisor。
- **期望**：后续同提交镜像冷启动、重启及健康检查保留运行用户和 PID 可写证据。[后端 Dockerfile](deploy/docker/backend/Dockerfile#L149) · [入口脚本](deploy/docker/backend/entrypoint.sh#L274)

### R1-03 · P1 · 已有控制 · 支付宝非成功业务码与验签失败

- **当前证据**：`query()` 已拒绝缺失或不等于字符串 `10000` 的业务码，验签失败也直接抛错。此前非成功响应仍向入账层返回成功状态的分支已封闭。
- **期望**：回归覆盖异常或缺失业务码、缺签、错签和无公钥。签名节点与账务字段的来源约束见 R1-04。[支付宝查询](backend/plugins/gateways/ali_pay/lib/AlipayClient.php#L235)

### R1-04 · P1 · 部分落实 · 支付宝账务字段从验签节点派生

- **当前证据**：旧的首个同名片段查找已替换为根对象节点提取和重复键拒绝。当前 `request()` 仍独立解析整份响应，必要时走字符集转换。签名代码从原始字节中提取节点，`query()` 则从整份响应解析结果读取状态、订单号与金额。
- **影响**：旧评审描述的重复顶层键被当前扫描器拦截。两条解码路径仍要求调用方依赖隐含的一致性，后续解析器或字符集调整容易破坏这个约束。
- **期望**：只有唯一、结构明确且验签成功的业务节点能产出账务字段，保留原字节验签和现有正反向覆盖。[响应处理](backend/plugins/gateways/ali_pay/lib/AlipayClient.php#L388) · [验签及节点提取](backend/plugins/gateways/ali_pay/lib/AlipayClient.php#L434)

### R1-05 · P1 · 待修 · 魔方协议前缀缺少认证附件上传

- **当前证据**：内置 `ZjmfFinanceTransport::uploadTicketAttachment()` 使用供应商基础地址拼接 `/upload_image`，携带 JWT，之后才可创建或回复工单。文档规定基础路径为 `/api/v2/zjmf`。该路由组只保留建单、回复等入口，根路径另有受限兼容上传。
- **影响**：两个 TuraIDC 实例按文档对接时，含附件的工单链路会在附件上传阶段失败。若直接挂回原上传方法，它返回的私有文件引用与建单、回复的资产解析规则也不一致，附件仍可能被忽略。[旧上传处理](backend/app/Services/ZjmfUpstream/PushService.php#L168) · [附件消费](backend/app/Services/ZjmfUpstream/ZjmfUpstreamTicketService.php#L165) · [资产路径规则](backend/app/Support/SecureAsset.php#L11)
- **期望**：在原前缀提供统一 JWT 认证、限流和文件约束的入口，核对附件归属及最终 `savename` 使用。[路由组](backend/routes/v2-zjmf-upstream.php#L106) · [内置客户端](backend/plugins/servers/zjmf_finance/lib/ZjmfFinanceTransport.php#L544) · [协议文档](docs/develop/integrations/zjmf-upstream-api.md)

### R1-06 · P1 · 已有控制 · 下游推送解析结果的公网分类

- **当前证据**：`OutboundEndpointPolicy` 已把解析到的地址逐一交给 `PublicIpPolicy`。后者将 IPv4 映射或兼容 IPv6 形式归一后分类，排除共享地址空间等范围。当前推送调用该策略。域名解析含 A/AAAA 查询及无结果时的 IPv4 回退。
- **期望**：保留混合 A/AAAA、共享地址、嵌入地址和解析失败的回归。地址分类与真实连接固定分别验收，连接缺口见 R1-07。[地址准入](backend/app/Support/OutboundEndpointPolicy.php#L58) · [公网分类](backend/app/Support/PublicIpPolicy.php#L10)

### R1-07 · P2 · 待修 · 下游推送可能由环境代理决定连接目标

- **当前证据**：`ZjmfDownstreamPushService::send()` 设置禁止跳转和 `CURLOPT_RESOLVE`，缺少显式禁代理和必需 cURL 能力验证。共享策略已有 `proxy => ''` 选项，此调用未采用。
- **影响**：部署存在环境代理时，应用审批的解析结果无法保证等于代理连接的接收方。触及可能携带连接凭据的状态推送。
- **期望**：实际连接使用经校验的地址，无法保证固定目标时拒绝发送。保留 HTTPS 要求。[推送请求](backend/app/Services/ZjmfUpstream/ZjmfDownstreamPushService.php#L170) · [共享选项](backend/app/Support/OutboundEndpointPolicy.php#L18)

### R1-08 · P2 · 已有控制 · 调度按自然分钟触发与独立看门狗

- **当前证据**：循环按 epoch 分钟槽触发，Supervisor 分别运行 `schedule` 与 `liveness` 两个模式，二者使用独立锁。原来的命令完成后固定再睡 60 秒、共用循环执行两个命令的情况已变化。
- **期望**：继续验证分钟换槽、长任务不补发旧分钟、看门狗独立和停止；进程退出后的锁归属见 R2-02。[调度循环](deploy/docker/backend/scheduler-loop.sh#L7) · [Supervisor](deploy/docker/backend/supervisord.conf#L30)

### R1-09 · P2 · 待修 · VNC 查看器拒绝合法独立 API 域名或端口

- **当前证据**：后端生成 `api_base`，控制台本身使用独立部署配置。静态查看器只放行同源、推导出的默认端口同级 API 主机，以及 loopback 开发例外。查看器归一化并使用所接受的 origin。
- **影响**：配置独立 API 域名或非标准 HTTPS 端口的站点可能正常使用控制台，却无法通过查看器访问正确的令牌交换入口。另经源码核对，换票后构建 relay 连接时，当前查询参数优先于换票结果，修订查看器时需一并明确该信任边界。
- **期望**：以可信部署配置中准确的 scheme、host、port 校验，覆盖正常换取令牌和不受信配置时的零请求、零 WebSocket。[查看器](frontend-user-v4-console/public/vnc/vnc.html#L841) · [后端生成链接](backend/app/Services/ClientServiceConsole/ServiceVncService.php#L110) · [部署配置](docs/guide/deploy/docker-1panel.md)

### R1-10 · P2 · 待修 · Redis 故障妨碍就绪探针返回分项

- **当前证据**：`/api/ready` 先经过 `throttle:health-ready`。限流与默认 Redis 缓存存在依赖，限流在控制器前读取或写入失败时，`ProductionReadinessService` 没有机会执行被探测缓存的分项判断。
- **影响**：Redis 故障时调用方可能收到通用异常而失去契约中的 `503` 与 `data.checks.cache=false`。
- **期望**：限流依赖与 Redis 探测隔离，故障仍能返回分项结果，连续请求仍有适当节流。[路由](backend/routes/api.php#L37) · [限流定义](backend/app/Providers/AppServiceProvider.php#L202) · [缓存默认配置](backend/config/cache.php#L4)

### R1-11 · P2 · 待修 · URL 令牌清理使已有会话退出

- **当前证据**：官网路由守卫只读取 `_token` 的单值或数组首项。当该项是非空字符串时，守卫调用 `removeToken()`，未比对会话来源。空值或首项为空的重复参数可跳过剥离。
- **影响**：老收藏或转发链接可能清除正在使用的会话。父域 Cookie 共享时影响同一会话的控制台。
- **期望**：清理 URL 兼容参数并保留 path、其他 query、hash、现有有效会话。保留任何需要清退的旧状态前应有来源证据。[官网守卫](frontend-user-v3-www/src/app/router/guards.ts#L10)

### R1-12 · P2 · 待修 · 非法 CIDR 前缀可能扩大 legacy 白名单

- **当前证据**：legacy 开关开启后，来源使用 `IpAllowlistMatcher`。匹配器在校验前缀语法前强制转换为整数，非法前缀可能产生有效掩码长度。来源校验后仍有独立签名校验。
- **影响**：配置误填可能削弱来源约束，启用 legacy 的部署受影响。该路径仍受其他认证条件限制。
- **期望**：非法前缀一律不匹配，IPv4/IPv6 正确前缀与其它调用方继续回归。[匹配器](backend/app/Support/IpAllowlistMatcher.php#L42) · [legacy 中间件](backend/app/Http/Middleware/VerifyTicketUpstreamCallbackSignature.php#L52)

### R1-13 · P2 · 契约已变 · 不可变镜像的部署引用

- **当前证据**：当时的评审指出验证完整 SHA 标签、实际发布短 SHA 的差异。当前工作流已无原验证步骤，发布仍产生默认 SHA 标签，但生产 Compose 使用发布清单的双镜像 digest，当前部署文档也要求填写 digest。
- **期望**：验收对象应为同提交 CI 与双镜像可拉取的 digest、生成的发布清单，以及部署读取的确切引用。短 SHA 标签仅在仍有明确消费方时进入新验收范围。[镜像工作流](.github/workflows/docker-image.yml#L122) · [发布清单](.github/workflows/docker-image.yml#L223) · [部署说明](deploy/docker/README.md#L15)

### R1-14 · P2 · 待修 · 官网 EdgeOne 构建 Node 版本

- **当前证据**：官网 `edgeone.json` 使用 `22.23.4`，该版本符合项目 `engines` 下限，却未列入平台公布的预装清单。平台将使用未列出版本描述为可能构建失败。
- **影响**：EdgeOne Pages 是否能获取这版运行时尚未确认。通用 CI 能下载并使用该版本无法证明 EdgeOne 构建结果。
- **期望**：选择预装且通过锁文件依赖校验的版本，最终以同提交 EdgeOne 构建及静态产物验证为准。[官网配置](site-web/edgeone.json#L5) · [项目版本约束](site-web/package.json) · [EdgeOne 官方版本说明](https://pages.edgeone.ai/document/edgeone-json#nodeVersion)

## 3. 后续评审的 9 条意见

### R2-01 · P1 · 待修 · Bridge 密码登录与改密竞态

- **当前证据**：普通登录在用户行锁内重新验密。Bridge 删除普通登录产生的内部 token 后，重新读取用户并用当时的密码哈希派生 JWT 凭据绑定。
- **关联路径**：普通登录按锁外判定安排迁移密码重哈希，响应后只按用户 ID 更新密码。若将来有通过 bcrypt 前置限制、且要求重哈希的验证器，该分支可能覆盖较新的密码。当前已核实的迁移验证器仅接受非 bcrypt 旧格式，本条为条件性缺口。
- **影响**：若改密在两次读取之间提交，旧密码成功校验的请求可能签出绑定到新版本的 JWT。调用方须满足 API 审批条件，受保护入口逐请求使用当前版本校验。
- **期望**：签发凭据绑定到实际验证过的版本，确保轮换后的入口拒绝旧凭据，并保护密码迁移回写。保留普通站内登录及独立 API 凭据流程。[普通登录事务](backend/app/Services/Auth/AuthService.php#L64) · [登录后写入](backend/app/Services/Auth/AuthService.php#L1041) · [Bridge 登录](backend/plugins/addons/zjmf_bridge/logic/ZjmfBridge.php#L174)

### R2-02 · P1 · 待修 · 调度进程退出后后台任务仍占用锁

- **当前证据**：循环在 FD 9 上持有 `flock`，启动 `timeout … artisan` 时未关闭该描述符。本轮用最长存活 20 秒的合成后台任务复核，主循环收到 TERM 后以 0 退出，后台任务存活时非阻塞锁仍不可取得。现有调度测试通过，其任务立即退出。
- **影响**：在同一个容器重启调度循环时，存活后台任务可能拖过 Supervisor 重试窗口，使调度进入 `FATAL` 并暂停周期任务和队列消费。
- **期望**：调度子进程与后代不持有循环锁。仍有后台任务时新循环可取得锁，同时两个并行循环仍互斥。[循环锁与启动](deploy/docker/backend/scheduler-loop.sh#L13) · [合成时钟现有测试](deploy/docker/scheduler_test.py)

### R2-03 · P2 · 待修 · 明确不限量的库存未回写

- **当前证据**：定时库存同步拿到非空上游库存后调用结构化写入。若值为负数，`resolveLiveStockValue()` 保留现有非负本地库存。同时部分供货方取数逻辑可能把缺少库存控制字段解释为不限量。
- **影响**：上游明确转不限量时，本地已售罄商品可能持续显示 0 并无法下单。直接接受所有负数又会把未知或异常状态误当成不限量。
- **期望**：上游明确不限量、有效有限库存与取值未知具有独立语义，保留行锁和在途预留约束。[库存值决策](backend/app/Services/ProductCatalog/ProductSyncService.php#L1758) · [结构化写入](backend/app/Services/ProductCatalog/ProductSyncService.php#L2744)

### R2-04 · P2 · 待修 · 易支付轮询发送无效上游查单

- **当前证据**：待支付账单与充值走网关查询入口。易支付 `query()` 发出包含商户凭据的查询后，失败码抛错，成功码同样因缺可信响应协议抛错。
- **影响**：二维码等待阶段反复发出无有效结果的上游请求并可能重复报错，已验签回调的入账能力仍独立存在。
- **期望**：账单和充值轮询基于本地回调处理状态，在等待时稳定返回可识别状态，缺可信响应协议期间不发易支付查单请求。[易支付查询](backend/plugins/gateways/epay/lib/EpayClient.php#L168) · [账单状态](backend/app/Services/Finance/PaymentService.php#L2101) · [充值状态](backend/app/Services/Finance/PaymentService.php#L769)

### R2-05 · P2 · 待修 · 管理端可提交过期审批决定

- **当前证据**：状态接口已返回 `version`，管理端只提交 `decision`。服务在行锁内检查当前 `pending` 或 `approved`，未比较审批页读到的申请代次。
- **影响**：原申请已被拒、用户以不同用途重申后，旧页面的审批可能落到新申请。陈旧撤销也可能作用于后续获批的代次。
- **期望**：旧版本提交返回 409，刷新后要人工重新确认，冲突无资格、凭据或审批副作用。[审批服务](backend/app/Services/OpenApi/ApiAccessService.php#L16) · [请求契约](backend/app/Http/Requests/Admin/V2/ApiAccessReviewRequest.php) · [审批面板](frontend-admin-v3/src/pages/users/detail/ApiAccessPanel.vue#L88)

### R2-06 · P2 · 待修 · 工单 v2 在旧 URL 重签重试时事件标识不稳定

- **当前证据**：魔方 v2 可进入旧回调 URL。服务先按旧路径判断 `legacy`，当缺少 `event_id` 和 `rid` 时使用 `rand_str` 派生业务 ID。现代 URL 使用另一套 HMAC 认证，缺 ID 时另有按正文与附件派生的兜底。
- **影响**：合法重试重新签名后 nonce 和随机串可变。旧路径可能重复写回复及通知。现代入口的内容摘要可能把同正文、同附件的独立回复当作同一事件。
- **期望**：事件标识由实际验签的协议和已确认的稳定字段决定。分别验收旧 URL 的魔方 v2 与新版 URL 自有 HMAC 的重试、并发、事件冲突、附件及通知次数。[控制器协议入口](backend/app/Http/Controllers/Client/V2/TicketUpstreamCallbackController.php#L24) · [事件处理](backend/app/Services/Ticket/TicketUpstreamCallbackService.php#L71)

### R2-07 · P2 · 待修 · 库存浏览的快照回写错误穿透

- **当前证据**：浏览接口使用可用的上游缓存库存时也可能注册快照回写。无外层事务时 `afterCommit` 立即执行，其中有查预留、商品行锁及持久化，回写异常未隔离。
- **影响**：浏览已有足够数据回答时，快照锁失败或写入失败仍可让 `/stock` 返回 500。下单业务还必须严格判断当前库存。
- **期望**：浏览侧可用结果不被可选回写阻断，保留可观测性与下单路径的严格拒绝。[库存入口](backend/app/Services/ProductCatalog/ProductSyncService.php#L1131) · [快照回写](backend/app/Services/ProductCatalog/ProductSyncService.php#L1447)

### R2-08 · P2 · 待修 · 地址固定的 multipart 覆盖 HTTP 中间件栈

- **当前证据**：附件客户端设置 `setHandler(new CurlHandler)` 并调用 `withOptions()`，准备阶段还把裸 handler 放进 options。请求级 handler 可覆盖 Laravel 构建的 Guzzle 中间件栈。
- **影响**：地址固定的 multipart 可能跳过请求体准备及测试拦截，导致上传行为异常或原打算拦截的测试请求接触网络。
- **期望**：正常中间件链参与请求构建，在地址固定且启用测试拦截时既能正确记录 multipart，又可阻止真实出网。继续固定目标及禁跳转、禁代理。[准备阶段](backend/app/Services/Upstream/Drivers/HostingPanelApi/HostingPanelApiTransport.php#L1202) · [multipart 调用](backend/plugins/servers/zjmf_finance/lib/ZjmfFinanceTransport.php#L567)

### R2-09 · P2 · 待修 · 日志丢失供应商与调度任务标识

- **当前证据**：`SecretLogData` 的敏感字段模式匹配 `key`，现有例外缺少 `provider_key` 和 `task_key`。
- **影响**：日志难以定位失败的供应商或调度任务。缺指纹密钥时这些普通标识还会变成同一占位符。
- **期望**：保留这两个普通业务字段原值及可检索性。实际秘密原文不进入日志和异常链。[日志字段过滤](backend/app/Support/SecretLogData.php#L32)

## 4. 待验收范围

- 本页保留代码状态与原评审观察。Docker 冷启动、代理环境、回调协议、EdgeOne 构建及数据库并发各需对应的集成证据。
- 本页与历史 28 项可以关联，但编号和完成状态独立。共享上游库存池与乱序快照、真实旧备份、未确认主动查单协议及发布者验签的既有决策，继续由[长期计划](docs/internal/execution-plans/active/security-audit-remediation-2026-11-17.md)跟踪。
