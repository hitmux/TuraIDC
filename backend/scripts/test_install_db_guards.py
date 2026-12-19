"""验证 install_db.py / reset_init_and_migrate_idc_dump.py / migrate_dump_strip.py 的生产守卫与参数透传。"""

from __future__ import annotations

import os
import stat
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

import install_db
import migrate_dump_strip
import reset_init_and_migrate_idc_dump


SCRIPTS_DIR = Path(__file__).resolve().parent


class InstallDbGuardTest(unittest.TestCase):
    @unittest.skipUnless(hasattr(os, "O_NOFOLLOW"), "需要 O_NOFOLLOW")
    def test_explicit_migration_log_does_not_follow_final_symlink(self):
        with tempfile.TemporaryDirectory() as directory:
            target = Path(directory) / "existing.log"
            target.write_text("retain", encoding="utf-8")
            link = Path(directory) / "migration.log"
            link.symlink_to(target)

            with self.assertRaises(OSError):
                reset_init_and_migrate_idc_dump.TeeLogger(reset_init_and_migrate_idc_dump.resolve_log_file(str(link)))
            self.assertEqual(target.read_text(encoding="utf-8"), "retain")

    @unittest.skipUnless(hasattr(os, "fchmod"), "需要 POSIX 文件权限")
    def test_migration_logger_tightens_permissions_before_first_message(self):
        with tempfile.TemporaryDirectory() as directory:
            log_file = Path(directory) / "migration.log"
            log_file.touch(mode=0o644)
            logger = reset_init_and_migrate_idc_dump.TeeLogger(log_file)
            try:
                self.assertEqual(stat.S_IMODE(log_file.stat().st_mode), 0o600)
            finally:
                logger.close()

    def test_production_reset_is_rejected_without_exact_confirm(self):
        with self.assertRaises(install_db.InstallDbError):
            install_db.guard_reset_allowed(
                "production",
                "turaidc_prod",
                reset=True,
                confirm_production_reset="",
            )

        with self.assertRaises(install_db.InstallDbError):
            install_db.guard_reset_allowed(
                "production",
                "turaidc_prod",
                reset=True,
                confirm_production_reset="wrong_db",
            )

        install_db.guard_reset_allowed(
            "production",
            "turaidc_prod",
            reset=True,
            confirm_production_reset="turaidc_prod",
        )

        # local 环境允许 --reset（无需二次确认）
        install_db.guard_reset_allowed(
            "local",
            "turaidc_local",
            reset=True,
            confirm_production_reset="",
        )

    def test_shell_app_env_production_also_blocks_reset(self):
        old_env = os.environ.get("APP_ENV")
        os.environ["APP_ENV"] = "production"
        try:
            with self.assertRaises(install_db.InstallDbError):
                install_db.guard_reset_allowed(
                    "local",
                    "turaidc_local",
                    reset=True,
                    confirm_production_reset="",
                )
        finally:
            if old_env is None:
                os.environ.pop("APP_ENV", None)
            else:
                os.environ["APP_ENV"] = old_env

    def test_install_db_cli_dry_run_supports_env_and_target_db_and_blocks_prod_reset(self):
        with tempfile.TemporaryDirectory() as tmpdir:
            env_path = Path(tmpdir) / ".env.prod"
            env_path.write_text(
                "\n".join(
                    [
                        "APP_ENV=production",
                        "APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=",
                        "DB_CONNECTION=mysql",
                        "DB_HOST=127.0.0.1",
                        "DB_PORT=3306",
                        "DB_DATABASE=prod_finance",
                        "DB_USERNAME=prod_user",
                        "DB_PASSWORD=secret-not-logged",
                        "INSTALL_ADMIN_PASSWORD=StrongAdminPass#2026",
                    ]
                )
                + "\n",
                encoding="utf-8",
            )

            blocked = subprocess.run(
                [
                    sys.executable,
                    "-B",
                    str(SCRIPTS_DIR / "install_db.py"),
                    "--env",
                    str(env_path),
                    "--target-db",
                    "override_db",
                    "--reset",
                    "--dry-run",
                ],
                capture_output=True,
                text=True,
                encoding="utf-8",
            )
            self.assertNotEqual(blocked.returncode, 0)
            self.assertIn("禁止直接执行 --reset", blocked.stderr)
            self.assertNotIn("secret-not-logged", blocked.stdout + blocked.stderr)
            self.assertNotIn("StrongAdminPass#2026", blocked.stdout + blocked.stderr)

            confirmed = subprocess.run(
                [
                    sys.executable,
                    "-B",
                    str(SCRIPTS_DIR / "install_db.py"),
                    "--env",
                    str(env_path),
                    "--target-db",
                    "override_db",
                    "--reset",
                    "--confirm-production-reset=override_db",
                    "--dry-run",
                ],
                capture_output=True,
                text=True,
                encoding="utf-8",
            )
            self.assertEqual(confirmed.returncode, 0, confirmed.stderr)
            self.assertIn("/override_db", confirmed.stdout)
            self.assertNotIn("secret-not-logged", confirmed.stdout + confirmed.stderr)
            self.assertNotIn("StrongAdminPass#2026", confirmed.stdout + confirmed.stderr)

    def test_artisan_uses_explicit_target_instead_of_inherited_database_url(self):
        with tempfile.TemporaryDirectory() as tmpdir:
            env_path = Path(tmpdir) / ".env"
            env_path.write_text(
                "APP_ENV=local\nAPP_KEY=synthetic\nDB_CONNECTION=mysql\n"
                "DB_HOST=127.0.0.1\nDB_DATABASE=local_db\nDB_USERNAME=local_user\n"
                "INSTALL_ADMIN_PASSWORD=synthetic-admin-password\n",
                encoding="utf-8",
            )

            args = ["install_db.py", "--env", str(env_path), "--target-db", "override_db", "--dry-run"]
            with (
                patch.object(sys, "argv", args),
                patch.object(install_db, "ENV_FILE", install_db.ENV_FILE),
                patch.dict(os.environ, {"DB_URL": "mysql://localhost/other_db"}),
                patch.object(install_db, "run_command") as run_command,
            ):
                self.assertEqual(0, install_db.main())

            artisan_envs = [call.kwargs["env"] for call in run_command.call_args_list]
            self.assertTrue(artisan_envs)
            for env in artisan_envs:
                self.assertEqual("override_db", env["DB_DATABASE"])
                self.assertEqual("", env["DB_URL"])

    def test_reset_init_and_migrate_forwards_env_and_target_db(self):
        env_path = Path("/tmp/custom.env")
        cmd = reset_init_and_migrate_idc_dump.build_install_command(
            True,
            env_file=env_path,
            target_db="staging_idc",
            confirm_production_reset="staging_idc",
        )
        self.assertIn("--reset", cmd)
        self.assertIn("--dry-run", cmd)
        self.assertEqual(cmd[cmd.index("--env") + 1], str(env_path))
        self.assertEqual(cmd[cmd.index("--target-db") + 1], "staging_idc")
        self.assertEqual(cmd[cmd.index("--confirm-production-reset") + 1], "staging_idc")

    def test_migrate_dump_strip_blocks_production_and_cleans_temp_file(self):
        with self.assertRaises(migrate_dump_strip.MigrationError):
            migrate_dump_strip.guard_production_destructive_import(
                "production",
                "prod_db",
                dry_run=False,
                confirm_production_reset="",
            )

        with tempfile.TemporaryDirectory() as tmpdir:
            dump_path = Path(tmpdir) / "legacy.sql"
            dump_path.write_text(
                "SET @@SESSION.SQL_LOG_BIN= 0;\nINSERT INTO `users` VALUES (1, 'a');\n",
                encoding="utf-8",
            )
            env_path = Path(tmpdir) / ".env"
            env_path.write_text(
                "\n".join(
                    [
                        "APP_ENV=production",
                        "DB_HOST=127.0.0.1",
                        "DB_PORT=3306",
                        "DB_DATABASE=prod_db",
                        "DB_USERNAME=prod_user",
                        "DB_PASSWORD=secret",
                    ]
                )
                + "\n",
                encoding="utf-8",
            )

            blocked = subprocess.run(
                [
                    sys.executable,
                    "-B",
                    str(SCRIPTS_DIR / "migrate_dump_strip.py"),
                    "--dump",
                    str(dump_path),
                    "--env",
                    str(env_path),
                ],
                capture_output=True,
                text=True,
                encoding="utf-8",
            )
            self.assertNotEqual(blocked.returncode, 0)
            self.assertIn("禁止直接 TRUNCATE", blocked.stderr)
            self.assertFalse((Path(tmpdir) / "legacy_filtered.sql").exists())

            dry = subprocess.run(
                [
                    sys.executable,
                    "-B",
                    str(SCRIPTS_DIR / "migrate_dump_strip.py"),
                    "--dump",
                    str(dump_path),
                    "--env",
                    str(env_path),
                    "--dry-run",
                ],
                capture_output=True,
                text=True,
                encoding="utf-8",
            )
            self.assertEqual(dry.returncode, 0, dry.stderr)
            self.assertFalse((Path(tmpdir) / "legacy_filtered.sql").exists())


if __name__ == "__main__":
    unittest.main()
