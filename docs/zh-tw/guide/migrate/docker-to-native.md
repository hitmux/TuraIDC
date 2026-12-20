---
source: guide/migrate/docker-to-native.md
sourceHash: ae2571108fc8881f3b959283a502991395d4308b7e4757b022bd132d1402c348
generated: zh-tw
---

<!-- 本檔案由 docs-i18n.mjs trad zh-tw 從 docs/guide/migrate/docker-to-native.md 產生，請勿手動編輯。 -->
# 從舊版 Docker 部署遷移到原生部署

本文面向曾使用舊版 `deploy/docker/`（Docker Compose / 1Panel 容器棧）執行 TuraIDC 的存量站點，提供不停機演練、停寫切流與受控回滾的完整遷移方案。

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

| 配置項                           | 舊 Docker 值示例                     | 原生部署應調整為                                                                                               |
| -------------------------------- | ------------------------------------ | -------------------------------------------------------------------------------------------------------------- |
| `DB_HOST`                        | `mysql`（容器服務名）                | `127.0.0.1` 或本機/獨立 MySQL 地址                                                                             |
| `REDIS_HOST`                     | `redis`（容器服務名）                | `127.0.0.1` 或本機/獨立 Redis 地址                                                                             |
| `SEO_FRONTEND_SHELL_URL`         | `http://frontends:8081/index.html`   | **刪除該變數**（預設讀取同機 `file://.../frontend-user-v3-www/dist/index.html`；顯式留空也會自動回退本地模板） |
| `TURAIDC_EXTERNAL_QUEUE_WORKER`  | `true`（容器內 Supervisor 常駐佇列） | **`false` 或刪除**（否則原生 `schedule:run` 會跳過 `queue:drain` 導致佇列停擺）                                |
| `QUEUE_CONNECTION`               | `redis`                              | **`database`**（原生預設生產口徑；停寫前確認舊 Redis 佇列已消費完畢）                                          |
| `SESSION_DRIVER`                 | `redis`                              | **`file`**（原生預設生產口徑）                                                                                 |
| `TURAIDC_EXTERNAL_LIVENESS_LOOP` | `true` / 未配置                      | 使用獨立 systemd timer 執行 `scheduler:liveness` 時設為 `true`                                                 |
| `APP_KEY`                        | 原值（或 `storage/app/app.key`）     | **保持原值不變**                                                                                               |
| `APP_URL` 等四個公開地址         | 原值                                 | 保持原值不變（協議統一、`APP_URL` 無路徑、三前端互不相同）                                                     |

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

1. **配置原生 Nginx 與安全頭**：參考 `deploy/nginx/backend-api.conf.example`、`deploy/nginx/frontend-csp-{www,console,admin}.conf` 與 [四端 Nginx 偽靜態配置](../maintain/nginx-rules.md)，將四端分別指向 `backend/public` 與三端 `dist/`，並執行 `nginx -t && systemctl reload nginx`。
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
   - 無論四獨立域名還是單域名子路徑 HTTPS 部署，均執行 `node backend/scripts/production_preflight.mjs --env backend/.env --nginx-conf /etc/nginx/sites-enabled/<api站点配置>` 統一核對生產環境變數、Cookie/CORS 策略及實際 PHP-FPM socket；
   - 解除維護頁前記錄切流錨點時間（`date '+%Y-%m-%d %H:%M:%S' > /root/turaidc-cutover-at.txt`），再切換邊緣反代（Nginx / SafeLine / Cloudflare）指向原生站點並解除維護頁；
   - 驗證官網 SEO、登入註冊、既有訂單/賬單查詢、附件下載、支付回撥與 VNC 控制台；
   - 接入 `backend/scripts/backup_mysql.sh` 定時備份資料庫，並定期同步 `backend/.env`、`storage/app/private/`、`public/uploads/`、`public/media/` 到異地。

## 5. 受控回滾方案（禁止丟棄已入賬交易）

> [!CAUTION] 嚴禁在已產生新交易後直接拉起舊庫恢復業務
> 新舊環境使用獨立資料庫。一旦解除維護頁併產生支付、充值、退款、訂單或上游開通寫入，**絕對禁止**直接啟動舊 Docker 容器恢復流量再事後人工補單——否則會導致新入賬資金與訂單從線上庫消失、新舊庫自增 ID 衝突，並觸發舊排程對已處理賬單或上游服務重複扣款、重複開通。

回滾前必須按是否已產生外部寫入區分兩條路徑：

### 5.1 場景 A：尚未解除維護頁（確認零新增業務寫入）

若僅在本機或內網驗證階段發現阻塞，邊緣維護頁尚未解除且原生庫無任何新增業務寫入：

1. **停止原生寫入入口**：註釋 `/etc/cron.d/turaidc`，停止 `turaidc-scheduler-liveness.timer`、`turaidc-vnc-relay` 與 `php8.4-fpm`。
2. **確認零業務增量**：對照切流前備份確認 `orders`、`invoices`、`payments`、`payment_callbacks`、`recharge_records`、`refunds`、`account_transactions`、`services`、`service_provision_attempts`、`tickets` 無新增或變更記錄。
3. **恢復舊 Docker 容器與上游**：

```bash
# 如旧栈同时容器化运行了 Redis，一并包含 turaidc-redis
docker start turaidc-mysql turaidc-redis turaidc-app turaidc-frontends
```

- 若曾清理容器但保留了資料卷，從步驟 1.1 儲存的 `/tmp/turaidc-legacy-docker/deploy/docker`（或 `git checkout "$OLD_COMMIT"`）重新執行 `docker compose up -d`。
- 將邊緣反代指回舊容器埠，確認 `/api/health` 與 `/api/ready` 通過後解除維護頁。

### 5.2 場景 B：已解除維護頁併產生線上流量/交易（一致性回滾門禁）

一旦切流後對外放開過流量，**必須完成以下全部五步門禁後才允許恢復業務**：

1. **立即凍結雙端寫入（保持維護頁開啟）**：
   - 邊緣 Nginx / SafeLine / Cloudflare 立即切回維護頁，阻斷新的下單、充值與使用者寫入；
   - 停止原生端全部寫程序：註釋 `/etc/cron.d/turaidc`，執行 `systemctl stop turaidc-scheduler-liveness.timer turaidc-vnc-relay php8.4-fpm`（PHP 8.3 環境為 `php8.3-fpm`），並確認原生 MySQL 無活躍寫事務（`SHOW PROCESSLIST`）；
   - 確保舊 Docker 的 `turaidc-app`、`turaidc-frontends` 與舊排程保持**停止狀態**，禁止雙活寫入。
2. **雙端全量取證備份與結構相容性評估**：
   - 對凍結後的原生 MySQL 與舊 Docker MySQL 各自匯出完整快照留證（含 `sha256sum`）；
   - 比對雙端 `migrations` 表：若原生環境已執行了舊版容器程式碼無法相容的表結構/資料遷移，**禁止直接將新庫覆蓋回舊程式碼**，應在維護頁下優先向前修復（roll-forward），或在隔離庫驗證降級指令碼無損後再繼續。
3. **增量資料同步與持久化檔案回灌**：
   - 在確認舊程式碼與當前表結構相容的前提下，以**凍結後的原生庫為最新真源**（而非丟棄原生資料），將原生全量一致性快照匯入舊 Docker MySQL（先在隔離庫匯入校驗表數與關鍵資金行數一致後再覆蓋舊庫）；
   - 將切流視窗內新增或變更的 `/opt/turaidc/backend/storage/app/`、`public/uploads/`、`public/media/` 同步回舊容器資料卷；
   - 清理舊容器 Redis 中的過期快取與歷史佇列鍵（`FLUSHDB`），避免回切後讀到陳舊快取或重放遷移前佇列。
4. **支付對賬與任務冪等性檢查（放行前必檢）**：
   - **支付與資金對賬**：以 `/root/turaidc-cutover-at.txt` 為起點，逐筆核對 `payments`、`payment_callbacks`、`recharge_records`、`refunds`、`invoices`、`orders`、`account_transactions` 與 `user_accounts` 餘額變更，並與支付寶/微信等支付渠道後臺流水雙向比對，確認每一筆已扣款交易均已閉環且無重複入賬；
   - **上游任務冪等性檢查**：檢查 `jobs`、`failed_jobs`、`service_provision_attempts`、`service_upstream_bindings`、`services` 與 `schedule_task_runs`，確認切流期間已向外部供應商發起的開通、續費、暫停或終止任務已標記終態或去重，不會在舊容器啟動後被舊排程重複執行。
5. **受控恢復舊棧流量**：
   - 僅當雙端資料一致、支付對賬全部閉環且任務冪等性核驗通過後，再啟動舊 Docker 容器；
   - 驗證舊棧 `/api/health` 與 `/api/ready`，在維護頁內抽檢切流視窗期間的新訂單、賬單與使用者餘額完全存在且數值準確；
   - 將邊緣反代指回舊容器並解除維護頁，同時保留原生庫凍結快照與完整對賬記錄。

## 關聯文件

- [裸機原始碼部署](../deploy/bare-metal.md)：無面板原生服務與獨立存活探針配置。
- [寶塔部署](../deploy/bt-panel.md)：寶塔面板建站與偽靜態配置。
- [備份與恢復](../maintain/backup.md)：原生 MySQL 備份指令碼與檔案恢復演練。
- [部署與排程指南](../deploy/scheduling.md)：排程、佇列與受信代理契約。
