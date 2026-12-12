# 从旧版 Docker 部署迁移到原生部署

本文面向曾使用旧版 `deploy/docker/`（Docker Compose / 1Panel 容器栈）运行 TuraIDC 的存量站点，提供不停机演练、停写切流与秒级回滚的完整迁移方案。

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

| 配置项                           | 旧 Docker 值示例                     | 原生部署应调整为                                                                |
| -------------------------------- | ------------------------------------ | ------------------------------------------------------------------------------- |
| `DB_HOST`                        | `mysql`（容器服务名）                | `127.0.0.1` 或本机/独立 MySQL 地址                                              |
| `REDIS_HOST`                     | `redis`（容器服务名）                | `127.0.0.1` 或本机/独立 Redis 地址                                              |
| `SEO_FRONTEND_SHELL_URL`         | `http://frontends:8081/index.html`   | 留空（默认读取同机 `file://.../frontend-user-v3-www/dist/index.html`）          |
| `TURAIDC_EXTERNAL_QUEUE_WORKER`  | `true`（容器内 Supervisor 常驻队列） | **`false` 或删除**（否则原生 `schedule:run` 会跳过 `queue:drain` 导致队列停摆） |
| `QUEUE_CONNECTION`               | `redis`                              | **`database`**（原生默认生产口径；停写前确认旧 Redis 队列已消费完毕）           |
| `SESSION_DRIVER`                 | `redis`                              | **`file`**（原生默认生产口径）                                                  |
| `TURAIDC_EXTERNAL_LIVENESS_LOOP` | `true` / 未配置                      | 使用独立 systemd timer 运行 `scheduler:liveness` 时设为 `true`                  |
| `APP_KEY`                        | 原值（或 `storage/app/app.key`）     | **保持原值不变**                                                                |
| `APP_URL` 等四个公开地址         | 原值                                 | 保持原值不变（协议统一、`APP_URL` 无路径、三前端互不相同）                      |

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

1. **配置原生 Nginx 与安全头**：参考 `deploy/nginx/backend-api.conf.example`、`deploy/nginx/frontend-csp.conf` 与 [四端 Nginx 伪静态配置](../maintain/nginx-rules.md)，将四端分别指向 `backend/public` 与三端 `dist/`，并执行 `nginx -t && systemctl reload nginx`。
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
   - 四独立域名 HTTPS 部署执行 `node backend/scripts/production_preflight.mjs --env backend/.env` 核对生产环境变量与安全约束（单域名子路径部署可用 `pnpm run build:frontends -- --dry-run` 与 `php artisan app:doctor` 核对）；
   - 切换边缘反代（Nginx / SafeLine / Cloudflare）指向原生站点并解除维护页；
   - 验证官网 SEO、登录注册、既有订单/账单查询、附件下载、支付回调与 VNC 控制台；
   - 接入 `backend/scripts/backup_mysql.sh` 定时备份数据库，并定期同步 `backend/.env`、`storage/app/private/`、`public/uploads/`、`public/media/` 到异地。

## 5. 可执行回滚路径（< 3 分钟）

若切流后发现严重阻塞（支付入账异常、核心登录/开通过障、加密字段解密失败等）且短时间无法定位修复，按以下顺序立刻回滚至旧 Docker 栈：

1. **开启维护页并停止原生调度**：
   - 在边缘反代切回维护页；
   - 暂停原生 cron（注释 `/etc/cron.d/turaidc`）与 `systemctl stop turaidc-scheduler-liveness.timer turaidc-vnc-relay`。
2. **拉起未改动的旧 Docker 容器**：
   - 因为步骤 2 仅停止了旧容器且未删除其数据卷，直接执行：

```bash
# 如旧栈同时容器化运行了 Redis，一并包含 turaidc-redis
docker start turaidc-mysql turaidc-redis turaidc-app turaidc-frontends
```

- 若曾清理容器但保留了数据卷，从步骤 1.1 保存的 `/tmp/turaidc-legacy-docker/deploy/docker`（或 `git checkout "$OLD_COMMIT"`）重新执行 `docker compose up -d`。

3. **切回边缘上游并解除维护页**：
   - 将边缘 Nginx / SafeLine 上游重新指向旧容器监听端口；
   - 验证旧容器 `/api/health` 与 `/api/ready` 正常后解除维护页。
4. **保留原生现场用于事后对账**：
   - 完整保留原生 MySQL 库与日志，对切流窗口内产生的新订单/支付流水人工核对补偿后再安排二次迁移。

## 关联文档

- [裸机源码部署](../deploy/bare-metal.md)：无面板原生服务与独立存活探针配置。
- [宝塔部署](../deploy/bt-panel.md)：宝塔面板建站与伪静态配置。
- [备份与恢复](../maintain/backup.md)：原生 MySQL 备份脚本与文件恢复演练。
- [部署与调度指南](../deploy/scheduling.md)：调度、队列与受信代理契约。
