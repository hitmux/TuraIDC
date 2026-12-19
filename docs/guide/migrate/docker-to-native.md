# 从旧版 Docker 部署迁移到原生部署

本文面向曾使用旧版 `deploy/docker/`（Docker Compose / 1Panel 容器栈）运行 TuraIDC 的存量站点，提供不停机演练、停写切流与受控回滚的完整迁移方案。

> [!WARNING] 先备份，再拉代码
> **切勿在原 Docker 工作目录直接执行 `git pull`** 后立即重启容器。新版代码已移除 `deploy/docker/`，迁移前请先记录当前旧提交号（如 `git rev-parse HEAD`）并在独立新目录（例如 `/opt/turaidc`）完成原生环境搭建与预检，旧容器与数据卷保持冷备至少 7–14 天。

## 1. 迁移前准备与只读快照

### 1.1 记录旧提交与冻结回滚锚点

```bash
# 在旧 Docker 仓库目录记录当前提交 SHA，便于随时回退旧 compose 文件
cd /opt/turaidc-docker
git rev-parse HEAD > /root/turaidc-pre-native-commit.txt
```

如果已经误执行 `git pull` 导致 `deploy/docker/` 被删除，仍可直接从历史提交恢复旧编排文件，或直接使用下方 `docker exec` / `docker cp` 命令导出数据（无需依赖旧 `docker-compose.yml`）：

```bash
# 仅在误 pull 后需要找回旧 compose/备份脚本时执行
OLD_COMMIT=$(cat /root/turaidc-pre-native-commit.txt)
git archive "$OLD_COMMIT" deploy/docker | tar -x -C /tmp/turaidc-legacy-docker
```

### 1.2 在新目录搭建原生运行环境

参考 [裸机源码部署](../deploy/bare-metal.md) 或 [宝塔部署](../deploy/bt-panel.md)，在新目录（如 `/opt/turaidc`）准备好：

- Nginx + PHP 8.3/8.4 PHP-FPM + MySQL 8.0（或兼容 5.7.44）+ Redis 6+ + Node.js 20+
- 拉取新版仓库代码并执行 `composer install --no-dev --optimize-autoloader`、`php artisan app:doctor`
- 暂不启动原生 cron / systemd 定时任务，也不切换边缘反代流量

## 2. 停写导出 Docker 数据与密钥

选择业务低峰期进入维护窗口（预计 10–20 分钟），按以下顺序操作：

### 2.1 备份运行配置、排空队列并冻结容器写入

> [!IMPORTANT] 先备份 `.env`，再停止 `turaidc-app`
> 旧版 Docker 编排将 `/var/www/backend` 挂载为 `tmpfs`，停止容器后容器内 `/var/www/backend/.env` 会被销毁。请先从宿主机旧部署目录备份 `deploy/docker/.env`（或先在运行态 `docker cp`），再执行 `docker stop`。

```bash
TS=$(date +%Y%m%d-%H%M%S)
MIGRATE_DIR="/backup/turaidc-docker-to-native-$TS"
mkdir -p "$MIGRATE_DIR" && chmod 700 "$MIGRATE_DIR"

# 1) 在边缘 Nginx / SafeLine / Cloudflare 开启维护页，停止新订单与注册写入，
#    等待旧容器内 Redis 队列中的在途任务消费完毕
# 2) 先备份宿主机旧 .env（若曾使用旧版容器自动生成的密钥，也核对 storage/app/app.key）
cp /opt/turaidc-docker/deploy/docker/.env "$MIGRATE_DIR/docker.env"
chmod 600 "$MIGRATE_DIR/docker.env"
# 如需对照容器运行时展开后的 .env，必须在停止容器前执行：
docker cp turaidc-app:/var/www/backend/.env "$MIGRATE_DIR/backend.env" && chmod 600 "$MIGRATE_DIR/backend.env"

# 3) 停止旧应用与前端容器（保持 MySQL 容器在线以便导出）
docker stop turaidc-app turaidc-frontends
```

请将 `turaidc-app`、`turaidc-frontends`、`turaidc-mysql`、`turaidc-redis` 替换为实际容器名（可用 `docker ps -a` 确认）。

### 2.2 导出数据库与持久化文件

```bash
set -o pipefail

# 1) 导出一致性数据库快照（用 MYSQL_PWD 传密码，开启 pipefail 避免空包误判）
docker exec turaidc-mysql sh -c \
  'MYSQL_PWD="$MYSQL_PASSWORD" mysqldump --single-transaction --routines --triggers --set-gtid-purged=OFF -u"$MYSQL_USER" "$MYSQL_DATABASE"' \
  | gzip > "$MIGRATE_DIR/database.sql.gz"
gzip -t "$MIGRATE_DIR/database.sql.gz"
gunzip -c "$MIGRATE_DIR/database.sql.gz" | head -n 5 | grep -q "MySQL dump\|MariaDB dump"

# 2) 导出持久化卷目录：私有附件/日志归档、公网上传与媒体资源
docker cp turaidc-app:/var/www/backend/storage/app "$MIGRATE_DIR/storage-app"
docker cp turaidc-app:/var/www/backend/public/uploads "$MIGRATE_DIR/public-uploads"
docker cp turaidc-app:/var/www/backend/public/media "$MIGRATE_DIR/public-media"
```

> [!CAUTION] 严禁更换 `APP_KEY`
> `APP_KEY` 用于加解密数据库中的上游凭据、实名信息及签发内部令牌。原生 `backend/.env` **必须沿用旧容器中的同一个 `APP_KEY`**，否则既有加密字段将永久无法读取。

## 3. 导入原生环境并构建前端

### 3.1 导入数据库与持久化文件

```bash
# 1) 导入原生 MySQL（先建库）
mysql -u root -p -e "CREATE DATABASE IF NOT EXISTS turaidc CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
gunzip -c "$MIGRATE_DIR/database.sql.gz" | mysql -u root -p turaidc

# 2) 还原上传与私有目录并修正属主
cp -a "$MIGRATE_DIR/storage-app/." /opt/turaidc/backend/storage/app/
cp -a "$MIGRATE_DIR/public-uploads/." /opt/turaidc/backend/public/uploads/
cp -a "$MIGRATE_DIR/public-media/." /opt/turaidc/backend/public/media/
chown -R www-data:www-data /opt/turaidc/backend/storage /opt/turaidc/backend/bootstrap/cache \
  /opt/turaidc/backend/public/uploads /opt/turaidc/backend/public/media
```

### 3.2 迁移 `backend/.env` 关键差异项

将 `$MIGRATE_DIR/backend.env` 复制为 `/opt/turaidc/backend/.env`（权限 `600`），并核对以下必须从容器内部地址调整为原生地址的项：

| 配置项                           | 旧 Docker 值示例                     | 原生部署应调整为                                                                                               |
| -------------------------------- | ------------------------------------ | -------------------------------------------------------------------------------------------------------------- |
| `DB_HOST`                        | `mysql`（容器服务名）                | `127.0.0.1` 或本机/独立 MySQL 地址                                                                             |
| `REDIS_HOST`                     | `redis`（容器服务名）                | `127.0.0.1` 或本机/独立 Redis 地址                                                                             |
| `SEO_FRONTEND_SHELL_URL`         | `http://frontends:8081/index.html`   | **删除该变量**（默认读取同机 `file://.../frontend-user-v3-www/dist/index.html`；显式留空也会自动回退本地模板） |
| `TURAIDC_EXTERNAL_QUEUE_WORKER`  | `true`（容器内 Supervisor 常驻队列） | **`false` 或删除**（否则原生 `schedule:run` 会跳过 `queue:drain` 导致队列停摆）                                |
| `QUEUE_CONNECTION`               | `redis`                              | **`database`**（原生默认生产口径；停写前确认旧 Redis 队列已消费完毕）                                          |
| `SESSION_DRIVER`                 | `redis`                              | **`file`**（原生默认生产口径）                                                                                 |
| `TURAIDC_EXTERNAL_LIVENESS_LOOP` | `true` / 未配置                      | 使用独立 systemd timer 运行 `scheduler:liveness` 时设为 `true`                                                 |
| `APP_KEY`                        | 原值（或 `storage/app/app.key`）     | **保持原值不变**                                                                                               |
| `APP_URL` 等四个公开地址         | 原值                                 | 保持原值不变（协议统一、`APP_URL` 无路径、三前端互不相同）                                                     |

### 3.3 增量迁移、缓存重建与前端构建

```bash
cd /opt/turaidc/backend
php artisan migrate --force
php artisan optimize:clear
php artisan config:cache && php artisan route:cache

# 在仓库根以 backend/.env 为唯一真源构建三端独立 dist/
cd /opt/turaidc
pnpm install --frozen-lockfile --shamefully-hoist
pnpm run build:frontends
```

## 4. 启动原生服务、切流与验收

1. **配置原生 Nginx 与安全头**：参考 `deploy/nginx/backend-api.conf.example`、`deploy/nginx/frontend-csp-{www,console,admin}.conf` 与 [四端 Nginx 伪静态配置](../maintain/nginx-rules.md)，将四端分别指向 `backend/public` 与三端 `dist/`，并执行 `nginx -t && systemctl reload nginx`。
2. **启动调度、独立存活探针与 VNC Relay**：
   - 配置 `/etc/cron.d/turaidc`（每分钟 `schedule:run`）
   - 按 [裸机源码部署 - 独立调度存活探针](../deploy/bare-metal.md) 启用 `turaidc-scheduler-liveness.timer` 并设置 `TURAIDC_EXTERNAL_LIVENESS_LOOP=true`
   - 启动 `turaidc-vnc-relay.service`（如需 VNC）
3. **本机就绪检查与切流**：先执行一次 `php artisan schedule:run` 写入初始心跳（或等待 cron 首次触发），再校验接口：

```bash
# HTTP 站点（如裸机 80 端口配置）
curl -s -H "Host: api.example.com" http://127.0.0.1/api/health
curl -s -H "Host: api.example.com" http://127.0.0.1/api/ready

# 仅监听 443 HTTPS 站点（如使用 deploy/nginx/backend-api.conf.example）
curl -sk --resolve api.example.com:443:127.0.0.1 https://api.example.com/api/ready
```

4. **运行配置预检与线上冒烟**：
   - 无论四独立域名还是单域名子路径 HTTPS 部署，均执行 `node backend/scripts/production_preflight.mjs --env backend/.env --nginx-conf /etc/nginx/sites-enabled/<api站点配置>` 统一核对生产环境变量、Cookie/CORS 策略及实际 PHP-FPM socket；
   - 解除维护页前记录切流锚点时间（`date '+%Y-%m-%d %H:%M:%S' > /root/turaidc-cutover-at.txt`），再切换边缘反代（Nginx / SafeLine / Cloudflare）指向原生站点并解除维护页；
   - 验证官网 SEO、登录注册、既有订单/账单查询、附件下载、支付回调与 VNC 控制台；
   - 接入 `backend/scripts/backup_mysql.sh` 定时备份数据库，并定期同步 `backend/.env`、`storage/app/private/`、`public/uploads/`、`public/media/` 到异地。

## 5. 受控回滚方案（禁止丢弃已入账交易）

> [!CAUTION] 严禁在已产生新交易后直接拉起旧库恢复业务
> 新旧环境使用独立数据库。一旦解除维护页并产生支付、充值、退款、订单或上游开通写入，**绝对禁止**直接启动旧 Docker 容器恢复流量再事后人工补单——否则会导致新入账资金与订单从线上库消失、新旧库自增 ID 冲突，并触发旧调度对已处理账单或上游服务重复扣款、重复开通。

回滚前必须按是否已产生外部写入区分两条路径：

### 5.1 场景 A：尚未解除维护页（确认零新增业务写入）

若仅在本机或内网验证阶段发现阻塞，边缘维护页尚未解除且原生库无任何新增业务写入：

1. **停止原生写入入口**：注释 `/etc/cron.d/turaidc`，停止 `turaidc-scheduler-liveness.timer`、`turaidc-vnc-relay` 与 `php8.4-fpm`。
2. **确认零业务增量**：对照切流前备份确认 `orders`、`invoices`、`payments`、`payment_callbacks`、`recharge_records`、`refunds`、`account_transactions`、`services`、`service_provision_attempts`、`tickets` 无新增或变更记录。
3. **恢复旧 Docker 容器与上游**：

```bash
# 如旧栈同时容器化运行了 Redis，一并包含 turaidc-redis
docker start turaidc-mysql turaidc-redis turaidc-app turaidc-frontends
```

- 若曾清理容器但保留了数据卷，从步骤 1.1 保存的 `/tmp/turaidc-legacy-docker/deploy/docker`（或 `git checkout "$OLD_COMMIT"`）重新执行 `docker compose up -d`。
- 将边缘反代指回旧容器端口，确认 `/api/health` 与 `/api/ready` 通过后解除维护页。

### 5.2 场景 B：已解除维护页并产生线上流量/交易（一致性回滚门禁）

一旦切流后对外放开过流量，**必须完成以下全部五步门禁后才允许恢复业务**：

1. **立即冻结双端写入（保持维护页开启）**：
   - 边缘 Nginx / SafeLine / Cloudflare 立即切回维护页，阻断新的下单、充值与用户写入；
   - 停止原生端全部写进程：注释 `/etc/cron.d/turaidc`，执行 `systemctl stop turaidc-scheduler-liveness.timer turaidc-vnc-relay php8.4-fpm`（PHP 8.3 环境为 `php8.3-fpm`），并确认原生 MySQL 无活跃写事务（`SHOW PROCESSLIST`）；
   - 确保旧 Docker 的 `turaidc-app`、`turaidc-frontends` 与旧调度保持**停止状态**，禁止双活写入。
2. **双端全量取证备份与结构兼容性评估**：
   - 对冻结后的原生 MySQL 与旧 Docker MySQL 各自导出完整快照留证（含 `sha256sum`）；
   - 比对双端 `migrations` 表：若原生环境已执行了旧版容器代码无法兼容的表结构/数据迁移，**禁止直接将新库覆盖回旧代码**，应在维护页下优先向前修复（roll-forward），或在隔离库验证降级脚本无损后再继续。
3. **增量数据同步与持久化文件回灌**：
   - 在确认旧代码与当前表结构兼容的前提下，以**冻结后的原生库为最新真源**（而非丢弃原生数据），将原生全量一致性快照导入旧 Docker MySQL（先在隔离库导入校验表数与关键资金行数一致后再覆盖旧库）；
   - 将切流窗口内新增或变更的 `/opt/turaidc/backend/storage/app/`、`public/uploads/`、`public/media/` 同步回旧容器数据卷；
   - 清理旧容器 Redis 中的过期缓存与历史队列键（`FLUSHDB`），避免回切后读到陈旧缓存或重放迁移前队列。
4. **支付对账与任务幂等性检查（放行前必检）**：
   - **支付与资金对账**：以 `/root/turaidc-cutover-at.txt` 为起点，逐笔核对 `payments`、`payment_callbacks`、`recharge_records`、`refunds`、`invoices`、`orders`、`account_transactions` 与 `user_accounts` 余额变更，并与支付宝/微信等支付渠道后台流水双向比对，确认每一笔已扣款交易均已闭环且无重复入账；
   - **上游任务幂等性检查**：检查 `jobs`、`failed_jobs`、`service_provision_attempts`、`service_upstream_bindings`、`services` 与 `schedule_task_runs`，确认切流期间已向外部供应商发起的开通、续费、暂停或终止任务已标记终态或去重，不会在旧容器启动后被旧调度重复执行。
5. **受控恢复旧栈流量**：
   - 仅当双端数据一致、支付对账全部闭环且任务幂等性核验通过后，再启动旧 Docker 容器；
   - 验证旧栈 `/api/health` 与 `/api/ready`，在维护页内抽检切流窗口期间的新订单、账单与用户余额完全存在且数值准确；
   - 将边缘反代指回旧容器并解除维护页，同时保留原生库冻结快照与完整对账记录。

## 关联文档

- [裸机源码部署](../deploy/bare-metal.md)：无面板原生服务与独立存活探针配置。
- [宝塔部署](../deploy/bt-panel.md)：宝塔面板建站与伪静态配置。
- [备份与恢复](../maintain/backup.md)：原生 MySQL 备份脚本与文件恢复演练。
- [部署与调度指南](../deploy/scheduling.md)：调度、队列与受信代理契约。
