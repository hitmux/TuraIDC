# syntax=docker/dockerfile:1
# ============================================================================
# TuraIDC 前端镜像：一个构建阶段产出三个 dist，一个 nginx 三端口运行时
# 构建上下文 = 仓库根目录（compose 中 context: ../..）
# 容器启动时通过环境变量配置公开地址，同一镜像可用于不同部署。
# 运行时容器内监听 8081(www) / 8082(console) / 8083(admin)，按端口区分三端
# ============================================================================

# ---------- 构建阶段 ----------
# Node 与 Nginx 基础镜像使用 digest 固定；安全更新需显式刷新并重新扫描 digest。
FROM node:22-slim@sha256:5ec23b7c622b00547753bc6ffd78085dd868a68aeb41c8e0a1418f033e13d96d AS builder

# 跳过 husky 的 prepare（容器内无 .git）
ENV HUSKY=0
# corepack 在非 TTY 下载包管理器时不再等待确认
ENV COREPACK_ENABLE_DOWNLOAD_PROMPT=0

WORKDIR /app

# 先拷贝清单文件并安装依赖（源码变更不重复安装，加速重建）
# pnpm 工作区：lockfile 校验要求 pnpm-workspace.yaml 声明的全部成员清单都在场，
# 缺一个就会判定 lockfile 过期，因此 docs-web 的清单也要拷进来
COPY package.json pnpm-lock.yaml pnpm-workspace.yaml ./
COPY shared/package.json ./shared/
COPY docs-web/package.json ./docs-web/
COPY frontend-admin-v3/package.json ./frontend-admin-v3/
COPY frontend-user-v3-www/package.json ./frontend-user-v3-www/
COPY frontend-user-v4-console/package.json ./frontend-user-v4-console/
# pnpm 版本必须与 package.json 的 packageManager 一致：镜像自带的 corepack 会按
# 自己解析到的「最新 pnpm」去跑，一旦与 packageManager 不一致就直接
# ERR_PNPM_BAD_PM_VERSION（2026-11 起 corepack 默认拉 v12，构建就是这么红的）。
# 所以这里不走 corepack 的自动解析，直接把 pnpm 装成 packageManager 指定的版本。
# libatomic1：npm 装出来的 pnpm 是 @pnpm/exe 单文件二进制，slim 镜像缺这个库会
# 报 "error while loading shared libraries: libatomic.so.1"。
# --shamefully-hoist：本项目依赖根 hoist 布局（v3-www 直接 import element-plus 深路径），
# 与 docs/guide/deploy/scheduling.md 记载的部署命令保持一致。
# verify-deps-before-run=false：关闭 pnpm run 前的依赖检查，否则它会 purge 掉根 hoist 布局
# （容器内无 TTY，purge 会直接以 ERR_PNPM_ABORTED_REMOVE_MODULES_DIR_NO_TTY 中止构建）
RUN corepack disable pnpm 2>/dev/null || true; \
  apt-get update; \
  apt-get install -y --no-install-recommends libatomic1; \
  rm -rf /var/lib/apt/lists/*; \
  npm install -g pnpm@11.13.1; \
  pnpm --version; \
  pnpm install --frozen-lockfile --shamefully-hoist --config.verify-deps-before-run=false

# 源码（含仓库根公共文件：theme.css / tsconfig.base.json / logo / favicon）
COPY backend/scripts ./backend/scripts
COPY theme.css tsconfig.base.json logo.png favicon.png ./
COPY shared ./shared
# @demo-fixtures 需要在构建时解析，保持与上游 main 的镜像上下文一致。
COPY demo/fixtures ./demo/fixtures
COPY frontend-admin-v3 ./frontend-admin-v3
COPY frontend-user-v3-www ./frontend-user-v3-www
COPY frontend-user-v4-console ./frontend-user-v4-console

# 统一构建三个前端（产物分别在各自 dist/，互不写入 backend/public）
RUN node backend/scripts/build_frontends.mjs --docker

# ---------- 运行时：三端合一（三端口） ----------
FROM docker.io/library/nginx:1.27-alpine@sha256:62223d644fa234c3a1cc785ee14242ec47a77364226f1c811d2f669f96dc2ac8

# 三个 dist 分别放置，nginx 按端口路由
COPY --from=builder /app/frontend-user-v3-www/dist     /usr/share/nginx/html/www
COPY --from=builder /app/frontend-user-v4-console/dist /usr/share/nginx/html/console
COPY --from=builder /app/frontend-admin-v3/dist        /usr/share/nginx/html/admin

COPY deploy/docker/frontends/nginx-default.conf /etc/nginx/templates/default.conf.template
COPY --chmod=755 deploy/docker/frontends/40-runtime-config.sh /docker-entrypoint.d/40-runtime-config.sh

# 官方入口把容器网络的 DNS 写入模板，仅替换这一个变量，保留 Nginx 请求变量。
ENV NGINX_ENTRYPOINT_LOCAL_RESOLVERS=1 \
    NGINX_ENVSUBST_FILTER=^NGINX_LOCAL_RESOLVERS$

# Nginx 三个监听端口均高于 1024，运行时降权到无特权 nginx 用户。
RUN mkdir -p /etc/turaidc/frontends \
  && for site in www console admin; do \
    mv "/usr/share/nginx/html/$site/index.html" "/etc/turaidc/frontends/$site.html"; \
  done \
  && mkdir -p /var/cache/nginx /var/log/nginx /tmp/nginx-client-body /tmp/nginx-proxy \
  && rm -f /etc/nginx/conf.d/default.conf \
  && sed -ri 's#^[[:space:]]*pid[[:space:]]+[^;]+;#pid /tmp/nginx.pid;#' /etc/nginx/nginx.conf \
  && sed -ri 's#^[[:space:]]*error_log[[:space:]]+[^;]+;#error_log /dev/stderr warn;#' /etc/nginx/nginx.conf \
  && chown -R nginx:nginx /usr/share/nginx/html /etc/nginx /var/cache/nginx /var/log/nginx /tmp/nginx-client-body /tmp/nginx-proxy
USER nginx
CMD ["nginx", "-g", "daemon off;"]
