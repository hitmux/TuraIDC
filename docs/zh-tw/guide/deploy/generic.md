---
source: guide/deploy/generic.md
sourceHash: bd22448ebfe0155d5a530b868bce848286af1a37ac8b33266141477992bd74eb
generated: zh-tw
---

<!-- 本檔案由 docs-i18n.mjs trad zh-tw 從 docs/guide/deploy/generic.md 產生，請勿手動編輯。 -->
# 通用部署

本文件說明如何將圖拉雲業務/財務系統部署到生產環境。

## 1. 環境要求

- Linux（推薦 CentOS Stream 10 / Debian 13 / Ubuntu 24.04+）或 Windows Server
- PHP 8.6+
- MySQL 8.0+
- Redis 6.0+（或 Valkey）
- Composer 2.x
- Node.js 20.19+（構建前端）
- Go 1.24+（可選，僅在從原始碼編譯 `go-subsystems/` 下的 `turaidc-edge` 子系統時需要）
- Nginx（或任意靜態伺服器 + 反代）

> [!WARNING] 警告：遺留 PHP 8.3/8.4 環境升級提示
> 當前版本（Laravel 13）要求 **PHP 8.6+**。若存量環境仍處於 PHP 8.3 過渡期，請確保使用**已修補 [CVE-2026-109618](https://nvd.nist.gov/vuln/detail/cve-2026-109618) / [CVE-2026-109619](https://nvd.nist.gov/vuln/detail/cve-2026-109619) 的版本**（或臨時寫入 `session.upload_progress.enabled=0` 並重啟全部 worker），並儘快升級至 PHP 8.6+。

> [!TIP] 注意
> 該系統最低相容MySQL 5.7.8。MySQL5.7 已 EOL，僅做相容性支援。
>
> 使用 8.0 的 mysqldump 客戶端備份 5.7 服務端時需增加 `--column-statistics=0`。
>
> **5.7 部署必須在 my.cnf 的 `mysqld` 段設定 `explicit_defaults_for_timestamp=ON`**

### 擴充套件與停用函式

PHP 版本、擴充套件與停用函式清單位於 `backend/app/Support/EnvironmentRequirements.php`

本文件不重複維護該清單。裝完依賴後可自查：

```bash
cd backend
php artisan app:doctor          # 必选项：版本、必需扩展、禁用函数
php artisan app:doctor --all    # 附带列出建议安装但不阻断的扩展
```

> [!IMPORTANT] 注意
> 寶塔面板預設停用 `putenv`、`proc_open`、`symlink`，導致 `.env` 讀取與程序呼叫失敗。
>
> 解除方式：寶塔 → 軟體商店 → PHP → 停用函式，刪除這三個函式後重啟 PHP，再使用 `php artisan app:doctor` 複核。

## 2. 準備程式碼

```bash
git clone https://github.com/25Cloud/TuraIDC TuraIDC
cd TuraIDC
```

## 3. 後端部署

### 3.1 安裝依賴與配置

```bash
cd backend
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
```

編輯 `.env` 內容：
::: code-group

```bash [應用配置]
APP_ENV=production
APP_DEBUG=false
```

```bash [地址配置]
APP_URL=https://api.example.com
FRONTEND_URL=https://www.example.com
CLIENT_CONSOLE_URL=https://console.example.com
ADMIN_URL=https://admin.example.com
```

```bash [資料庫配置]
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_DATABASE=finance
DB_USERNAME=finance
DB_PASSWORD=你的强密码
```

```bash [Redis配置]
CACHE_STORE=redis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=
```

> [!IMPORTANT] 多機部署必須用共享快取
> 下單/支付/退款/上游開通/提現等資金鍊路的併發保護（冪等鍵、互斥鎖、支付會話）全部依賴
> `Cache::lock`。`CACHE_STORE` 必須是 **Redis**（或多機共享的快取服務）；
> 配成 `file` 或 `array` 時這些鎖只在單機生效——兩臺以上 PHP 節點會各自持鎖，
> 等於併發保護失效（可能出現重複下單、重複開通、重複退款）。
> 單機部署用 `file` 可以使用，但一旦擴到多機，務必先切 Redis 再擴。

:::

> [!IMPORTANT] 注意
> `地址分配` 建議填入不同的域名，該內容將用於構建前端

### 3.2 初始化資料庫

```bash
mysql -u root -p -e "CREATE DATABASE finance CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u root -p finance < database/schema/mysql-schema.sql
php artisan migrate --force
php artisan db:seed --class=Database\\Seeders\\SettingsSeeder
```

### 3.3 建立超管賬號

```bash
php artisan tinker
App\Models\AdminUser::create([
    'username' => 'admin',
    'password' => '你的强密码',
    'role_id'  => 1,
    'nickname' => '管理员',
    'status'   => 1,
]);
```

> [!TIP]
> 超管建立後，您可在管理後臺繼續建立其他角色/員工賬號。

### 3.4 配置計劃任務

將以下 `cron` 任務加入系統 crontab：

```bash
* * * * * cd /TuraIDC根目录/backend && php artisan schedule:run >> /dev/null 2>&1
```

> [!CAUTION] 警告：禁止對同一佇列混跑重複 Worker
> 生產推薦採用 `QUEUE_CONNECTION=redis` + `TURAIDC_EXTERNAL_QUEUE_WORKER=true` + 常駐 `systemd` Worker（`deploy/systemd/turaidc-queue-worker@.service`）；切勿在未開啟 `TURAIDC_EXTERNAL_QUEUE_WORKER=true` 的情況下同時混跑遺留 `queue:drain`（已標記 `@deprecated`）與常駐 `queue:work`，否則可能出現重複賬單等問題。佇列運維與手動消費命令詳見 [部署與排程指南](scheduling.md)。

### 3.5 快取清理

```bash
php artisan config:cache
php artisan route:cache
php artisan event:cache
```

## 4. 前端構建

在根目錄執行：

```bash
pnpm install --frozen-lockfile --shamefully-hoist
pnpm run build:frontends
```

| 前端       | 產物目錄                         | 埠（開發） |
| ---------- | -------------------------------- | ------------ |
| 官網       | `frontend-user-v3-www/dist/`     | 5175         |
| 使用者控制台 | `frontend-user-v4-console/dist/` | 5173         |
| 管理後臺   | `frontend-admin-v3/dist/`        | 5174         |

釋出時請將各自 `dist/` 內容部署到對應 Nginx 站點

## 5. Nginx 配置

::: code-group

```nginx [後端配置]
server {
    listen 443 ssl http2;
    server_name api.example.com;

    root /path/to/TuraIDC/backend/public;
    index index.php;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ^~ /media/ {
        location ~ /\. { deny all; }
        location ~* \.(?:php|phtml|phar)(?:/|$) { return 403; }
        add_header X-Content-Type-Options "nosniff" always;
        add_header X-Frame-Options "SAMEORIGIN" always;
        add_header Referrer-Policy "strict-origin-when-cross-origin" always;
        try_files $uri =404;
    }

    location ^~ /uploads/ {
        location ~ /\. { deny all; }
        location ~* \.(?:php|phtml|phar)(?:/|$) { return 403; }
        add_header X-Content-Type-Options "nosniff" always;
        add_header X-Frame-Options "SAMEORIGIN" always;
        add_header Referrer-Policy "strict-origin-when-cross-origin" always;
        try_files $uri =404;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param HTTP_PROXY "";
        fastcgi_pass unix:/run/php/php8.6-fpm.sock;  # CentOS Stream 10 默认为 unix:/run/php-fpm/www.sock
        fastcgi_read_timeout 120s;
    }

    location ~ /\.(?!well-known).* { deny all; }
}
```

```nginx [前端配置]
<!-- 三个前端使用同一套配置模板，替换 `server_name` 与 `root` 即可；生产环境请按站点分别引入 `deploy/nginx/frontend-csp-{www,console,admin}.conf` -->
server {
    listen 443 ssl http2;
    server_name www.example.com;

    root /path/to/TuraIDC/frontend-user-v3-www/dist;
    index index.html;

    location / {
        try_files $uri $uri/ /index.html;
    }
}
```

:::

完整後端安全 Nginx 模板見 `deploy/nginx/backend-api.conf.example`，三端 CSP 響應頭片段見 `deploy/nginx/frontend-csp-{www,console,admin}.conf`。

## 6. 計劃任務、存活探針與程序守護

1. **每分鐘排程（必填）與常駐佇列 Worker（推薦）**：在系統 cron 配置 `php artisan schedule:run` 驅動 `scheduler:heartbeat` 與定時任務；佇列推薦採用 **Redis + 常駐 `systemd` Worker**（`QUEUE_CONNECTION=redis`、`TURAIDC_EXTERNAL_QUEUE_WORKER=true`，見 `deploy/systemd/turaidc-queue-worker@.service`）。舊的 `QUEUE_CONNECTION=database` + `queue:drain` 模式已標記 `@deprecated`，僅作存量單機相容保留：

```txt
* * * * * www-data cd /path/to/TuraIDC/backend && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

2. **獨立存活探針（推薦）**：為避免 `schedule:run` 整體停跑時漏報，使用獨立 systemd timer（完整單元見 [裸機原始碼部署 - 獨立排程存活探針](bare-metal.md)）或外部監控輪詢 `/api/ready`，並在 `backend/.env` 中開啟 `TURAIDC_EXTERNAL_LIVENESS_LOOP=true`：

```bash
# 独立执行探针：心跳超过 180 秒未更新时返回退出码 1 并记录 [调度] 心跳停滞告警
/usr/bin/php /path/to/TuraIDC/backend/artisan scheduler:liveness --max-age=180
```

3. **VNC Relay 守護（可選）**：啟用控制台遠端桌面時配置同倉 Go 子系統 `turaidc-edge vnc-relay`（見 [VNC Relay](generic-more.md#vnc-relay程序駐守-控制台遠端桌面) 常駐配置）。

## 7. 備份

參考 `backend/scripts/backup_mysql.sh`（每日凌晨備份 MySQL 並保留 14 天）：

```bash
bash backend/scripts/backup_mysql.sh
```

建議同時備份：

- 資料庫（`mysqldump --single-transaction --routines --triggers`）
- `backend/storage/app/private/`（上傳檔案、票據附件、日誌歸檔）
- `backend/.env`（應用金鑰與配置）

## 關聯文件

- [寶塔部署](bt-panel.md)：面板化部署流程。
- [裸機原始碼](bare-metal.md)：無面板、純原生服務部署。
- [部署與排程指南](scheduling.md)：排程、佇列與運維規則。
- [進階操作](generic-more.md)：SEO、防串站等內容。
