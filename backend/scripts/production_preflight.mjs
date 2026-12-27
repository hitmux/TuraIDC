#!/usr/bin/env node

import { execFileSync } from "node:child_process";
import { existsSync, readdirSync, readFileSync, statSync } from "node:fs";
import { createRequire } from "node:module";
import path from "node:path";
import tls from "node:tls";
import { fileURLToPath, pathToFileURL } from "node:url";

const require = createRequire(import.meta.url);
const scriptDirectory = path.dirname(fileURLToPath(import.meta.url));
const repositoryRoot = path.resolve(scriptDirectory, "..", "..");

function loadTldts() {
  const candidates = [
    "tldts",
    path.join(repositoryRoot, "node_modules", ".pnpm", "node_modules", "tldts"),
  ];
  for (const candidate of candidates) {
    try {
      const mod = require(candidate);
      if (typeof mod?.getDomain === "function" && typeof mod?.getPublicSuffix === "function") {
        return mod;
      }
    } catch {
      // 未安装或未提升依赖时继续尝试兜底实现
    }
  }
  return null;
}

const tldtsModule = loadTldts();

const COMMON_MULTI_LABEL_PUBLIC_SUFFIXES = new Set([
  "ac.cn",
  "ac.jp",
  "ac.uk",
  "co.id",
  "co.il",
  "co.in",
  "co.jp",
  "co.kr",
  "co.nz",
  "co.th",
  "co.uk",
  "co.za",
  "com.au",
  "com.br",
  "com.cn",
  "com.hk",
  "com.my",
  "com.sg",
  "com.tw",
  "edu.au",
  "edu.cn",
  "edu.hk",
  "edu.tw",
  "gov.cn",
  "gov.hk",
  "gov.tw",
  "gov.uk",
  "ne.jp",
  "net.au",
  "net.cn",
  "net.hk",
  "net.tw",
  "or.jp",
  "org.au",
  "org.cn",
  "org.hk",
  "org.tw",
  "org.uk",
]);

const PUBLIC_URL_KEYS = [
  ["APP_URL", "API", false],
  ["FRONTEND_URL", "WWW", true],
  ["CLIENT_CONSOLE_URL", "Console", true],
  ["ADMIN_URL", "Admin", true],
];

const NETWORK_ENV_KEYS = {
  APP_URL: "PREFLIGHT_API_URL",
  FRONTEND_URL: "PREFLIGHT_WWW_URL",
  CLIENT_CONSOLE_URL: "PREFLIGHT_CONSOLE_URL",
  ADMIN_URL: "PREFLIGHT_ADMIN_URL",
};

function stripQuotes(rawValue) {
  const value = String(rawValue ?? "").trim();
  if (
    value.length >= 2 &&
    ((value.startsWith('"') && value.endsWith('"')) ||
      (value.startsWith("'") && value.endsWith("'")))
  ) {
    return value.slice(1, -1);
  }
  return value;
}

export function parseEnv(text) {
  const values = {};
  for (const rawLine of String(text).split(/\r?\n/)) {
    const line = rawLine.trim();
    if (!line || line.startsWith("#")) {
      continue;
    }

    const normalized = line.startsWith("export ") ? line.slice(7).trim() : line;
    const separator = normalized.indexOf("=");
    if (separator <= 0) {
      continue;
    }

    const key = normalized.slice(0, separator).trim();
    const rawValue = normalized.slice(separator + 1).trim();
    if (/^[A-Za-z_][A-Za-z0-9_]*$/.test(key)) {
      values[key] = stripQuotes(rawValue);
    }
  }
  return values;
}

function isObviousPlaceholder(rawValue) {
  const value = stripQuotes(rawValue);
  return (
    value === "" ||
    /^(?:change[_-]?me|dummy|example|fake|password|placeholder|redacted|secret|test|testing|token)$/i.test(
      value,
    ) ||
    /^your[_-]/i.test(value) ||
    /^x{3,}$/i.test(value) ||
    /^\*{3,}$/.test(value) ||
    /^<[^>]+>$/.test(value)
  );
}

function addFailure(failures, check, message) {
  failures.push({ check, message });
}

function isPlaceholderHostname(hostname) {
  return (
    hostname === "localhost" ||
    hostname === "127.0.0.1" ||
    hostname === "0.0.0.0" ||
    hostname.endsWith(".localhost") ||
    hostname.endsWith(".test") ||
    hostname.endsWith(".invalid") ||
    hostname === "example.com" ||
    hostname.endsWith(".example.com") ||
    hostname.includes("your-domain")
  );
}

function belongsToDomain(hostname, domain) {
  return hostname === domain || hostname.endsWith(`.${domain}`);
}

function isRegistrableCookieDomain(domain) {
  if (tldtsModule) {
    return (
      tldtsModule.getDomain(domain, { allowPrivateDomains: false }) === domain &&
      tldtsModule.getPublicSuffix(domain, { allowPrivateDomains: false }) !== domain
    );
  }

  const labels = String(domain ?? "").toLowerCase().split(".").filter(Boolean);
  if (labels.length < 2) {
    return false;
  }
  if (labels.some((label) => !/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/.test(label))) {
    return false;
  }
  if (COMMON_MULTI_LABEL_PUBLIC_SUFFIXES.has(domain)) {
    return false;
  }
  const lastTwo = labels.slice(-2).join(".");
  if (COMMON_MULTI_LABEL_PUBLIC_SUFFIXES.has(lastTwo)) {
    return labels.length === 3;
  }
  return labels.length === 2;
}

function isLaravelAppKey(rawValue) {
  const match = /^base64:([A-Za-z0-9+/]+={0,2})$/.exec(
    String(rawValue ?? "").trim(),
  );
  if (!match || match[1].length % 4 !== 0) {
    return false;
  }

  const decoded = Buffer.from(match[1], "base64");
  return decoded.length === 32 && decoded.toString("base64") === match[1];
}

/**
 * 规范化生产公开地址：
 * - allowPath=false（用于 APP_URL）：必须是无路径 HTTPS 根地址；
 * - allowPath=true（用于三端前端）：允许无路径根地址或干净的子路径（如 https://domain.com/console）。
 */
export function normalizePublicUrl(rawValue, label, { allowPath = false } = {}) {
  let url;
  try {
    url = new URL(String(rawValue ?? "").trim());
  } catch {
    throw new Error(
      allowPath
        ? `${label} 必须是有效的 HTTPS 地址。`
        : `${label} 必须是有效的 HTTPS 根地址。`,
    );
  }

  const hostname = url.hostname.toLowerCase();
  if (
    url.protocol !== "https:" ||
    !hostname ||
    url.username ||
    url.password ||
    url.search ||
    url.hash
  ) {
    throw new Error(
      allowPath
        ? `${label} 必须是无凭据、无查询串的 HTTPS 地址。`
        : `${label} 必须是无路径、无凭据的 HTTPS 根地址。`,
    );
  }

  const trimmedPath = url.pathname.replace(/\/+$/, "");
  if (!allowPath && trimmedPath !== "") {
    throw new Error(`${label} 必须是无路径、无凭据的 HTTPS 根地址。`);
  }
  if (
    allowPath &&
    trimmedPath !== "" &&
    !/^\/[A-Za-z0-9\-_]+(\/[A-Za-z0-9\-_]+)*$/.test(trimmedPath)
  ) {
    throw new Error(`${label} 子路径只允许字母、数字、中划线和下划线。`);
  }

  if (isPlaceholderHostname(hostname)) {
    throw new Error(`${label} 仍是本地或占位地址。`);
  }

  return {
    origin: url.origin,
    hostname,
    path: trimmedPath,
    public: `${url.origin}${trimmedPath}`,
  };
}

export function normalizePublicOrigin(rawValue, label) {
  return normalizePublicUrl(rawValue, label, { allowPath: false }).origin;
}

function isReservedBackendPrefix(pathname) {
  return (
    pathname === "/api" ||
    pathname.startsWith("/api/") ||
    pathname === "/ws" ||
    pathname.startsWith("/ws/")
  );
}

function validateExactValue(values, failures, key, expected) {
  if (
    String(values[key] ?? "")
      .trim()
      .toLowerCase() !== expected
  ) {
    addFailure(failures, key, `${key} 必须为 ${expected}。`);
  }
}

function validateRequiredValue(values, failures, key) {
  if (isObviousPlaceholder(values[key])) {
    addFailure(failures, key, `${key} 未设置或仍是占位值。`);
  }
}

function validateCredential(values, failures, key, minimumLength) {
  const value = String(values[key] ?? "").trim();
  if (isObviousPlaceholder(value) || value.length < minimumLength) {
    addFailure(failures, key, `${key} 未设置、仍是占位值或长度不足。`);
  }
}

export function validateProductionEnv(values) {
  const failures = [];

  validateExactValue(values, failures, "APP_ENV", "production");
  validateExactValue(values, failures, "APP_DEBUG", "false");
  validateExactValue(values, failures, "DB_CONNECTION", "mysql");
  validateExactValue(values, failures, "CACHE_STORE", "redis");
  validateExactValue(values, failures, "SESSION_DRIVER", "file");
  const queueConnection = String(values.QUEUE_CONNECTION ?? "").trim().toLowerCase();
  if (queueConnection !== "redis" && queueConnection !== "database") {
    addFailure(
      failures,
      "QUEUE_CONNECTION",
      "QUEUE_CONNECTION 必须为 redis（推荐，配合常驻 Worker）或兼容值 database。",
    );
  } else if (queueConnection === "redis") {
    const extWorker = String(values.TURAIDC_EXTERNAL_QUEUE_WORKER ?? "").trim().toLowerCase();
    if (extWorker !== "" && extWorker !== "true" && extWorker !== "1") {
      addFailure(
        failures,
        "TURAIDC_EXTERNAL_QUEUE_WORKER",
        "使用 QUEUE_CONNECTION=redis 时必须启用常驻队列 Worker（TURAIDC_EXTERNAL_QUEUE_WORKER=true）。",
      );
    }
  }
  validateExactValue(values, failures, "SESSION_SECURE_COOKIE", "true");
  validateExactValue(values, failures, "SESSION_HTTP_ONLY", "true");
  validateExactValue(values, failures, "SESSION_SAME_SITE", "lax");

  validateRequiredValue(values, failures, "DB_HOST");
  validateRequiredValue(values, failures, "DB_DATABASE");
  validateRequiredValue(values, failures, "DB_USERNAME");
  validateRequiredValue(values, failures, "REDIS_HOST");
  validateCredential(values, failures, "DB_PASSWORD", 12);
  validateCredential(values, failures, "REDIS_PASSWORD", 12);
  validateCredential(values, failures, "INTERNAL_SUBSYSTEM_SECRET", 32);

  if (!isLaravelAppKey(values.APP_KEY)) {
    addFailure(
      failures,
      "APP_KEY",
      "APP_KEY 必须是已生成的 Laravel base64 应用密钥。",
    );
  }

  const urls = {};
  for (const [key, , allowPath] of PUBLIC_URL_KEYS) {
    try {
      urls[key] = normalizePublicUrl(values[key], key, { allowPath });
    } catch (error) {
      addFailure(
        failures,
        key,
        error instanceof Error ? error.message : `${key} 无效。`,
      );
    }
  }

  const frontendKeys = ["FRONTEND_URL", "CLIENT_CONSOLE_URL", "ADMIN_URL"];
  if (frontendKeys.every((key) => Boolean(urls[key]))) {
    const frontendPublicUrls = frontendKeys.map((key) => urls[key].public);
    if (new Set(frontendPublicUrls).size !== frontendPublicUrls.length) {
      addFailure(
        failures,
        "PUBLIC_URLS",
        "FRONTEND_URL、CLIENT_CONSOLE_URL、ADMIN_URL 必须为互不相同的地址。",
      );
    }
  }

  if (
    urls.FRONTEND_URL &&
    urls.CLIENT_CONSOLE_URL &&
    urls.FRONTEND_URL.origin === urls.CLIENT_CONSOLE_URL.origin &&
    urls.CLIENT_CONSOLE_URL.path === ""
  ) {
    addFailure(
      failures,
      "CLIENT_CONSOLE_URL",
      `CLIENT_CONSOLE_URL 与 FRONTEND_URL 同源时必须携带非空子路径（如 ${urls.CLIENT_CONSOLE_URL.origin}/console）。`,
    );
  }

  if (urls.APP_URL) {
    for (const key of frontendKeys) {
      if (
        urls[key] &&
        urls[key].origin === urls.APP_URL.origin &&
        isReservedBackendPrefix(urls[key].path)
      ) {
        addFailure(
          failures,
          key,
          `${key} 与 APP_URL 同源时不能使用保留后端路径 /api 或 /ws。`,
        );
      }
    }
  }

  const isSingleOriginClientTopology =
    Boolean(urls.APP_URL) &&
    Boolean(urls.FRONTEND_URL) &&
    Boolean(urls.CLIENT_CONSOLE_URL) &&
    urls.APP_URL.origin === urls.FRONTEND_URL.origin &&
    urls.FRONTEND_URL.origin === urls.CLIENT_CONSOLE_URL.origin;

  const cookieDomain = String(values.CLIENT_SESSION_COOKIE_DOMAIN ?? "")
    .trim()
    .toLowerCase();
  const sessionDomain = String(values.SESSION_DOMAIN ?? "")
    .trim()
    .toLowerCase();

  if (cookieDomain === "") {
    if (!isSingleOriginClientTopology) {
      addFailure(
        failures,
        "CLIENT_SESSION_COOKIE_DOMAIN",
        "跨子域部署下 CLIENT_SESSION_COOKIE_DOMAIN 必须是正式主域名，格式如 .domain.com。",
      );
    }
  } else if (
    !/^\.[a-z0-9.-]+$/.test(cookieDomain) ||
    isPlaceholderHostname(cookieDomain.slice(1)) ||
    !isRegistrableCookieDomain(cookieDomain.slice(1))
  ) {
    addFailure(
      failures,
      "CLIENT_SESSION_COOKIE_DOMAIN",
      "CLIENT_SESSION_COOKIE_DOMAIN 必须是正式主域名，格式如 .domain.com。",
    );
  } else {
    for (const key of ["FRONTEND_URL", "CLIENT_CONSOLE_URL"]) {
      if (
        urls[key] &&
        !belongsToDomain(urls[key].hostname, cookieDomain.slice(1))
      ) {
        addFailure(
          failures,
          "CLIENT_SESSION_COOKIE_DOMAIN",
          "官网和控制台域名必须属于 CLIENT_SESSION_COOKIE_DOMAIN。",
        );
        break;
      }
    }
  }

  if (sessionDomain !== cookieDomain) {
    addFailure(
      failures,
      "SESSION_DOMAIN",
      "SESSION_DOMAIN 必须与 CLIENT_SESSION_COOKIE_DOMAIN 一致。",
    );
  }

  return failures;
}

/**
 * 从 Nginx 配置文件提取生效的 fastcgi_pass unix:<socket> 路径（忽略注释行）。
 */
export function extractFastcgiSockets(nginxConfText) {
  const sockets = new Set();
  for (const rawLine of String(nginxConfText ?? "").split(/\r?\n/)) {
    const uncommented = rawLine.replace(/#.*$/, "");
    const match = /\bfastcgi_pass\s+unix:([^\s;]+)\s*;/i.exec(uncommented);
    if (match?.[1]) {
      sockets.add(match[1].trim());
    }
  }
  return [...sockets];
}

function defaultIsUnixSocket(socketPath) {
  try {
    return statSync(socketPath).isSocket();
  } catch {
    return false;
  }
}

function defaultDiscoverPhpFpmSockets() {
  const fpmDirs = ["/run/php-fpm", "/var/run/php-fpm"];
  const remiBase = "/var/opt/remi";
  if (existsSync(remiBase)) {
    try {
      for (const entry of readdirSync(remiBase)) {
        if (/^php\d+$/i.test(entry)) {
          fpmDirs.push(path.join(remiBase, entry, "run", "php-fpm"));
        }
      }
    } catch {
      // 无权限读取 Remi 目录时跳过提示发现
    }
  }

  const debianDirs = ["/run/php", "/var/run/php"];
  const found = new Set();

  for (const dir of fpmDirs) {
    if (!existsSync(dir)) {
      continue;
    }
    try {
      for (const entry of readdirSync(dir)) {
        if (/\.sock$/i.test(entry)) {
          const full = path.join(dir, entry);
          if (defaultIsUnixSocket(full)) {
            found.add(full);
          }
        }
      }
    } catch {
      // 无权限读取目录时跳过提示发现
    }
  }

  for (const dir of debianDirs) {
    if (!existsSync(dir)) {
      continue;
    }
    try {
      for (const entry of readdirSync(dir)) {
        if (/^php.*-fpm.*\.sock$/i.test(entry)) {
          const full = path.join(dir, entry);
          if (defaultIsUnixSocket(full)) {
            found.add(full);
          }
        }
      }
    } catch {
      // 无权限读取目录时跳过提示发现
    }
  }

  return [...found].sort();
}

export function validateNginxPhpFpmSockets(
  nginxConfPath,
  {
    readText = (filePath) => readFileSync(filePath, "utf8"),
    isSocket = defaultIsUnixSocket,
    discoverSockets = defaultDiscoverPhpFpmSockets,
  } = {},
) {
  const resolvedPath = path.resolve(nginxConfPath);
  const failures = [];
  let content;
  try {
    content = readText(resolvedPath);
  } catch (error) {
    addFailure(
      failures,
      `NGINX_PHP_FPM:${nginxConfPath}`,
      `无法读取 Nginx 配置文件 ${resolvedPath}：${error instanceof Error ? error.message : String(error)}`,
    );
    return { sockets: [], failures };
  }

  const sockets = extractFastcgiSockets(content);
  if (sockets.length === 0) {
    addFailure(
      failures,
      `NGINX_PHP_FPM:${nginxConfPath}`,
      `未在 ${resolvedPath} 中找到 fastcgi_pass unix:... 配置。`,
    );
    return { sockets, failures };
  }

  for (const socketPath of sockets) {
    if (!isSocket(socketPath)) {
      const detected = discoverSockets();
      const hint =
        detected.length > 0
          ? `（当前系统检测到：${detected.join("、")}）`
          : "（当前未在 /run/php-fpm、/var/opt/remi/php*/run/php-fpm 或 /run/php 检测到运行中的 PHP-FPM socket）";
      addFailure(
        failures,
        `NGINX_PHP_FPM:${socketPath}`,
        `Nginx 配置指向的 PHP-FPM socket 不存在或不可用：${socketPath}${hint}。`,
      );
    }
  }

  return { sockets, failures };
}

const SELINUX_REQUIRED_BOOLEANS = [
  "httpd_can_network_connect",
  "httpd_can_network_connect_db",
];

const SELINUX_WRITABLE_RELATIVE_DIRS = [
  "storage",
  "bootstrap/cache",
  "public/uploads",
  "public/media",
];

const SELINUX_REQUIRED_HTTP_PORTS = [
  8080, 8081, 8082, 8083, 8100, 10080, 10081, 10082, 10083,
];

/**
 * 解析 `semanage port -l` 输出中 http_port_t (tcp) 的端口集合（兼容单端口与端口区间如 8080-8083）。
 */
export function parseHttpPortTOutput(output) {
  const ports = new Set();
  for (const rawLine of String(output ?? "").split(/\r?\n/)) {
    const match = /^\s*http_port_t\s+tcp\s+(.+)$/i.exec(rawLine);
    if (!match?.[1]) {
      continue;
    }
    for (const token of match[1].split(",")) {
      const part = token.trim();
      const rangeMatch = /^(\d+)\s*-\s*(\d+)$/.exec(part);
      if (rangeMatch) {
        const start = Number(rangeMatch[1]);
        const end = Number(rangeMatch[2]);
        if (Number.isInteger(start) && Number.isInteger(end) && end >= start && end - start <= 1024) {
          for (let port = start; port <= end; port += 1) {
            ports.add(port);
          }
        }
        continue;
      }
      if (/^\d+$/.test(part)) {
        ports.add(Number(part));
      }
    }
  }
  return ports;
}

function defaultReadSelinuxHttpPorts() {
  try {
    const out = execFileSync("semanage", ["port", "-l"], {
      encoding: "utf8",
      stdio: ["ignore", "pipe", "ignore"],
    });
    return parseHttpPortTOutput(out);
  } catch {
    return null;
  }
}

function defaultIsSelinuxEnforcing() {
  if (process.platform !== "linux") {
    return false;
  }
  try {
    return readFileSync("/sys/fs/selinux/enforce", "utf8").trim() === "1";
  } catch {
    return false;
  }
}

function defaultReadSelinuxBoolean(name) {
  const sysfsPath = path.join("/sys/fs/selinux/booleans", name);
  if (existsSync(sysfsPath)) {
    try {
      const raw = readFileSync(sysfsPath, "utf8").trim();
      const firstToken = raw.split(/\s+/)[0];
      if (firstToken === "1") {
        return true;
      }
      if (firstToken === "0") {
        return false;
      }
    } catch {
      // 回退到 getsebool 命令
    }
  }

  try {
    const out = execFileSync("getsebool", [name], {
      encoding: "utf8",
      stdio: ["ignore", "pipe", "ignore"],
    }).trim();
    if (/-->\s*on\b/i.test(out)) {
      return true;
    }
    if (/-->\s*off\b/i.test(out)) {
      return false;
    }
    return null;
  } catch {
    return null;
  }
}

function defaultReadSelinuxContext(targetPath) {
  try {
    const out = execFileSync("stat", ["-c", "%C", targetPath], {
      encoding: "utf8",
      stdio: ["ignore", "pipe", "ignore"],
    }).trim();
    if (out && out !== "?") {
      return out;
    }
  } catch {
    // 回退到 ls -Zd
  }

  try {
    const out = execFileSync("ls", ["-Zd", targetPath], {
      encoding: "utf8",
      stdio: ["ignore", "pipe", "ignore"],
    }).trim();
    return out ? out.split(/\s+/)[0] : null;
  } catch {
    return null;
  }
}

/**
 * 从 Nginx 配置文件提取生效的非标准 listen TCP 端口（忽略注释、unix socket 与 80/443）。
 */
export function extractNginxListenPorts(nginxConfText) {
  const ports = new Set();
  for (const rawLine of String(nginxConfText ?? "").split(/\r?\n/)) {
    const uncommented = rawLine.replace(/#.*$/, "");
    for (const match of uncommented.matchAll(/\blisten\s+([^;\s]+)/gi)) {
      const target = match[1]?.trim() ?? "";
      if (!target || target.toLowerCase().startsWith("unix:")) {
        continue;
      }

      let portStr = "";
      const bracketIpv6 = /^\[[^\]]+\]:(\d+)$/.exec(target);
      if (bracketIpv6) {
        portStr = bracketIpv6[1];
      } else if (/^\d+$/.test(target)) {
        portStr = target;
      } else {
        const hostPort = /:(\d+)$/.exec(target);
        if (hostPort) {
          portStr = hostPort[1];
        }
      }

      if (!portStr) {
        continue;
      }

      const port = Number(portStr);
      if (
        Number.isInteger(port) &&
        port >= 1 &&
        port <= 65535 &&
        port !== 80 &&
        port !== 443
      ) {
        ports.add(port);
      }
    }
  }
  return [...ports].sort((a, b) => a - b);
}

/**
 * 解析 `--selinux-ports=8080,8081,...` 逗号分隔端口列表并校验合法 TCP 端口范围。
 */
export function parseSelinuxPortsArg(rawValue) {
  const tokens = String(rawValue ?? "")
    .split(",")
    .map((item) => item.trim())
    .filter(Boolean);
  if (tokens.length === 0) {
    throw new Error("--selinux-ports 不能为空，请提供逗号分隔的 TCP 端口号。");
  }

  const ports = new Set();
  for (const token of tokens) {
    if (!/^\d+$/.test(token)) {
      throw new Error(`--selinux-ports 包含无效端口：${token}`);
    }
    const port = Number(token);
    if (!Number.isInteger(port) || port < 1 || port > 65535) {
      throw new Error(`--selinux-ports 端口超出范围（1-65535）：${token}`);
    }
    ports.add(port);
  }
  return [...ports].sort((a, b) => a - b);
}

/**
 * 依据显式 `--selinux-ports` 与 `--nginx-conf` 解析需要强校验的 SELinux 非标 http_port_t 端口集合。
 * 未显式传参且仅监听 80/443（或未提供 nginx 配置）时，不硬失败 9 个倒置 WAF 端口，仅给出 warning。
 */
export function resolveSelinuxRequiredPorts(
  { selinuxPorts = null, nginxConfPaths = [] } = {},
  { readText = (filePath) => readFileSync(filePath, "utf8") } = {},
) {
  if (Array.isArray(selinuxPorts) && selinuxPorts.length > 0) {
    return { requiredPorts: selinuxPorts, skipPortWarning: null };
  }

  if (!Array.isArray(nginxConfPaths) || nginxConfPaths.length === 0) {
    return {
      requiredPorts: [],
      skipPortWarning:
        "未提供 --nginx-conf 或 --selinux-ports，已跳过 SELinux http_port_t 非标端口强校验；如使用倒置 WAF / VNC 中继等非标端口，请手动传入 --selinux-ports=8080,8081,...。",
    };
  }

  const discovered = new Set();
  let readableCount = 0;
  for (const confPath of nginxConfPaths) {
    try {
      const content = readText(path.resolve(confPath));
      readableCount += 1;
      for (const port of extractNginxListenPorts(content)) {
        discovered.add(port);
      }
    } catch {
      // 配置文件读取失败已由 validateNginxPhpFpmSockets 报告，这里不重复硬失败 9 个默认端口
    }
  }

  if (discovered.size > 0) {
    return {
      requiredPorts: [...discovered].sort((a, b) => a - b),
      skipPortWarning: null,
    };
  }

  return {
    requiredPorts: [],
    skipPortWarning:
      readableCount > 0
        ? "未从 --nginx-conf 解析到非标准 listen 端口（仅 80/443），已跳过 SELinux 非标 http_port_t 端口强校验；如前置了 SafeLine 或启用了 VNC 中继，请显式传入 --selinux-ports=...。"
        : "未能从 --nginx-conf 解析 listen 端口，已跳过 SELinux 非标 http_port_t 端口强校验。",
  };
}

/**
 * 只读检查 CentOS Stream 10 / RHEL 的 SELinux Enforcing 就绪状态。
 * 仅在检测到 SELinux Enforcing 时运行；命令或 sysfs 不可用时优雅记录 warning 不崩溃。
 */
export function validateSelinuxReadiness(
  backendRoot,
  {
    isEnforcing = defaultIsSelinuxEnforcing,
    readBoolean = defaultReadSelinuxBoolean,
    readContext = defaultReadSelinuxContext,
    readHttpPorts = defaultReadSelinuxHttpPorts,
    semanagePortOutput,
    selinuxPorts,
    requiredPorts = SELINUX_REQUIRED_HTTP_PORTS,
    skipPortWarning = null,
    pathExists = existsSync,
  } = {},
) {
  const failures = [];
  const warnings = [];

  if (!isEnforcing()) {
    return { enforcing: false, failures, warnings };
  }

  for (const name of SELINUX_REQUIRED_BOOLEANS) {
    const value = readBoolean(name);
    if (value === null) {
      warnings.push(
        `无法自动读取 SELinux 布尔值 ${name}（请手动执行 getsebool ${name} 确认其为 on）。`,
      );
    } else if (value !== true) {
      addFailure(
        failures,
        `SELINUX_BOOL:${name}`,
        `SELinux Enforcing 下 ${name} 未开启，将导致 Nginx/PHP-FPM 无法连接上游/MySQL/Redis；请执行：sudo setsebool -P ${name} 1`,
      );
    }
  }

  if (backendRoot) {
    const resolvedRoot = path.resolve(backendRoot);
    for (const relDir of SELINUX_WRITABLE_RELATIVE_DIRS) {
      const absDir = path.join(resolvedRoot, relDir);
      if (!pathExists(absDir)) {
        warnings.push(
          `可写目录不存在，跳过 SELinux 上下文检查：${absDir}。`,
        );
        continue;
      }
      const context = readContext(absDir);
      if (context === null) {
        warnings.push(
          `无法自动读取目录 ${absDir} 的 SELinux 上下文（请手动执行 ls -Zd '${absDir}' 确认包含 httpd_sys_rw_content_t）。`,
        );
      } else if (!context.includes("httpd_sys_rw_content_t")) {
        addFailure(
          failures,
          `SELINUX_CONTEXT:${relDir}`,
          `目录 ${absDir} 当前 SELinux 上下文为 ${context}，缺少 httpd_sys_rw_content_t；请执行：(sudo semanage fcontext -m -t httpd_sys_rw_content_t '${absDir}(/.*)?' 2>/dev/null || sudo semanage fcontext -a -t httpd_sys_rw_content_t '${absDir}(/.*)?') && sudo restorecon -Rv '${absDir}'`,
        );
      }
    }
  } else {
    warnings.push(
      "未提供 --env，已跳过可写目录（storage、bootstrap/cache、public/uploads、public/media）的 SELinux 上下文检查，仅检查 SELinux 布尔值与 http_port_t 端口。",
    );
  }

  if (requiredPorts.length === 0) {
    if (skipPortWarning) {
      warnings.push(skipPortWarning);
    }
    return { enforcing: true, failures, warnings };
  }

  let httpPorts;
  if (semanagePortOutput !== undefined) {
    httpPorts = parseHttpPortTOutput(semanagePortOutput);
  } else if (selinuxPorts !== undefined) {
    httpPorts = new Set([...selinuxPorts].map(Number).filter(Number.isInteger));
  } else {
    httpPorts = readHttpPorts();
  }

  if (httpPorts === null) {
    warnings.push(
      `无法自动读取 SELinux http_port_t 端口列表（请手动执行 semanage port -l | grep http_port_t 确认包含 ${requiredPorts.join("、")}）。`,
    );
  } else {
    const missingPorts = requiredPorts.filter((port) => !httpPorts.has(Number(port)));
    for (const port of missingPorts) {
      addFailure(
        failures,
        `SELINUX_PORT:${port}`,
        `SELinux Enforcing 下 TCP 端口 ${port} 未加入 http_port_t，将导致 Nginx/SafeLine 绑定或反代失败；请执行：sudo semanage port -m -t http_port_t -p tcp ${port} 2>/dev/null || sudo semanage port -a -t http_port_t -p tcp ${port}`,
      );
    }
  }

  return { enforcing: true, failures, warnings };
}

function readHeader(headers, name) {
  if (typeof headers?.get === "function") {
    return String(headers.get(name) ?? "");
  }

  const target = name.toLowerCase();
  const entry = Object.entries(headers ?? {}).find(
    ([key]) => key.toLowerCase() === target,
  );
  return String(entry?.[1] ?? "");
}

export function validateCorsResponse(origin, status, headers) {
  const failures = [];
  if (status < 200 || status >= 300) {
    failures.push(`预检请求返回 HTTP ${status}。`);
  }

  if (readHeader(headers, "access-control-allow-origin") !== origin) {
    failures.push("Access-Control-Allow-Origin 未精确返回请求 Origin。");
  }

  const methods = readHeader(
    headers,
    "access-control-allow-methods",
  ).toUpperCase();
  if (!methods.split(/\s*,\s*/).includes("GET")) {
    failures.push("Access-Control-Allow-Methods 未允许 GET。");
  }

  const allowedHeaders = readHeader(
    headers,
    "access-control-allow-headers",
  ).toLowerCase();
  const headerNames = allowedHeaders.split(/\s*,\s*/);
  // 三端前端实际发送的自定义头：x-locale 由 SetLocale 中间件消费，另两个用于链路追踪与支付幂等。
  // 漏掉任一个都不是「少一个头」：预检不返回它时浏览器会拒绝整条请求，三端 API 一起不可用。
  const requiredHeaders = [
    "authorization",
    "content-type",
    "x-locale",
    "x-request-id",
    "x-idempotency-key",
  ];
  const missingHeaders = requiredHeaders.filter(
    (name) => !headerNames.includes(name),
  );
  if (missingHeaders.length > 0) {
    failures.push(
      `Access-Control-Allow-Headers 未允许：${missingHeaders.join("、")}。`,
    );
  }

  if (
    readHeader(headers, "access-control-allow-credentials").toLowerCase() !==
    "true"
  ) {
    failures.push("Access-Control-Allow-Credentials 必须为 true。");
  }

  return failures;
}

export function isReadyPayload(payload) {
  const checks = payload?.data?.checks;
  return (
    payload?.code === 0 &&
    payload?.data?.status === "ready" &&
    typeof checks === "object" &&
    checks !== null &&
    ["database", "cache", "storage", "scheduler", "queue"].every(
      (name) => checks[name] === true,
    )
  );
}

function checkTls(origin, minimumCertificateDays) {
  const url = new URL(origin);
  const port = Number(url.port || 443);

  return new Promise((resolve, reject) => {
    const socket = tls.connect({
      host: url.hostname,
      port,
      rejectUnauthorized: true,
      servername: url.hostname,
    });

    socket.setTimeout(10_000);
    socket.once("secureConnect", () => {
      const certificate = socket.getPeerCertificate();
      socket.end();

      if (!certificate || !certificate.valid_to) {
        reject(new Error("TLS 未返回可验证的服务器证书。"));
        return;
      }

      const expiresAt = Date.parse(certificate.valid_to);
      const remainingDays = (expiresAt - Date.now()) / 86_400_000;
      if (
        !Number.isFinite(remainingDays) ||
        remainingDays < minimumCertificateDays
      ) {
        reject(new Error(`TLS 证书有效期不足 ${minimumCertificateDays} 天。`));
        return;
      }

      resolve();
    });
    socket.once("timeout", () => socket.destroy(new Error("TLS 连接超时。")));
    socket.once("error", reject);
  });
}

async function checkFrontend(frontendPublicUrl) {
  const expected = new URL(frontendPublicUrl);
  const response = await fetch(frontendPublicUrl, {
    headers: { "user-agent": "turaidc-production-preflight/1.0" },
    redirect: "follow",
    signal: AbortSignal.timeout(10_000),
  });
  const finalUrl = new URL(response.url);
  const contentType = String(
    response.headers.get("content-type") ?? "",
  ).toLowerCase();
  await response.body?.cancel();

  if (!response.ok) {
    throw new Error(`站点返回 HTTP ${response.status}。`);
  }
  if (finalUrl.protocol !== "https:") {
    throw new Error("站点重定向到了非 HTTPS 地址。");
  }
  if (finalUrl.origin !== expected.origin) {
    throw new Error("站点重定向到了未声明的 origin。");
  }
  if (!contentType.includes("text/html")) {
    throw new Error("站点未返回 HTML 内容。");
  }
}

async function checkApiHealth(apiOrigin) {
  const response = await fetch(`${apiOrigin}/api/ready`, {
    headers: {
      accept: "application/json",
      "user-agent": "turaidc-production-preflight/1.0",
    },
    redirect: "follow",
    signal: AbortSignal.timeout(10_000),
  });
  const contentType = String(
    response.headers.get("content-type") ?? "",
  ).toLowerCase();
  const finalUrl = new URL(response.url);

  if (!response.ok) {
    await response.body?.cancel();
    throw new Error(`API 就绪检查返回 HTTP ${response.status}。`);
  }
  if (!contentType.includes("application/json")) {
    await response.body?.cancel();
    throw new Error("API 就绪检查未返回 JSON。");
  }
  if (finalUrl.protocol !== "https:" || finalUrl.origin !== apiOrigin) {
    await response.body?.cancel();
    throw new Error("API 就绪检查重定向到了未声明或非 HTTPS 的 origin。");
  }

  const payload = await response.json();
  if (!isReadyPayload(payload)) {
    throw new Error("API 就绪检查响应不符合 ready 契约。");
  }
}

async function checkCors(apiOrigin, frontendOrigin) {
  const response = await fetch(`${apiOrigin}/api/ready`, {
    method: "OPTIONS",
    headers: {
      origin: frontendOrigin,
      "access-control-request-method": "GET",
      "access-control-request-headers": "authorization,content-type",
      "user-agent": "turaidc-production-preflight/1.0",
    },
    redirect: "manual",
    signal: AbortSignal.timeout(10_000),
  });
  const failures = validateCorsResponse(
    frontendOrigin,
    response.status,
    response.headers,
  );
  await response.body?.cancel();

  if (failures.length > 0) {
    throw new Error(failures.join(" "));
  }
}

export async function runNetworkChecks(publicUrls, minimumCertificateDays = 14) {
  const checks = [];
  const checkedTlsOrigins = new Set();
  for (const [key, label] of PUBLIC_URL_KEYS) {
    if (!publicUrls[key]) {
      continue;
    }
    const origin = new URL(publicUrls[key]).origin;
    if (!checkedTlsOrigins.has(origin)) {
      checkedTlsOrigins.add(origin);
      checks.push({
        name: `TLS:${label}`,
        run: () => checkTls(origin, minimumCertificateDays),
      });
    }
  }

  const apiOrigin = publicUrls.APP_URL ? new URL(publicUrls.APP_URL).origin : "";
  if (apiOrigin) {
    checks.push({
      name: "HTTP:API ready",
      run: () => checkApiHealth(apiOrigin),
    });
  }

  const checkedCorsOrigins = new Set();
  for (const [key, label] of PUBLIC_URL_KEYS.slice(1)) {
    if (!publicUrls[key]) {
      continue;
    }
    checks.push({
      name: `HTTP:${label}`,
      run: () => checkFrontend(publicUrls[key]),
    });

    const frontendOrigin = new URL(publicUrls[key]).origin;
    if (apiOrigin && !checkedCorsOrigins.has(frontendOrigin)) {
      checkedCorsOrigins.add(frontendOrigin);
      checks.push({
        name: `CORS:${label}`,
        run: () => checkCors(apiOrigin, frontendOrigin),
      });
    }
  }

  return Promise.all(
    checks.map(async (check) => {
      try {
        await check.run();
        return { check: check.name, ok: true };
      } catch (error) {
        return {
          check: check.name,
          ok: false,
          message: error instanceof Error ? error.message : "检查失败。",
        };
      }
    }),
  );
}

export function parseArguments(argv) {
  const options = {
    envPath: "",
    nginxConfPaths: [],
    selinuxPorts: null,
    json: false,
    minimumCertificateDays: 14,
    network: false,
  };

  for (let index = 0; index < argv.length; index += 1) {
    const argument = argv[index];
    if (argument === "--network") {
      options.network = true;
    } else if (argument === "--json") {
      options.json = true;
    } else if (argument === "--env") {
      options.envPath = argv[index + 1] ?? "";
      index += 1;
    } else if (argument.startsWith("--env=")) {
      options.envPath = argument.slice("--env=".length);
    } else if (argument === "--nginx-conf") {
      options.nginxConfPaths.push(argv[index + 1] ?? "");
      index += 1;
    } else if (argument.startsWith("--nginx-conf=")) {
      options.nginxConfPaths.push(argument.slice("--nginx-conf=".length));
    } else if (argument === "--selinux-ports") {
      options.selinuxPorts = parseSelinuxPortsArg(argv[index + 1] ?? "");
      index += 1;
    } else if (argument.startsWith("--selinux-ports=")) {
      options.selinuxPorts = parseSelinuxPortsArg(
        argument.slice("--selinux-ports=".length),
      );
    } else if (argument.startsWith("--min-cert-days=")) {
      options.minimumCertificateDays = Number(
        argument.slice("--min-cert-days=".length),
      );
    } else {
      throw new Error(`不支持的参数：${argument}`);
    }
  }

  if (
    !Number.isInteger(options.minimumCertificateDays) ||
    options.minimumCertificateDays < 1 ||
    options.minimumCertificateDays > 365
  ) {
    throw new Error("--min-cert-days 必须是 1 到 365 的整数。");
  }
  if (
    !options.envPath &&
    !options.network &&
    options.nginxConfPaths.length === 0 &&
    options.selinuxPorts === null
  ) {
    throw new Error(
      "至少指定 --env=<path>、--nginx-conf=<path>、--selinux-ports=<ports> 或 --network。",
    );
  }

  return options;
}

export function loadEnvValues(envPath, runtimeEnvironment = process.env) {
  const fileValues = parseEnv(readFileSync(path.resolve(envPath), "utf8"));
  const values = { ...fileValues };
  const relevantKeys = [
    ...PUBLIC_URL_KEYS.map(([key]) => key),
    "APP_DEBUG",
    "APP_ENV",
    "APP_KEY",
    "CACHE_STORE",
    "CLIENT_SESSION_COOKIE_DOMAIN",
    "DB_CONNECTION",
    "DB_DATABASE",
    "DB_HOST",
    "DB_PASSWORD",
    "DB_USERNAME",
    "INTERNAL_SUBSYSTEM_SECRET",
    "QUEUE_CONNECTION",
    "REDIS_HOST",
    "REDIS_PASSWORD",
    "SESSION_DOMAIN",
    "SESSION_DRIVER",
    "SESSION_HTTP_ONLY",
    "SESSION_SAME_SITE",
    "SESSION_SECURE_COOKIE",
    "TURAIDC_EXTERNAL_QUEUE_WORKER",
  ];

  for (const key of relevantKeys) {
    if (runtimeEnvironment[key] !== undefined) {
      values[key] = runtimeEnvironment[key];
    }
  }
  return values;
}

export function loadNetworkOrigins(values, runtimeEnvironment = process.env) {
  const origins = {};
  const failures = [];
  for (const [key, label, allowPath] of PUBLIC_URL_KEYS) {
    const rawValue = values[key] || runtimeEnvironment[NETWORK_ENV_KEYS[key]];
    try {
      origins[key] = normalizePublicUrl(rawValue, NETWORK_ENV_KEYS[key], {
        allowPath,
      }).public;
    } catch (error) {
      failures.push({
        check: `NETWORK_URL:${label}`,
        ok: false,
        message:
          error instanceof Error
            ? error.message
            : `${NETWORK_ENV_KEYS[key]} 无效。`,
      });
    }
  }
  return { origins, failures };
}

export function evaluateSelinuxPreflight(
  { envPath = "", selinuxPorts = null, nginxConfPaths = [] },
  deps = {},
) {
  const { requiredPorts, skipPortWarning } = resolveSelinuxRequiredPorts(
    { selinuxPorts, nginxConfPaths },
    deps,
  );
  const backendRoot = envPath ? path.dirname(path.resolve(envPath)) : null;
  const selinuxCheck = validateSelinuxReadiness(backendRoot, {
    ...deps,
    requiredPorts,
    skipPortWarning,
  });

  if (!selinuxCheck.enforcing) {
    if (selinuxPorts !== null) {
      return {
        results: [
          {
            check: "selinux-readiness",
            ok: true,
            skipped: true,
            message:
              "当前系统未启用 SELinux Enforcing，已跳过 --selinux-ports 检查。",
          },
        ],
        warnings: [],
      };
    }
    return { results: [], warnings: [] };
  }

  const results = [];
  if (selinuxCheck.failures.length === 0) {
    results.push({
      check: "selinux-readiness",
      ok: true,
      warnings: selinuxCheck.warnings,
    });
  } else {
    results.push(
      ...selinuxCheck.failures.map((failure) => ({ ...failure, ok: false })),
    );
    if (selinuxCheck.warnings.length > 0) {
      results.push({
        check: "selinux-readiness",
        ok: false,
        message: `SELinux 就绪检查存在 ${selinuxCheck.failures.length} 项失败，另有 ${selinuxCheck.warnings.length} 条告警。`,
        warnings: selinuxCheck.warnings,
      });
    }
  }

  return { results, warnings: selinuxCheck.warnings };
}

async function main() {
  const options = parseArguments(process.argv.slice(2));
  const envValues = options.envPath ? loadEnvValues(options.envPath) : {};
  const results = [];

  if (options.envPath) {
    const failures = validateProductionEnv(envValues);
    if (failures.length === 0) {
      results.push({ check: "production-env", ok: true });
    } else {
      results.push(...failures.map((failure) => ({ ...failure, ok: false })));
    }
  }

  if (options.envPath || options.selinuxPorts !== null) {
    const selinuxOutcome = evaluateSelinuxPreflight(options);
    results.push(...selinuxOutcome.results);
    for (const warning of selinuxOutcome.warnings) {
      if (!options.json) {
        console.warn(`[WARN] selinux-readiness: ${warning}`);
      }
    }
  }

  for (const nginxConfPath of options.nginxConfPaths) {
    const socketCheck = validateNginxPhpFpmSockets(nginxConfPath);
    if (socketCheck.failures.length === 0) {
      results.push({ check: `nginx-php-fpm:${nginxConfPath}`, ok: true });
    } else {
      results.push(
        ...socketCheck.failures.map((failure) => ({ ...failure, ok: false })),
      );
    }
  }

  if (options.network) {
    const networkConfiguration = loadNetworkOrigins(envValues);
    results.push(...networkConfiguration.failures);
    if (Object.keys(networkConfiguration.origins).length > 0) {
      results.push(
        ...(await runNetworkChecks(
          networkConfiguration.origins,
          options.minimumCertificateDays,
        )),
      );
    }
  }

  const failed = results.filter((result) => !result.ok);
  if (options.json) {
    console.log(JSON.stringify({ ok: failed.length === 0, results }, null, 2));
  } else {
    for (const result of results) {
      if (result.ok) {
        console.log(
          result.skipped && result.message
            ? `[SKIP] ${result.check}: ${result.message}`
            : `[PASS] ${result.check}`,
        );
      } else {
        console.error(`[FAIL] ${result.check}: ${result.message}`);
      }
    }
  }

  if (failed.length > 0) {
    process.exitCode = 1;
  }
}

const invokedPath = process.argv[1]
  ? pathToFileURL(path.resolve(process.argv[1])).href
  : "";
if (import.meta.url === invokedPath) {
  main().catch((error) => {
    console.error(error instanceof Error ? error.message : String(error));
    process.exitCode = 2;
  });
}
