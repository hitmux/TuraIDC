---
source: guide/migrate/docker-to-native.md
sourceHash: dffa191b922a47c38dcfdb729a1f2a416a7de67ab4b34218dabadc2fff3dadb5
generated: zh-tw
---

<!-- 本檔案由 docs-i18n.mjs trad zh-tw 從 docs/guide/migrate/docker-to-native.md 產生，請勿手動編輯。 -->
# 從舊版 Docker 部署遷移到原生部署

本文面向曾使用舊版 `deploy/docker/`（Docker Compose / 1Panel 容器棧）執行 TuraIDC 的存量站點，提供不停機演練、停寫切流與秒級回滾的完整遷移方案。

> [!WARNING] 先備份，再拉程式碼
> **切勿在原 Docker 工作目錄直接執行 `git pull`** 後立即重啟容器。新版程式碼已移除 `deploy/docker/`，遷移前請先記錄當前舊提交號（如 `git rev-parse HEAD`）並在獨立新目錄（例如 `/opt/turaidc`）完成原生環境搭建與預檢，舊容器與資料卷保持冷備至少 7–14 天。

## 1. 遷移前準備與只讀快照

### 1.1 記錄舊提交與凍結回滾錨點

```bash
# 在旧 Docker 仓库目录记录当前提交 SHA，便于随时回退旧 compose 文件
cd /opt/turaidc-docker
git rev-parse HEAD > /root/turaidc-pre-native-commit.txt
```

如果已經誤執行 `git pull` 導致 `deploy/docker/` 被刪除，仍可直接從歷史提交恢復舊編排檔案，或直接使用下方 `docker exec` / `docker cp` 命令匯出資料（無需依賴舊 `docker-compose.yml`）：

```bash
# 仅在误 pull 后需要找回旧 compose/备份脚本时执行
OLD_COMMIT=$(cat /root/turaidc-pre-native-commit.txt)
git archive "$OLD_COMMIT" deploy/docker | tar -x -C /tmp/turaidc-legacy-docker
```

### 1.2 在新目錄搭建原生執行環境

參考 [裸機原始碼部署](../deploy/bare-metal.md) 或 [寶塔部署](../deploy/bt-panel.md)，在新目錄（如 `/opt/turaidc`）準備好：

- Nginx + PHP 8.3/8.4 PHP-FPM + MySQL 8.0（或相容 5.7.44）+ Redis 6+ + Node.js 20+
- 拉取新版倉庫程式碼並執行 `composer install --no-dev --optimize-autoloader`、`php artisan app:doctor`
- 暫不啟動原生 cron / systemd 定時任務，也不切換邊緣反代流量

## 2. 停寫匯出 Docker 資料與金鑰

選擇業務低峰期進入維護視窗（預計 10–20 分鐘），按以下順序操作：

### 2.1 備份執行配置、排空佇列並凍結容器寫入

> [!IMPORTANT] 先備份 `.env`，再停止 `turaidc-app`
> 舊版 Docker 編排將 `/var/www/backend` 掛載為 `tmpfs`，停止容器後容器內 `/var/www/backend/.env` 會被銷燬。請先從宿主機舊部署目錄備份 `deploy/docker/.env`（或先在執行態 `docker cp`），再執行 `docker stop`。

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

請將 `turaidc-app`、`turaidc-frontends`、`turaidc-mysql`、`turaidc-redis` 替換為實際容器名（可用 `docker ps -a` 確認）。

### 2.2 匯出資料庫與持久化檔案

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

> [!CAUTION] 嚴禁更換 `APP_KEY`
> `APP_KEY` 用於加解密資料庫中的上游憑據、實名資訊及簽發內部令牌。原生 `backend/.env` **必須沿用舊容器中的同一個 `APP_KEY`**，否則既有加密欄位將永久無法讀取。

## 3. 匯入原生環境並構建前端

### 3.1 匯入資料庫與持久化檔案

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

### 3.2 遷移 `backend/.env` 關鍵差異項

將 `$MIGRATE_DIR/backend.env` 複製為 `/opt/turaidc/backend/.env`（許可權 `600`），並核對以下必須從容器內部地址調整為原生地址的項：

| 配置項                           | 舊 Docker 值示例                     | 原生部署應調整為                                                                |
| -------------------------------- | ------------------------------------ | ------------------------------------------------------------------------------- |
| `DB_HOST`                        | `mysql`（容器服務名）                | `127.0.0.1` 或本機/獨立 MySQL 地址                                              |
| `REDIS_HOST`                     | `redis`（容器服務名）                | `127.0.0.1` 或本機/獨立 Redis 地址                                              |
| `SEO_FRONTEND_SHELL_URL`         | `http://frontends:8081/index.html`   | 留空（預設讀取同機 `file://.../frontend-user-v3-www/dist/index.html`）          |
| `TURAIDC_EXTERNAL_QUEUE_WORKER`  | `true`（容器內 Supervisor 常駐佇列） | **`false` 或刪除**（否則原生 `schedule:run` 會跳過 `queue:drain` 導致佇列停擺） |
| `QUEUE_CONNECTION`               | `redis`                              | **`database`**（原生預設生產口徑；停寫前確認舊 Redis 佇列已消費完畢）           |
| `SESSION_DRIVER`                 | `redis`                              | **`file`**（原生預設生產口徑）                                                  |
| `TURAIDC_EXTERNAL_LIVENESS_LOOP` | `true` / 未配置                      | 使用獨立 systemd timer 執行 `scheduler:liveness` 時設為 `true`                  |
| `APP_KEY`                        | 原值（或 `storage/app/app.key`）     | **保持原值不變**                                                                |
| `APP_URL` 等四個公開地址         | 原值                                 | 保持原值不變（協議統一、`APP_URL` 無路徑、三前端互不相同）                      |

### 3.3 增量遷移、快取重建與前端構建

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

## 4. 啟動原生服務、切流與驗收

1. **配置原生 Nginx 與安全頭**：參考 `deploy/nginx/backend-api.conf.example`、`deploy/nginx/frontend-csp.conf` 與 [四端 Nginx 偽靜態配置](../maintain/nginx-rules.md)，將四端分別指向 `backend/public` 與三端 `dist/`，並執行 `nginx -t && systemctl reload nginx`。
2. **啟動排程、獨立存活探針與 VNC Relay**：
   - 配置 `/etc/cron.d/turaidc`（每分鐘 `schedule:run`）
   - 按 [裸機原始碼部署 - 獨立排程存活探針](../deploy/bare-metal.md) 啟用 `turaidc-scheduler-liveness.timer` 並設定 `TURAIDC_EXTERNAL_LIVENESS_LOOP=true`
   - 啟動 `turaidc-vnc-relay.service`（如需 VNC）
3. **本機就緒檢查與切流**：先執行一次 `php artisan schedule:run` 寫入初始心跳（或等待 cron 首次觸發），再校驗介面：

```bash
# HTTP 站点（如裸机 80 端口配置）
curl -s -H "Host: api.example.com" http://127.0.0.1/api/health
curl -s -H "Host: api.example.com" http://127.0.0.1/api/ready

# 仅监听 443 HTTPS 站点（如使用 deploy/nginx/backend-api.conf.example）
curl -sk --resolve api.example.com:443:127.0.0.1 https://api.example.com/api/ready
```

4. **執行配置預檢與線上冒煙**：
   - 四獨立域名 HTTPS 部署執行 `node backend/scripts/production_preflight.mjs --env backend/.env` 核對生產環境變數與安全約束（單域名子路徑部署可用 `pnpm run build:frontends -- --dry-run` 與 `php artisan app:doctor` 核對）；
   - 切換邊緣反代（Nginx / SafeLine / Cloudflare）指向原生站點並解除維護頁；
   - 驗證官網 SEO、登入註冊、既有訂單/賬單查詢、附件下載、支付回撥與 VNC 控制台；
   - 接入 `backend/scripts/backup_mysql.sh` 定時備份資料庫，並定期同步 `backend/.env`、`storage/app/private/`、`public/uploads/`、`public/media/` 到異地。

## 5. 可執行回滾路徑（< 3 分鐘）

若切流後發現嚴重阻塞（支付入賬異常、核心登入/開通過障、加密欄位解密失敗等）且短時間無法定位修復，按以下順序立刻回滾至舊 Docker 棧：

1. **開啟維護頁並停止原生排程**：
   - 在邊緣反代切回維護頁；
   - 暫停原生 cron（註釋 `/etc/cron.d/turaidc`）與 `systemctl stop turaidc-scheduler-liveness.timer turaidc-vnc-relay`。
2. **拉起未改動的舊 Docker 容器**：
   - 因為步驟 2 僅停止了舊容器且未刪除其資料卷，直接執行：

```bash
# 如旧栈同时容器化运行了 Redis，一并包含 turaidc-redis
docker start turaidc-mysql turaidc-redis turaidc-app turaidc-frontends
```

- 若曾清理容器但保留了資料卷，從步驟 1.1 儲存的 `/tmp/turaidc-legacy-docker/deploy/docker`（或 `git checkout "$OLD_COMMIT"`）重新執行 `docker compose up -d`。

3. **切回邊緣上游並解除維護頁**：
   - 將邊緣 Nginx / SafeLine 上游重新指向舊容器監聽埠；
   - 驗證舊容器 `/api/health` 與 `/api/ready` 正常後解除維護頁。
4. **保留原生現場用於事後對賬**：
   - 完整保留原生 MySQL 庫與日誌，對切流視窗內產生的新訂單/支付流水人工核對補償後再安排二次遷移。

## 關聯文件

- [裸機原始碼部署](../deploy/bare-metal.md)：無面板原生服務與獨立存活探針配置。
- [寶塔部署](../deploy/bt-panel.md)：寶塔面板建站與偽靜態配置。
- [備份與恢復](../maintain/backup.md)：原生 MySQL 備份指令碼與檔案恢復演練。
- [部署與排程指南](../deploy/scheduling.md)：排程、佇列與受信代理契約。
