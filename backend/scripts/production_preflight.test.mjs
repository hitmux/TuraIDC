import assert from "node:assert/strict";
import { mkdtempSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import test from "node:test";

import {
  evaluateSelinuxPreflight,
  extractFastcgiSockets,
  extractNginxListenPorts,
  isReadyPayload,
  loadEnvValues,
  loadNetworkOrigins,
  normalizePublicOrigin,
  normalizePublicUrl,
  parseArguments,
  parseEnv,
  parseHttpPortTOutput,
  parseSelinuxPortsArg,
  resolveSelinuxRequiredPorts,
  validateCorsResponse,
  validateNginxPhpFpmSockets,
  validateProductionEnv,
  validateSelinuxReadiness,
} from "./production_preflight.mjs";

function validProductionEnv() {
  return {
    APP_ENV: "production",
    APP_DEBUG: "false",
    APP_KEY: `base64:${"A".repeat(43)}=`,
    APP_URL: "https://api.release-domain.com",
    FRONTEND_URL: "https://www.release-domain.com",
    CLIENT_CONSOLE_URL: "https://console.release-domain.com",
    ADMIN_URL: "https://admin.release-domain.com",
    CLIENT_SESSION_COOKIE_DOMAIN: ".release-domain.com",
    SESSION_DOMAIN: ".release-domain.com",
    SESSION_SECURE_COOKIE: "true",
    SESSION_HTTP_ONLY: "true",
    SESSION_SAME_SITE: "lax",
    DB_CONNECTION: "mysql",
    DB_HOST: "127.0.0.1",
    DB_DATABASE: "turaidc",
    DB_USERNAME: "TURAIDC_app",
    DB_PASSWORD: ["database", "credential", "987!"].join("-"),
    REDIS_HOST: "127.0.0.1",
    REDIS_PASSWORD: ["redis", "credential", "987!"].join("-"),
    INTERNAL_SUBSYSTEM_SECRET: ["internal", "subsystem", "hmac", "secret", "0123456789abcdef"].join("-"),
    CACHE_STORE: "redis",
    SESSION_DRIVER: "file",
    QUEUE_CONNECTION: "database",
  };
}

function validSameOriginSubpathEnv() {
  return {
    ...validProductionEnv(),
    APP_URL: "https://idc.release-domain.com",
    FRONTEND_URL: "https://idc.release-domain.com",
    CLIENT_CONSOLE_URL: "https://idc.release-domain.com/console",
    ADMIN_URL: "https://idc.release-domain.com/admin",
    CLIENT_SESSION_COOKIE_DOMAIN: "",
    SESSION_DOMAIN: "",
  };
}

test("parses quoted dotenv values without logging or expanding them", () => {
  assert.deepEqual(
    parseEnv(
      [
        "# comment",
        "export APP_ENV=production",
        'APP_DEBUG="false"',
        "DB_HOST='127.0.0.1'",
      ].join("\n"),
    ),
    {
      APP_ENV: "production",
      APP_DEBUG: "false",
      DB_HOST: "127.0.0.1",
    },
  );
});

test("accepts a complete multi-origin production configuration", () => {
  assert.deepEqual(validateProductionEnv(validProductionEnv()), []);
});

test("accepts a complete same-origin subpath production configuration", () => {
  assert.deepEqual(validateProductionEnv(validSameOriginSubpathEnv()), []);

  // 同源子路径显式配置主域 Cookie 时仍走完整合法性校验
  const withExplicitCookieDomain = {
    ...validSameOriginSubpathEnv(),
    CLIENT_SESSION_COOKIE_DOMAIN: ".release-domain.com",
    SESSION_DOMAIN: ".release-domain.com",
  };
  assert.deepEqual(validateProductionEnv(withExplicitCookieDomain), []);
});

test("rejects invalid same-origin subpath collisions and mismatched cookie domains", () => {
  // 官网与控制台同源但控制台无子路径
  const missingConsoleSubpath = {
    ...validSameOriginSubpathEnv(),
    FRONTEND_URL: "https://idc.release-domain.com/www",
    CLIENT_CONSOLE_URL: "https://idc.release-domain.com",
  };
  assert.equal(
    validateProductionEnv(missingConsoleSubpath).some(
      (failure) => failure.check === "CLIENT_CONSOLE_URL",
    ),
    true,
  );

  // 同源下前端占用保留后端路径 /api 或 /ws
  const collidingAdminPath = {
    ...validSameOriginSubpathEnv(),
    ADMIN_URL: "https://idc.release-domain.com/api/admin",
  };
  assert.equal(
    validateProductionEnv(collidingAdminPath).some(
      (failure) => failure.check === "ADMIN_URL",
    ),
    true,
  );

  // 三个前端地址重复
  const duplicateFrontends = {
    ...validSameOriginSubpathEnv(),
    ADMIN_URL: "https://idc.release-domain.com/console",
  };
  assert.equal(
    validateProductionEnv(duplicateFrontends).some(
      (failure) => failure.check === "PUBLIC_URLS",
    ),
    true,
  );

  // 跨子域部署禁止留空 CLIENT_SESSION_COOKIE_DOMAIN
  const multiOriginEmptyCookie = {
    ...validProductionEnv(),
    CLIENT_SESSION_COOKIE_DOMAIN: "",
    SESSION_DOMAIN: "",
  };
  assert.equal(
    validateProductionEnv(multiOriginEmptyCookie).some(
      (failure) => failure.check === "CLIENT_SESSION_COOKIE_DOMAIN",
    ),
    true,
  );

  // 同源子路径下 SESSION_DOMAIN 与 CLIENT_SESSION_COOKIE_DOMAIN 不一致
  const mismatchedSessionDomain = {
    ...validSameOriginSubpathEnv(),
    SESSION_DOMAIN: ".release-domain.com",
  };
  assert.equal(
    validateProductionEnv(mismatchedSessionDomain).some(
      (failure) => failure.check === "SESSION_DOMAIN",
    ),
    true,
  );
});

test("rejects unsafe production values without returning credential contents", () => {
  const values = validProductionEnv();
  const secret = ["short", "credential"].join("-");
  values.APP_DEBUG = "true";
  values.APP_URL = "http://127.0.0.1:8000";
  values.DB_PASSWORD = secret.slice(0, 8);

  const failures = validateProductionEnv(values);
  assert.equal(
    failures.some((failure) => failure.check === "APP_DEBUG"),
    true,
  );
  assert.equal(
    failures.some((failure) => failure.check === "APP_URL"),
    true,
  );
  assert.equal(
    failures.some((failure) => failure.check === "DB_PASSWORD"),
    true,
  );
  assert.equal(JSON.stringify(failures).includes(values.DB_PASSWORD), false);
});

test("rejects cookie-domain suffix lookalikes", () => {
  const values = validProductionEnv();
  values.FRONTEND_URL = "https://www.evilrelease-domain.com";

  const failures = validateProductionEnv(values);
  assert.equal(
    failures.some(
      (failure) => failure.check === "CLIENT_SESSION_COOKIE_DOMAIN",
    ),
    true,
  );
});

test("rejects public-suffix cookie domains and malformed Laravel keys", () => {
  const values = validProductionEnv();
  values.CLIENT_SESSION_COOKIE_DOMAIN = ".com";
  values.SESSION_DOMAIN = ".com";
  values.APP_KEY = "base64:not-a-32-byte-laravel-key=";

  const failures = validateProductionEnv(values);
  assert.equal(
    failures.some(
      (failure) => failure.check === "CLIENT_SESSION_COOKIE_DOMAIN",
    ),
    true,
  );
  assert.equal(
    failures.some((failure) => failure.check === "APP_KEY"),
    true,
  );
});

test("normalizes HTTPS roots and clean subpaths while rejecting invalid paths or placeholders", () => {
  assert.equal(
    normalizePublicOrigin("https://api.release-domain.com", "APP_URL"),
    "https://api.release-domain.com",
  );
  assert.throws(() =>
    normalizePublicOrigin("https://api.release-domain.com/api", "APP_URL"),
  );
  assert.throws(() =>
    normalizePublicOrigin("https://api.example.test", "APP_URL"),
  );

  assert.deepEqual(
    normalizePublicUrl("https://idc.release-domain.com/console/", "CLIENT_CONSOLE_URL", {
      allowPath: true,
    }),
    {
      origin: "https://idc.release-domain.com",
      hostname: "idc.release-domain.com",
      path: "/console",
      public: "https://idc.release-domain.com/console",
    },
  );
  assert.throws(() =>
    normalizePublicUrl("https://idc.release-domain.com/bad path", "CLIENT_CONSOLE_URL", {
      allowPath: true,
    }),
  );
});

test("collects valid same-origin network URLs and every invalid public network URL", () => {
  const sameOriginResolved = loadNetworkOrigins(
    {},
    {
      PREFLIGHT_API_URL: "https://idc.release-domain.com",
      PREFLIGHT_WWW_URL: "https://idc.release-domain.com/",
      PREFLIGHT_CONSOLE_URL: "https://idc.release-domain.com/console/",
      PREFLIGHT_ADMIN_URL: "https://idc.release-domain.com/admin",
    },
  );
  assert.equal(sameOriginResolved.failures.length, 0);
  assert.deepEqual(sameOriginResolved.origins, {
    APP_URL: "https://idc.release-domain.com",
    FRONTEND_URL: "https://idc.release-domain.com",
    CLIENT_CONSOLE_URL: "https://idc.release-domain.com/console",
    ADMIN_URL: "https://idc.release-domain.com/admin",
  });

  const invalidResolved = loadNetworkOrigins(
    {},
    {
      PREFLIGHT_API_URL: "http://127.0.0.1:8000",
      PREFLIGHT_WWW_URL: "",
      PREFLIGHT_CONSOLE_URL: "https://console.example.test",
      PREFLIGHT_ADMIN_URL: "https://admin.release-domain.com/admin?x=1",
    },
  );

  assert.equal(invalidResolved.failures.length, 4);
  assert.deepEqual(invalidResolved.origins, {});
});

test("extracts and validates Nginx PHP-FPM unix sockets", () => {
  const confText = [
    "# fastcgi_pass unix:/run/php/php8.2-fpm.sock;",
    "location ~ ^/index\\.php(/|$) {",
    "    fastcgi_pass unix:/run/php/php8.4-fpm.sock;",
    "}",
  ].join("\n");

  assert.deepEqual(extractFastcgiSockets(confText), [
    "/run/php/php8.4-fpm.sock",
  ]);

  const okResult = validateNginxPhpFpmSockets("/etc/nginx/sites-enabled/api.conf", {
    readText: () => confText,
    isSocket: (p) => p === "/run/php/php8.4-fpm.sock",
    discoverSockets: () => ["/run/php/php8.4-fpm.sock"],
  });
  assert.deepEqual(okResult.failures, []);

  const missingResult = validateNginxPhpFpmSockets("/etc/nginx/sites-enabled/api.conf", {
    readText: () => "fastcgi_pass unix:/run/php/php8.3-fpm.sock;",
    isSocket: () => false,
    discoverSockets: () => ["/run/php/php8.4-fpm.sock"],
  });
  assert.equal(missingResult.failures.length, 1);
  assert.match(missingResult.failures[0].message, /php8\.3-fpm\.sock/);
  assert.match(missingResult.failures[0].message, /php8\.4-fpm\.sock/);

  // CentOS Stream 10 默认 PHP-FPM socket
  const centosOk = validateNginxPhpFpmSockets("/etc/nginx/conf.d/turaidc-api.conf", {
    readText: () => "fastcgi_pass unix:/run/php-fpm/www.sock;",
    isSocket: (p) => p === "/run/php-fpm/www.sock",
    discoverSockets: () => ["/run/php-fpm/www.sock"],
  });
  assert.deepEqual(centosOk.failures, []);

  // Remi SCL 多版本并行 PHP 8.4 socket
  const remiOk = validateNginxPhpFpmSockets("/etc/nginx/conf.d/turaidc-api.conf", {
    readText: () => "fastcgi_pass unix:/var/opt/remi/php84/run/php-fpm/www.sock;",
    isSocket: (p) => p === "/var/opt/remi/php84/run/php-fpm/www.sock",
    discoverSockets: () => ["/var/opt/remi/php84/run/php-fpm/www.sock"],
  });
  assert.deepEqual(remiOk.failures, []);

  // 缺失时提示包含 CentOS / Remi 路径口径
  const emptyDiscovery = validateNginxPhpFpmSockets("/etc/nginx/conf.d/turaidc-api.conf", {
    readText: () => "fastcgi_pass unix:/run/php-fpm/www.sock;",
    isSocket: () => false,
    discoverSockets: () => [],
  });
  assert.equal(emptyDiscovery.failures.length, 1);
  assert.match(emptyDiscovery.failures[0].message, /\/run\/php-fpm/);
  assert.match(emptyDiscovery.failures[0].message, /\/var\/opt\/remi\/php\*\/run\/php-fpm/);
});

test("validates SELinux readiness only when enforcing", () => {
  // Disabled / Permissive / 非 Linux 环境直接跳过
  const disabledResult = validateSelinuxReadiness("/opt/turaidc/backend", {
    isEnforcing: () => false,
    readBoolean: () => {
      throw new Error("should not be called");
    },
    readContext: () => {
      throw new Error("should not be called");
    },
  });
  assert.equal(disabledResult.enforcing, false);
  assert.deepEqual(disabledResult.failures, []);
  assert.deepEqual(disabledResult.warnings, []);

  // Enforcing 且全部满足
  const passResult = validateSelinuxReadiness("/opt/turaidc/backend", {
    isEnforcing: () => true,
    readBoolean: () => true,
    readContext: () => "system_u:object_r:httpd_sys_rw_content_t:s0",
    semanagePortOutput:
      "http_port_t                    tcp      80, 81, 443, 8080-8083, 8100, 10080-10083\n",
    pathExists: () => true,
  });
  assert.equal(passResult.enforcing, true);
  assert.deepEqual(passResult.failures, []);
  assert.deepEqual(passResult.warnings, []);

  // Enforcing 且布尔值关闭 + 目录上下文缺失 + http_port_t 缺失端口
  const failResult = validateSelinuxReadiness("/opt/turaidc/backend", {
    isEnforcing: () => true,
    readBoolean: (name) => name === "httpd_can_network_connect",
    readContext: (dir) =>
      dir.endsWith("/storage")
        ? "system_u:object_r:httpd_sys_content_t:s0"
        : "system_u:object_r:httpd_sys_rw_content_t:s0",
    semanagePortOutput:
      "http_cache_port_t              tcp      8080, 8118\nhttp_port_t                    tcp      80, 443, 8081-8083, 8100, 10080-10081, 10083\n",
    pathExists: () => true,
  });
  assert.equal(failResult.enforcing, true);
  assert.equal(failResult.failures.length, 4);
  assert.equal(failResult.failures[0].check, "SELINUX_BOOL:httpd_can_network_connect_db");
  assert.match(failResult.failures[0].message, /setsebool -P httpd_can_network_connect_db 1/);
  assert.equal(failResult.failures[1].check, "SELINUX_CONTEXT:storage");
  assert.match(failResult.failures[1].message, /semanage fcontext -m -t httpd_sys_rw_content_t/);
  assert.match(failResult.failures[1].message, /\|\| sudo semanage fcontext -a -t httpd_sys_rw_content_t/);
  assert.match(failResult.failures[1].message, /restorecon -Rv/);
  assert.equal(failResult.failures[2].check, "SELINUX_PORT:8080");
  assert.match(failResult.failures[2].message, /semanage port/);
  assert.equal(failResult.failures[3].check, "SELINUX_PORT:10082");
  assert.match(failResult.failures[3].message, /semanage port/);

  // 注入 selinuxPorts 数组/集合并通过校验
  const portsArrayResult = validateSelinuxReadiness("/opt/turaidc/backend", {
    isEnforcing: () => true,
    readBoolean: () => true,
    readContext: () => "system_u:object_r:httpd_sys_rw_content_t:s0",
    selinuxPorts: [8080, 8081, 8082, 8083, 8100, 10080, 10081, 10082, 10083],
    pathExists: () => true,
  });
  assert.deepEqual(portsArrayResult.failures, []);
  assert.deepEqual(portsArrayResult.warnings, []);

  // parseHttpPortTOutput 支持单端口与区间解析且忽略其他类型
  const parsedPorts = parseHttpPortTOutput(
    "http_cache_port_t tcp 8080, 8118\nhttp_port_t tcp 80, 443, 8081-8083\n",
  );
  assert.equal(parsedPorts.has(8080), false);
  assert.equal(parsedPorts.has(8081), true);
  assert.equal(parsedPorts.has(8082), true);
  assert.equal(parsedPorts.has(8083), true);

  // 命令缺失或无权读取时优雅降级为 warning，不崩溃
  const unavailableResult = validateSelinuxReadiness("/opt/turaidc/backend", {
    isEnforcing: () => true,
    readBoolean: () => null,
    readContext: () => null,
    readHttpPorts: () => null,
    pathExists: () => true,
  });
  assert.equal(unavailableResult.enforcing, true);
  assert.deepEqual(unavailableResult.failures, []);
  assert.equal(unavailableResult.warnings.length, 7);

  // 可写目录缺失时输出 warning 而非静默跳过
  const missingDirResult = validateSelinuxReadiness("/opt/turaidc/backend", {
    isEnforcing: () => true,
    readBoolean: () => true,
    readContext: () => "system_u:object_r:httpd_sys_rw_content_t:s0",
    selinuxPorts: [8080, 8081, 8082, 8083, 8100, 10080, 10081, 10082, 10083],
    pathExists: (dir) => !dir.endsWith("/public/uploads"),
  });
  assert.equal(missingDirResult.enforcing, true);
  assert.deepEqual(missingDirResult.failures, []);
  assert.equal(missingDirResult.warnings.length, 1);
  assert.match(missingDirResult.warnings[0], /public\/uploads/);

  // 既有 failure 又有 warning 时两者同时返回
  const mixedResult = validateSelinuxReadiness("/opt/turaidc/backend", {
    isEnforcing: () => true,
    readBoolean: (name) => name === "httpd_can_network_connect",
    readContext: () => "system_u:object_r:httpd_sys_rw_content_t:s0",
    selinuxPorts: [8080, 8081, 8082, 8083, 8100, 10080, 10081, 10082, 10083],
    pathExists: (dir) => !dir.endsWith("/public/media"),
  });
  assert.equal(mixedResult.enforcing, true);
  assert.equal(mixedResult.failures.length, 1);
  assert.equal(mixedResult.warnings.length, 1);
  assert.match(mixedResult.warnings[0], /public\/media/);
});

test("resolves SELinux ports from --nginx-conf and --selinux-ports across deployment modes", () => {
  // 1. 解析 listen 指令（忽略注释、unix socket 与 80/443）
  const mixedConf = [
    "# listen 127.0.0.1:9999;",
    "server {",
    "    listen 80;",
    "    listen 443 ssl;",
    "    listen [::]:443 ssl;",
    "    listen 127.0.0.1:8080;",
    "    listen [::1]:8081; listen *:10080;",
    "    listen unix:/run/nginx.sock;",
    "}",
  ].join("\n");
  assert.deepEqual(extractNginxListenPorts(mixedConf), [8080, 8081, 10080]);

  // 2. 独立 :443 模式：不硬失败 9 个倒置 WAF 端口，仅给出 warning
  const standaloneConf = "server { listen 80; listen 443 ssl; listen [::]:443 ssl; }";
  const standaloneResolved = resolveSelinuxRequiredPorts(
    { nginxConfPaths: ["/etc/nginx/conf.d/turaidc-api.conf"] },
    { readText: () => standaloneConf },
  );
  assert.deepEqual(standaloneResolved.requiredPorts, []);
  assert.match(standaloneResolved.skipPortWarning, /80\/443/);

  const standaloneCheck = validateSelinuxReadiness("/opt/turaidc/backend", {
    isEnforcing: () => true,
    readBoolean: () => true,
    readContext: () => "system_u:object_r:httpd_sys_rw_content_t:s0",
    readHttpPorts: () => {
      throw new Error("should not query ports when none required");
    },
    requiredPorts: standaloneResolved.requiredPorts,
    skipPortWarning: standaloneResolved.skipPortWarning,
    pathExists: () => true,
  });
  assert.deepEqual(standaloneCheck.failures, []);
  assert.equal(standaloneCheck.warnings.length, 1);
  assert.match(standaloneCheck.warnings[0], /--selinux-ports/);

  // 3. 倒置 WAF 回环配置：仅校验从配置文件解析到的实际非标端口
  const loopbackConf = [
    "server { listen 127.0.0.1:8080; }",
    "server { listen 127.0.0.1:8081; }",
  ].join("\n");
  const loopbackResolved = resolveSelinuxRequiredPorts(
    { nginxConfPaths: ["/etc/nginx/conf.d/turaidc-loopback.conf"] },
    { readText: () => loopbackConf },
  );
  assert.deepEqual(loopbackResolved.requiredPorts, [8080, 8081]);
  assert.equal(loopbackResolved.skipPortWarning, null);

  const loopbackCheck = validateSelinuxReadiness("/opt/turaidc/backend", {
    isEnforcing: () => true,
    readBoolean: () => true,
    readContext: () => "system_u:object_r:httpd_sys_rw_content_t:s0",
    semanagePortOutput: "http_port_t tcp 80, 443, 8080\n",
    requiredPorts: loopbackResolved.requiredPorts,
    skipPortWarning: loopbackResolved.skipPortWarning,
    pathExists: () => true,
  });
  assert.equal(loopbackCheck.failures.length, 1);
  assert.equal(loopbackCheck.failures[0].check, "SELINUX_PORT:8081");

  // 4. 显式 --selinux-ports 覆盖配置解析并校验证件参数合法性
  assert.deepEqual(parseSelinuxPortsArg("10080, 8080, 8080"), [8080, 10080]);
  assert.throws(() => parseSelinuxPortsArg(""));
  assert.throws(() => parseSelinuxPortsArg("abc"));
  assert.throws(() => parseSelinuxPortsArg("70000"));

  const parsedCli = parseArguments([
    "--env=/opt/turaidc/backend/.env",
    "--selinux-ports=8080,8100,10080",
  ]);
  assert.deepEqual(parsedCli.selinuxPorts, [8080, 8100, 10080]);

  const explicitResolved = resolveSelinuxRequiredPorts(
    {
      selinuxPorts: parsedCli.selinuxPorts,
      nginxConfPaths: ["/etc/nginx/conf.d/standalone.conf"],
    },
    { readText: () => standaloneConf },
  );
  assert.deepEqual(explicitResolved.requiredPorts, [8080, 8100, 10080]);

  const explicitCheck = validateSelinuxReadiness("/opt/turaidc/backend", {
    isEnforcing: () => true,
    readBoolean: () => true,
    readContext: () => "system_u:object_r:httpd_sys_rw_content_t:s0",
    semanagePortOutput: "http_port_t tcp 80, 443, 8080, 8100\n",
    requiredPorts: explicitResolved.requiredPorts,
    skipPortWarning: explicitResolved.skipPortWarning,
    pathExists: () => true,
  });
  assert.equal(explicitCheck.failures.length, 1);
  assert.equal(explicitCheck.failures[0].check, "SELINUX_PORT:10080");

  // 5. 既未传 --nginx-conf 也未传 --selinux-ports：跳过硬校验并提示手动传 --selinux-ports
  const noPortArgsResolved = resolveSelinuxRequiredPorts({});
  assert.deepEqual(noPortArgsResolved.requiredPorts, []);
  assert.match(noPortArgsResolved.skipPortWarning, /--selinux-ports/);

  const noPortArgsCheck = validateSelinuxReadiness("/opt/turaidc/backend", {
    isEnforcing: () => true,
    readBoolean: () => true,
    readContext: () => "system_u:object_r:httpd_sys_rw_content_t:s0",
    readHttpPorts: () => {
      throw new Error("should not query ports when no args given");
    },
    requiredPorts: noPortArgsResolved.requiredPorts,
    skipPortWarning: noPortArgsResolved.skipPortWarning,
    pathExists: () => true,
  });
  assert.deepEqual(noPortArgsCheck.failures, []);
  assert.equal(noPortArgsCheck.warnings.length, 1);
  assert.match(noPortArgsCheck.warnings[0], /--selinux-ports/);
});

test("supports standalone --selinux-ports without --env across enforcing and non-enforcing hosts", () => {
  // 1. parseArguments 接受单独传入 --selinux-ports
  const standaloneArgs = parseArguments(["--selinux-ports=8080,8081,10080"]);
  assert.equal(standaloneArgs.envPath, "");
  assert.deepEqual(standaloneArgs.selinuxPorts, [8080, 8081, 10080]);
  assert.throws(() => parseArguments([]));

  // 2. Enforcing 下未传 backendRoot：跳过 4 个目录上下文检查并输出提示，仍强校验布尔值与 http_port_t 端口
  const enforcingPass = evaluateSelinuxPreflight(standaloneArgs, {
    isEnforcing: () => true,
    readBoolean: () => true,
    readContext: () => {
      throw new Error("directory context check should be skipped when backendRoot is null");
    },
    pathExists: () => {
      throw new Error("pathExists should not be called when backendRoot is null");
    },
    semanagePortOutput: "http_port_t tcp 80, 443, 8080-8081, 10080\n",
  });
  assert.equal(enforcingPass.results.length, 1);
  assert.equal(enforcingPass.results[0].check, "selinux-readiness");
  assert.equal(enforcingPass.results[0].ok, true);
  assert.equal(enforcingPass.warnings.length, 1);
  assert.match(enforcingPass.warnings[0], /跳过可写目录/);

  const enforcingMissingPort = evaluateSelinuxPreflight(standaloneArgs, {
    isEnforcing: () => true,
    readBoolean: () => true,
    readContext: () => {
      throw new Error("directory context check should be skipped when backendRoot is null");
    },
    semanagePortOutput: "http_port_t tcp 80, 443, 8080-8081\n",
  });
  assert.equal(
    enforcingMissingPort.results.some(
      (item) => item.check === "SELINUX_PORT:10080" && item.ok === false,
    ),
    true,
  );

  // 3. 非 Enforcing 宿主单独传入 --selinux-ports：输出明确的 ok:true skipped 条目而非静默空输出
  const nonEnforcingOutcome = evaluateSelinuxPreflight(standaloneArgs, {
    isEnforcing: () => false,
  });
  assert.equal(nonEnforcingOutcome.results.length, 1);
  assert.equal(nonEnforcingOutcome.results[0].check, "selinux-readiness");
  assert.equal(nonEnforcingOutcome.results[0].ok, true);
  assert.equal(nonEnforcingOutcome.results[0].skipped, true);
  assert.match(nonEnforcingOutcome.results[0].message, /未启用 SELinux Enforcing/);
});

test("validates exact credentialed CORS preflight headers", () => {
  const origin = "https://www.release-domain.com";
  const goodHeaders = {
    "access-control-allow-origin": origin,
    "access-control-allow-methods": "GET, POST, OPTIONS",
    "access-control-allow-headers":
      "Authorization, Content-Type, X-Locale, X-Request-Id, X-Idempotency-Key",
    "access-control-allow-credentials": "true",
  };
  assert.deepEqual(validateCorsResponse(origin, 204, goodHeaders), []);

  const failures = validateCorsResponse(origin, 405, {
    ...goodHeaders,
    "access-control-allow-origin": "*",
  });
  assert.equal(failures.length, 2);

  const wildcardFailures = validateCorsResponse(origin, 204, {
    ...goodHeaders,
    "access-control-allow-methods": "*",
    "access-control-allow-headers": "*",
  });
  assert.equal(wildcardFailures.length, 2);
});

test("requires the API readiness response contract", () => {
  assert.equal(
    isReadyPayload({
      code: 0,
      data: {
        status: "ready",
        checks: {
          database: true,
          cache: true,
          storage: true,
          scheduler: true,
          queue: true,
        },
      },
    }),
    true,
  );
  assert.equal(
    isReadyPayload({
      code: 0,
      data: {
        status: "ready",
        checks: {
          database: true,
          cache: true,
          storage: true,
          scheduler: true,
          queue: false,
        },
      },
    }),
    false,
  );
  assert.equal(
    isReadyPayload({ code: 0, data: { status: "alive", checks: {} } }),
    false,
  );
  assert.equal(
    isReadyPayload({
      code: 0,
      data: {
        status: "ready",
        checks: {
          database: true,
          cache: false,
          storage: true,
          scheduler: true,
          queue: true,
        },
      },
    }),
    false,
  );
});

test("rejects missing or short INTERNAL_SUBSYSTEM_SECRET", () => {
  const missingSecret = {
    ...validProductionEnv(),
    INTERNAL_SUBSYSTEM_SECRET: "",
  };
  assert.ok(
    validateProductionEnv(missingSecret).some(
      (item) => item.check === "INTERNAL_SUBSYSTEM_SECRET",
    ),
  );

  const shortSecret = {
    ...validProductionEnv(),
    INTERNAL_SUBSYSTEM_SECRET: "too-short-secret",
  };
  assert.ok(
    validateProductionEnv(shortSecret).some(
      (item) => item.check === "INTERNAL_SUBSYSTEM_SECRET",
    ),
  );
});

test("accepts redis queue with external worker and rejects disabling it", () => {
  const redisDefault = {
    ...validProductionEnv(),
    QUEUE_CONNECTION: "redis",
    TURAIDC_EXTERNAL_QUEUE_WORKER: "true",
  };
  assert.deepEqual(validateProductionEnv(redisDefault), []);

  const redisImplicit = {
    ...validProductionEnv(),
    QUEUE_CONNECTION: "redis",
  };
  assert.deepEqual(validateProductionEnv(redisImplicit), []);

  const redisDisabledWorker = {
    ...validProductionEnv(),
    QUEUE_CONNECTION: "redis",
    TURAIDC_EXTERNAL_QUEUE_WORKER: "false",
  };
  const failures = validateProductionEnv(redisDisabledWorker);
  assert.ok(failures.some((item) => item.check === "TURAIDC_EXTERNAL_QUEUE_WORKER"));

  // 大小写不敏感：QUEUE_CONNECTION=REDIS / DATABASE 同样按归一化规则校验
  const redisUppercase = {
    ...validProductionEnv(),
    QUEUE_CONNECTION: "REDIS",
    TURAIDC_EXTERNAL_QUEUE_WORKER: "true",
  };
  assert.deepEqual(validateProductionEnv(redisUppercase), []);

  const redisUppercaseDisabledWorker = {
    ...validProductionEnv(),
    QUEUE_CONNECTION: "REDIS",
    TURAIDC_EXTERNAL_QUEUE_WORKER: "false",
  };
  assert.ok(
    validateProductionEnv(redisUppercaseDisabledWorker).some(
      (item) => item.check === "TURAIDC_EXTERNAL_QUEUE_WORKER",
    ),
  );

  const databaseUppercase = {
    ...validProductionEnv(),
    QUEUE_CONNECTION: "DATABASE",
  };
  assert.deepEqual(validateProductionEnv(databaseUppercase), []);
});

test("loads process.env.TURAIDC_EXTERNAL_QUEUE_WORKER override over .env file", () => {
  const tempDir = mkdtempSync(path.join(tmpdir(), "turaidc-preflight-test-"));
  const envFile = path.join(tempDir, ".env");
  const prevEnv = process.env.TURAIDC_EXTERNAL_QUEUE_WORKER;

  try {
    const baseLines = Object.entries({
      ...validProductionEnv(),
      QUEUE_CONNECTION: "REDIS",
      TURAIDC_EXTERNAL_QUEUE_WORKER: "true",
    })
      .map(([key, value]) => `${key}=${value}`)
      .join("\n");
    writeFileSync(envFile, `${baseLines}\n`, "utf8");

    // 环境变量覆盖 .env 中的 true 为 false，应触发校验失败
    process.env.TURAIDC_EXTERNAL_QUEUE_WORKER = "false";
    const overriddenToFalse = loadEnvValues(envFile);
    assert.equal(overriddenToFalse.TURAIDC_EXTERNAL_QUEUE_WORKER, "false");
    assert.ok(
      validateProductionEnv(overriddenToFalse).some(
        (item) => item.check === "TURAIDC_EXTERNAL_QUEUE_WORKER",
      ),
    );

    // .env 中为 false，但环境变量覆盖为 true，应通过校验
    writeFileSync(
      envFile,
      `${baseLines.replace("TURAIDC_EXTERNAL_QUEUE_WORKER=true", "TURAIDC_EXTERNAL_QUEUE_WORKER=false")}\n`,
      "utf8",
    );
    process.env.TURAIDC_EXTERNAL_QUEUE_WORKER = "true";
    const overriddenToTrue = loadEnvValues(envFile);
    assert.equal(overriddenToTrue.TURAIDC_EXTERNAL_QUEUE_WORKER, "true");
    assert.deepEqual(validateProductionEnv(overriddenToTrue), []);
  } finally {
    if (prevEnv === undefined) {
      delete process.env.TURAIDC_EXTERNAL_QUEUE_WORKER;
    } else {
      process.env.TURAIDC_EXTERNAL_QUEUE_WORKER = prevEnv;
    }
    rmSync(tempDir, { recursive: true, force: true });
  }
});
