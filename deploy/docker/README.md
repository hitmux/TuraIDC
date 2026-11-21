# TuraIDC Docker 一键部署

`docker compose` 一键拉起：MySQL 8 + Redis 7 + 后端（PHP-FPM/Nginx/非 root 调度/VNC Relay）+ 前端三端合一（Nginx 三端口）。

## 快速开始

```bash
# 1. 进入本目录，准备环境变量（唯一需要配置的文件）
cd deploy/docker
cp .env.example .env
# 编辑 .env：填四个公开地址、APP_KEY、数据库密码、管理员初始密码、镜像仓库等
# 首次部署空库且没有宿主机 PHP 时，先按发布清单配置两个 digest，再执行 docker compose pull app；随后：
# docker compose run --rm --no-deps --entrypoint php app -r 'echo "base64:", base64_encode(random_bytes(32)), PHP_EOL;'
# 已有数据库或升级旧版本必须恢复原 APP_KEY，不能生成新密钥。
# 从同一份 release-manifest.json 填入 BACKEND_IMAGE_DIGEST 与 FRONTENDS_IMAGE_DIGEST。
# 发布清单仅在精确提交的完整 CI 与两个镜像构建通过后生成。
./verify-config.sh

docker compose pull && docker compose up -d

# 3. 查看状态与日志
docker compose ps
docker compose logs -f app

# 4. 验证
curl http://127.0.0.1:8080/api/health   # API 存活
curl http://127.0.0.1:8080/api/ready    # 就绪检查（DB/Cache/Storage/Scheduler）
```

启动后访问：

| 服务       | 默认地址（端口可在 .env 修改） |
| ---------- | ------------------------------ |
| API        | http://127.0.0.1:8080          |
| 官网       | http://127.0.0.1:8081          |
| 用户控制台 | http://127.0.0.1:8082          |
| 管理端     | http://127.0.0.1:8083          |

生产部署必须在 `.env` 中设置持久化的 `APP_KEY`；容器重建时不会随机生成新密钥，缺失会直接退出。已有数据库或升级旧版本必须继续使用原密钥，不能重新生成。非生产环境的空库首次安装缺少 `APP_KEY` 时，入口脚本只生成一次并写入 `app-storage` 持久化卷。首次启动（空库）会自动执行 `install_db.py` 初始化，创建默认管理员 `cerbo`（密码为 `.env` 中 `INSTALL_ADMIN_PASSWORD`，仅首次生效）。

## 目录结构

```
deploy/docker/
├── .env.example        # 环境变量模板（复制为 .env 后编辑）
├── verify-config.sh     # 校验前后端两个镜像 digest
├── docker-compose.yml  # 服务编排（镜像地址由 .env 的 REGISTRY/IMAGE_NAMESPACE 与两个 digest 控制）
├── backup.sh           # 数据库备份脚本
├── backend/            # 后端镜像：Dockerfile / entrypoint.sh / nginx.conf / php.ini / supervisord.conf
└── frontends/          # 前端镜像：Dockerfile / nginx-default.conf
```

## CI 自动打包推送

`.github/workflows/docker-image.yml` 在推送到 `main`、打 `v*` tag 或手动触发时，
用 buildx 构建并推送 2 个镜像到镜像仓库（默认 `ghcr.io/<owner>/turaidc-*`）。

使用前需在仓库 **Settings → Secrets and variables → Actions** 配置：

| Secret                         | 说明                                               |
| ------------------------------ | -------------------------------------------------- |
| `APP_URL`                      | API 公开地址，如 `https://api.example.com`         |
| `FRONTEND_URL`                 | 官网地址                                           |
| `CLIENT_CONSOLE_URL`           | 控制台地址                                         |
| `ADMIN_URL`                    | 管理端地址                                         |
| `CLIENT_SESSION_COOKIE_DOMAIN` | 跨子域共享登录态父域，不需要可留空（未配置则不传） |

同提交的 CI 失败、取消、缺失或必要任务未执行时，发布任务不运行。`release-manifest-<source-sha>` 工件记录源码 SHA、CI run、双镜像 digest 与构建地址配置。生产 Compose 仅按 digest 拉取；本地 Dockerfile 构建不等于发布验收。

首次推送后需在 GHCR 页面把 2 个 `turaidc-*` 包设为 **public**（或服务器 `docker login ghcr.io`）。

## 生产注意

升级前必须盘点已有 API 授权，安排管理员复核及维护窗口。新增审批默认不放行存量自助授权；Bridge 还须显式执行其凭据迁移（见对接文档），不能只拉镜像就宣称接入已恢复。

- 生产 HTTPS 由 1Panel / 宿主机 Nginx / Cloudflare 反代终止，容器内部保持 HTTP；`.env` 中四个地址仍填 `https://` 域名。
- 官网 SEO：公开页面（首页、产品、落地页、公告/帮助等）由后端 Laravel 动态渲染完整 HTML，`frontends` 容器内 Nginx 已把公开路径转发到 `app` 容器的 `/seo/www/{path}`，无需额外配置。站点名/Logo/meta 实时读数据库；sitemap.xml 与 robots.txt 由后端动态生成（`/sitemap.xml`、`/robots.txt`）。
- 默认端口只绑定 `127.0.0.1`；通过 `API_BIND_ADDRESS` / `FRONTEND_BIND_ADDRESS` 配合反代。端口变量只填写数字，不要再写 `127.0.0.1:8080` 形式。
- 升级服务器：`git pull`（更新 .env 与 compose 文件）→ `docker compose pull && docker compose up -d`，后端增量迁移由容器启动时自动执行。
- 详细部署与运维指南见 `docs/guide/deploy/docker-1panel.md`。

## 从智简魔方财务系统迁移

正在使用智简魔方财务（ZJMF，`shd_` 前缀）？TuraIDC 支持将老站产品、用户、订单、上游供应商与实名数据完整迁移过来：

```bash
# 进入后端工作目录后执行（详见官方教程）
python3 backend/scripts/mofang_to_turaidc_migrator.py --dry-run   # 预检
python3 backend/scripts/mofang_to_turaidc_migrator.py --truncate  # 干净库迁移
php artisan app:reorganize-product-groups                          # 重建三级分组
php artisan app:sync-upstreams --api-keys-file /tmp/keys.json      # 上游同步+解密
php artisan services:backfill-upstream-bindings                    # 服务控制台恢复
php artisan optimize:clear && php artisan app:warmup-site-cache    # 预热缓存
```

> 📖 完整分步教程（含生产踩坑记录）：[从智简魔方财务系统迁移](../../docs/guide/migrate/zjmf-finance.md)

### 容器运行用户

`app` 镜像在完成数据库迁移、目录初始化等一次性启动准备后，使用 `gosu` 将
Supervisor 及 PHP-FPM、Nginx、调度循环、VNC relay 全部降权到 `www-data`；
`frontends` 镜像直接以无特权 `nginx` 用户运行。后端容器内部监听 8080，
宿主机端口仍由 `API_PORT` 控制，默认只绑定到 127.0.0.1。
