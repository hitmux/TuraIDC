import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import {
  chmodSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  rmSync,
  statSync,
  writeFileSync,
} from "node:fs";
import os from "node:os";
import path from "node:path";
import test from "node:test";
import { fileURLToPath } from "node:url";
import { gunzipSync } from "node:zlib";

const scriptDirectory = path.dirname(fileURLToPath(import.meta.url));
const backupScript = path.join(scriptDirectory, "backup_mysql.sh");

function createFakeMysqldump(
  binDir,
  {
    shouldFail = false,
    capturedDefaultsPath,
    capturedArgsPath = "",
    helpFlavor = "oracle",
    largeHelp = false,
  },
) {
  const dumpPath = path.join(binDir, "mysqldump");
  const helpNoise = largeHelp
    ? "seq 1 4000 | sed 's/^/-- option line /'\n"
    : "";
  const sslHelp =
    helpFlavor === "mariadb"
      ? '  echo "  --ssl-verify-server-cert"\n  echo "  --skip-ssl-verify-server-cert"'
      : '  echo "  --ssl-mode=name"';
  const captureArgs = capturedArgsPath
    ? `printf '%s\\n' "$@" > "${capturedArgsPath}"`
    : "";
  const script = `#!/usr/bin/env bash
set -euo pipefail
if [ "\${1:-}" = "--no-defaults" ] && [ "\${2:-}" = "--help" ]; then
  echo "  --set-gtid-purged[=name]"
${sslHelp}
  ${helpNoise}exit 0
fi
${captureArgs}
for arg in "$@"; do
  case "$arg" in
    --defaults-file=*)
      defaults_file="\${arg#--defaults-file=}"
      test "$(stat -c %a "$defaults_file")" = 600
      cp "$defaults_file" "${capturedDefaultsPath}"
      ;;
  esac
done
${
  shouldFail
    ? 'echo "-- partial dump" ; echo "mysqldump: simulated error" >&2 ; exit 2'
    : 'echo "-- MySQL dump 10.13"; echo "CREATE TABLE t (id INT);"; echo "INSERT INTO t VALUES (1);"'
}
`;
  writeFileSync(dumpPath, script, { mode: 0o755 });
  chmodSync(dumpPath, 0o755);
  return dumpPath;
}

test("backup_mysql.sh preserves quotes/special chars in password and enforces 0600/0700 permissions", () => {
  const workDir = mkdtempSync(path.join(os.tmpdir(), "turaidc-backup-test-"));
  try {
    const backupDir = path.join(workDir, "backups");
    const envPath = path.join(workDir, ".env");
    const capturedDefaults = path.join(workDir, "captured-defaults.cnf");
    const fakeDump = createFakeMysqldump(workDir, {
      capturedDefaultsPath: capturedDefaults,
    });

    // 模拟 InstallService::formatEnvValue 生成的双引号转义密码：含单引号、双引号、反斜杠、$、#
    writeFileSync(
      envPath,
      [
        "DB_HOST=127.0.0.1",
        "DB_PORT=3306",
        "DB_DATABASE=turaidc_test",
        'DB_USERNAME="idc_user"',
        'DB_PASSWORD="p\'a\\"s\\\\w\\$#123"',
      ].join("\n") + "\n",
      { mode: 0o600 },
    );

    const result = spawnSync("bash", [backupScript], {
      encoding: "utf8",
      env: {
        ...process.env,
        ENV_FILE: envPath,
        BACKUP_DIR: backupDir,
        MYSQLDUMP_BIN: fakeDump,
      },
    });

    assert.equal(result.status, 0, result.stderr || result.stdout);

    // 校验备份目录与文件权限
    const dirMode = statSync(backupDir).mode & 0o777;
    assert.equal(
      dirMode,
      0o700,
      `期望目录权限 0700，实际 ${dirMode.toString(8)}`,
    );

    const files = readdirSync(backupDir);
    assert.equal(
      files.length,
      1,
      `期望仅 1 个最终备份文件，实际：${files.join(", ")}`,
    );
    assert.match(files[0], /^turaidc_test_\d{8}_\d{6}\.sql\.gz$/);

    const backupFile = path.join(backupDir, files[0]);
    const fileMode = statSync(backupFile).mode & 0o777;
    assert.equal(
      fileMode,
      0o600,
      `期望备份文件权限 0600，实际 ${fileMode.toString(8)}`,
    );

    // 校验解压内容完整
    const sqlText = gunzipSync(readFileSync(backupFile)).toString("utf8");
    assert.match(sqlText, /CREATE TABLE t/);

    // 校验密码未被 tr -d 破坏，且双引号/反斜杠正确转义
    const defaultsText = readFileSync(capturedDefaults, "utf8");
    assert.match(defaultsText, /password="p'a\\"s\\\\w\$#123"/);
  } finally {
    rmSync(workDir, { recursive: true, force: true });
  }
});

test("backup_mysql.sh supplies DB_SOCKET instead of the host and port", () => {
  const workDir = mkdtempSync(path.join(os.tmpdir(), "turaidc-backup-socket-"));
  try {
    const envPath = path.join(workDir, ".env");
    const capturedDefaults = path.join(workDir, "captured-defaults.cnf");
    const fakeDump = createFakeMysqldump(workDir, {
      capturedDefaultsPath: capturedDefaults,
    });
    writeFileSync(
      envPath,
      [
        "DB_HOST=127.0.0.1",
        "DB_PORT=3307",
        "DB_DATABASE=turaidc_test",
        "DB_USERNAME=idc_user",
        'DB_SOCKET="/tmp/mysql instance/test.sock"',
      ].join("\n") + "\n",
      { mode: 0o600 },
    );

    const result = spawnSync("bash", [backupScript], {
      encoding: "utf8",
      env: {
        ...process.env,
        ENV_FILE: envPath,
        BACKUP_DIR: path.join(workDir, "backups"),
        MYSQLDUMP_BIN: fakeDump,
      },
    });

    assert.equal(result.status, 0, result.stderr || result.stdout);
    const defaults = readFileSync(capturedDefaults, "utf8");
    assert.match(defaults, /^protocol=socket$/m);
    assert.match(defaults, /^socket="\/tmp\/mysql instance\/test\.sock"$/m);
    assert.doesNotMatch(defaults, /^(host|port)=/m);
  } finally {
    rmSync(workDir, { recursive: true, force: true });
  }
});

test("backup_mysql.sh leaves no partial .sql.gz or .tmp files when mysqldump fails", () => {
  const workDir = mkdtempSync(path.join(os.tmpdir(), "turaidc-backup-fail-"));
  try {
    const backupDir = path.join(workDir, "backups");
    const envPath = path.join(workDir, ".env");
    const capturedDefaults = path.join(workDir, "captured-defaults.cnf");
    const fakeDump = createFakeMysqldump(workDir, {
      shouldFail: true,
      capturedDefaultsPath: capturedDefaults,
    });

    writeFileSync(
      envPath,
      [
        "DB_HOST=127.0.0.1",
        "DB_PORT=3306",
        "DB_DATABASE=turaidc_fail",
        "DB_USERNAME=idc_user",
        "DB_PASSWORD='single\"quoted$pass'",
      ].join("\n") + "\n",
      { mode: 0o600 },
    );

    const result = spawnSync("bash", [backupScript], {
      encoding: "utf8",
      env: {
        ...process.env,
        ENV_FILE: envPath,
        BACKUP_DIR: backupDir,
        MYSQLDUMP_BIN: fakeDump,
      },
    });

    assert.notEqual(result.status, 0, "mysqldump 失败时脚本必须返回非零退出码");

    const remaining = readdirSync(backupDir);
    assert.deepEqual(
      remaining,
      [],
      `导出失败后不应残留任何半成品文件，实际残留：${remaining.join(", ")}`,
    );

    // 同时确认单引号内含双引号与 $ 的密码也完整保留
    const defaultsText = readFileSync(capturedDefaults, "utf8");
    assert.match(defaultsText, /password="single\\"quoted\$pass"/);
  } finally {
    rmSync(workDir, { recursive: true, force: true });
  }
});

test("backup_mysql.sh handles large --help output without SIGPIPE failure", () => {
  const workDir = mkdtempSync(
    path.join(os.tmpdir(), "turaidc-backup-sigpipe-"),
  );
  try {
    const backupDir = path.join(workDir, "backups");
    const envPath = path.join(workDir, ".env");
    const capturedDefaults = path.join(workDir, "captured-defaults.cnf");
    const fakeDump = createFakeMysqldump(workDir, {
      capturedDefaultsPath: capturedDefaults,
      largeHelp: true,
    });

    writeFileSync(
      envPath,
      [
        "DB_HOST=127.0.0.1",
        "DB_PORT=3306",
        "DB_DATABASE=turaidc_sigpipe",
        "DB_USERNAME=idc_user",
        "DB_PASSWORD=safe_password_123",
      ].join("\n") + "\n",
      { mode: 0o600 },
    );

    const result = spawnSync("bash", [backupScript], {
      encoding: "utf8",
      env: {
        ...process.env,
        ENV_FILE: envPath,
        BACKUP_DIR: backupDir,
        MYSQLDUMP_BIN: fakeDump,
      },
    });

    assert.equal(result.status, 0, result.stderr || result.stdout);
  } finally {
    rmSync(workDir, { recursive: true, force: true });
  }
});

test("backup_mysql.sh rejects non-numeric DB_PORT, RETENTION_DAYS, and newline control chars", () => {
  const workDir = mkdtempSync(
    path.join(os.tmpdir(), "turaidc-backup-validate-"),
  );
  try {
    const backupDir = path.join(workDir, "backups");
    const envPath = path.join(workDir, ".env");
    const capturedDefaults = path.join(workDir, "captured-defaults.cnf");
    const fakeDump = createFakeMysqldump(workDir, {
      capturedDefaultsPath: capturedDefaults,
    });

    // 非法 DB_PORT
    writeFileSync(
      envPath,
      "DB_HOST=127.0.0.1\nDB_PORT=3306abc\nDB_DATABASE=turaidc_bad\nDB_USERNAME=u\nDB_PASSWORD=p\n",
      { mode: 0o600 },
    );
    let res = spawnSync("bash", [backupScript], {
      encoding: "utf8",
      env: {
        ...process.env,
        ENV_FILE: envPath,
        BACKUP_DIR: backupDir,
        MYSQLDUMP_BIN: fakeDump,
      },
    });
    assert.notEqual(res.status, 0);
    assert.match(res.stderr, /DB_PORT/);

    // 非法 RETENTION_DAYS
    writeFileSync(
      envPath,
      "DB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=turaidc_bad\nDB_USERNAME=u\nDB_PASSWORD=p\n",
      { mode: 0o600 },
    );
    res = spawnSync("bash", [backupScript], {
      encoding: "utf8",
      env: {
        ...process.env,
        ENV_FILE: envPath,
        BACKUP_DIR: backupDir,
        MYSQLDUMP_BIN: fakeDump,
        BACKUP_RETENTION_DAYS: "-5",
      },
    });
    assert.notEqual(res.status, 0);
    assert.match(res.stderr, /RETENTION_DAYS/);

    // 密码含换行控制字符（.cnf 注入企图）
    writeFileSync(
      envPath,
      'DB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=turaidc_bad\nDB_USERNAME=u\nDB_PASSWORD="p\\n[mysqldump]\\nuser=evil"\n',
      { mode: 0o600 },
    );
    res = spawnSync("bash", [backupScript], {
      encoding: "utf8",
      env: {
        ...process.env,
        ENV_FILE: envPath,
        BACKUP_DIR: backupDir,
        MYSQLDUMP_BIN: fakeDump,
      },
    });
    assert.notEqual(res.status, 0);
    assert.match(res.stderr, /非法换行控制字符/);
  } finally {
    rmSync(workDir, { recursive: true, force: true });
  }
});

test("backup_mysql.sh narrows expired cleanup strictly to current DB_DATABASE prefix", () => {
  const workDir = mkdtempSync(
    path.join(os.tmpdir(), "turaidc-backup-cleanup-"),
  );
  try {
    const backupDir = path.join(workDir, "backups");
    const envPath = path.join(workDir, ".env");
    const capturedDefaults = path.join(workDir, "captured-defaults.cnf");
    const fakeDump = createFakeMysqldump(workDir, {
      capturedDefaultsPath: capturedDefaults,
    });
    const scriptText = readFileSync(backupScript, "utf8");
    assert.match(scriptText, /-name "\$\{DB_DATABASE\}_\*\.sql\.gz"/);

    writeFileSync(
      envPath,
      "DB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=turaidc_main\nDB_USERNAME=u\nDB_PASSWORD=p\n",
      { mode: 0o600 },
    );
    const res = spawnSync("bash", [backupScript], {
      encoding: "utf8",
      env: {
        ...process.env,
        ENV_FILE: envPath,
        BACKUP_DIR: backupDir,
        MYSQLDUMP_BIN: fakeDump,
      },
    });
    assert.equal(res.status, 0, res.stderr || res.stdout);
  } finally {
    rmSync(workDir, { recursive: true, force: true });
  }
});

test("backup_mysql.sh enforces TLS verification rules for Oracle and MariaDB mysqldump and rejects CA conflict", () => {
  const workDir = mkdtempSync(path.join(os.tmpdir(), "turaidc-backup-tls-"));
  try {
    const backupDir = path.join(workDir, "backups");
    const envPath = path.join(workDir, ".env");
    const capturedDefaults = path.join(workDir, "captured-defaults.cnf");
    const capturedArgs = path.join(workDir, "captured-args.txt");

    // 1. MYSQL_ATTR_SSL_CA + MYSQL_SSL_VERIFY_SERVER_CERT=false 必须报错拒绝
    const oracleDump = createFakeMysqldump(workDir, {
      capturedDefaultsPath: capturedDefaults,
      capturedArgsPath: capturedArgs,
      helpFlavor: "oracle",
    });
    writeFileSync(
      envPath,
      "DB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=turaidc_tls\nDB_USERNAME=u\nDB_PASSWORD=p\nMYSQL_ATTR_SSL_CA=/etc/ssl/ca.pem\nMYSQL_SSL_VERIFY_SERVER_CERT=false\n",
      { mode: 0o600 },
    );
    let res = spawnSync("bash", [backupScript], {
      encoding: "utf8",
      env: {
        ...process.env,
        ENV_FILE: envPath,
        BACKUP_DIR: backupDir,
        MYSQLDUMP_BIN: oracleDump,
      },
    });
    assert.notEqual(res.status, 0);
    assert.match(res.stderr, /冲突/);

    // 2. Oracle mysqldump + MYSQL_SSL_VERIFY_SERVER_CERT=false -> --ssl-mode=REQUIRED 且输出 [WARN]
    writeFileSync(
      envPath,
      "DB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=turaidc_tls\nDB_USERNAME=u\nDB_PASSWORD=p\nMYSQL_SSL_VERIFY_SERVER_CERT=false\n",
      { mode: 0o600 },
    );
    res = spawnSync("bash", [backupScript], {
      encoding: "utf8",
      env: {
        ...process.env,
        ENV_FILE: envPath,
        BACKUP_DIR: backupDir,
        MYSQLDUMP_BIN: oracleDump,
      },
    });
    assert.equal(res.status, 0, res.stderr || res.stdout);
    assert.match(res.stderr, /\[WARN\]/);
    assert.match(readFileSync(capturedArgs, "utf8"), /^--ssl-mode=REQUIRED$/m);

    // 3. Oracle mysqldump + MYSQL_ATTR_SSL_CA -> --ssl-mode=VERIFY_IDENTITY
    writeFileSync(
      envPath,
      "DB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=turaidc_tls\nDB_USERNAME=u\nDB_PASSWORD=p\nMYSQL_ATTR_SSL_CA=/etc/ssl/ca.pem\n",
      { mode: 0o600 },
    );
    res = spawnSync("bash", [backupScript], {
      encoding: "utf8",
      env: {
        ...process.env,
        ENV_FILE: envPath,
        BACKUP_DIR: backupDir,
        MYSQLDUMP_BIN: oracleDump,
      },
    });
    assert.equal(res.status, 0, res.stderr || res.stdout);
    assert.match(
      readFileSync(capturedArgs, "utf8"),
      /^--ssl-mode=VERIFY_IDENTITY$/m,
    );

    // 4. MariaDB mysqldump + MYSQL_SSL_VERIFY_SERVER_CERT=false -> --skip-ssl-verify-server-cert 且输出 [WARN]
    const mariadbDump = createFakeMysqldump(workDir, {
      capturedDefaultsPath: capturedDefaults,
      capturedArgsPath: capturedArgs,
      helpFlavor: "mariadb",
    });
    writeFileSync(
      envPath,
      "DB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=turaidc_tls\nDB_USERNAME=u\nDB_PASSWORD=p\nMYSQL_SSL_VERIFY_SERVER_CERT=false\n",
      { mode: 0o600 },
    );
    res = spawnSync("bash", [backupScript], {
      encoding: "utf8",
      env: {
        ...process.env,
        ENV_FILE: envPath,
        BACKUP_DIR: backupDir,
        MYSQLDUMP_BIN: mariadbDump,
      },
    });
    assert.equal(res.status, 0, res.stderr || res.stdout);
    assert.match(res.stderr, /\[WARN\]/);
    assert.match(
      readFileSync(capturedArgs, "utf8"),
      /^--skip-ssl-verify-server-cert$/m,
    );
  } finally {
    rmSync(workDir, { recursive: true, force: true });
  }
});
