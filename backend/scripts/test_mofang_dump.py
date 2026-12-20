"""魔方 SQL dump 预检回归，使用合成数据，无需数据库。"""

import unittest
from decimal import Decimal
from pathlib import Path
from tempfile import TemporaryDirectory
from unittest.mock import MagicMock, patch

from count_mofang_rows import count_rows
from mofang_to_turaidc_migrator import DbConfig, DumpScanner, FieldMap, Migrator, SqlDumpError, TableMapper


class DumpScannerTest(unittest.TestCase):
    def setUp(self):
        directory = TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.dump = Path(directory.name) / "fixture.sql"

    def scanner(self, sql):
        self.dump.write_bytes(sql.encode("utf-8") if isinstance(sql, str) else sql)
        scanner = DumpScanner(self.dump)
        scanner.pre_scan_create_tables()
        return scanner

    def test_mysqldump_insert_forms_preserve_original_values(self):
        sql = r'''/*!40101 SET NAMES utf8mb4 */;
-- 文件头注释 ; ' ""
CREATE TABLE IF NOT EXISTS `shd_fixture` (
  `id` int NOT NULL, `values` varchar(200) DEFAULT '();',
  `data,raw` text, `amount` decimal(10,2), PRIMARY KEY (`id`),
  KEY `idx_values` (`values`(16))
) ENGINE=InnoDB;
INSERT
INTO `shd_fixture` (`values`, `id`, `data,raw`, `amount`)
VALUES ('首行;
次行; it''s (good), -- # /* plain */', 1, "double ""quote""", -12.50),
('末尾半行;\\路径\n换行', 2, _binary 'a\'b\t\Z', +1.2e+3);
INSERT INTO `shd_fixture` VALUES (3, 0xE4B8ADE69687, X'613B62', NULL);
INSERT INTO `shd_fixture` VALUES (4, 'contains "" literally', 'still here', .5); # 行注释 ;
'''
        sql = "\ufeff" + sql.replace("\n", "\r\n")
        self.assertEqual(list(self.scanner(sql).scan()), [
            ("shd_fixture", ["values", "id", "data,raw", "amount"], [
                ("首行;\r\n次行; it's (good), -- # /* plain */", 1, 'double "quote"', Decimal("-12.50")),
                ("末尾半行;\\路径\n换行", 2, "a'b\t\x1a", Decimal("1200")),
            ]),
            ("shd_fixture", ["id", "values", "data,raw", "amount"], [(3, "中文", "a;b", None)]),
            ("shd_fixture", ["id", "values", "data,raw", "amount"], [(4, 'contains "" literally', "still here", Decimal(".5"))]),
        ])

        self.assertEqual(count_rows(self.dump), {"shd_fixture": 4})

    def test_comments_and_adjacent_statements_do_not_hide_records(self):
        sql = """# INSERT INTO fixture (id) VALUES (0);
/* quoted: ' "
 * INSERT INTO fixture (id) VALUES (0); */
CREATE TABLE fixture (id int);
INSERT /* comment */ INTO fixture (ID) VALUES (1);INSERT INTO fixture (id) VALUES (2);"""
        self.assertEqual(list(self.scanner(sql).scan()), [
            ("fixture", ["id"], [(1,)]),
            ("fixture", ["id"], [(2,)]),
        ])

    def test_invalid_dump_is_rejected(self):
        cases = {
            "short row": "INSERT INTO t (id, body) VALUES (1);",
            "long row": "INSERT INTO t (id) VALUES (1, 'extra');",
            "no columns": "INSERT INTO t VALUES (1);",
            "duplicate columns": "INSERT INTO t (id, ID) VALUES (1, 2);",
            "empty column list": "INSERT INTO t () VALUES (1);",
            "empty value list": "INSERT INTO t (id) VALUES;",
            "empty tuple": "INSERT INTO t (id) VALUES ();",
            "missing value": "INSERT INTO t (id, body) VALUES (1,);",
            "missing tuple separator": "INSERT INTO t (id) VALUES (1)(2);",
            "trailing tuple separator": "INSERT INTO t (id) VALUES (1),;",
            "unfinished quote": "INSERT INTO t (body) VALUES ('fixture;",
            "unfinished tuple": "INSERT INTO t (id) VALUES (1;",
            "unfinished statement": "INSERT INTO t (id) VALUES (1)",
            "unfinished comment": "INSERT INTO t (id) VALUES (1); /* fixture",
            "unsupported value": "INSERT INTO t (id) VALUES (DEFAULT);",
            "unsupported statement": "REPLACE INTO t (id) VALUES (1);",
            "unsupported update": "UPDATE t SET id=2;",
            "unsupported MySQL executable comment": "/*!40101 INSERT INTO t (id) VALUES (1) */;",
            "unsupported MariaDB executable comment": "/*M!100001\nREPLACE INTO t (id) VALUES (1) */;",
            "missing preceding semicolon": "LOCK TABLES t WRITE\nINSERT INTO t (id) VALUES (1);",
            "invalid UTF-8": b"INSERT INTO t (body) VALUES ('\xff');",
            "invalid hex UTF-8": "INSERT INTO t (body) VALUES (0xFF);",
            "inconsistent DDL": "CREATE TABLE t (id int); CREATE TABLE t (body text);",
            "unknown explicit column": "CREATE TABLE t (id int, body text); INSERT INTO t (id, other) VALUES (1, 'x');",
        }
        for name, sql in cases.items():
            with self.subTest(name=name), self.assertRaises(SqlDumpError):
                list(self.scanner(sql).scan())

    def migrator(self, sql, mappers=None, **options):
        self.dump.write_bytes(sql.encode("utf-8") if isinstance(sql, str) else sql)
        if mappers is None:
            mappers = [
                TableMapper("shd_fixture", "fixture", [FieldMap("id", "id")]),
                TableMapper("shd_other", "other", [FieldMap("id", "id")]),
            ]
        return Migrator(self.dump, DbConfig(), mappers=mappers, truncate_first=True, **options)

    def test_preflight_rejects_missing_records_and_errors_before_target_connect(self):
        valid = "INSERT INTO shd_fixture (id) VALUES (1);"
        cases = (
            ("", None),
            ("CREATE TABLE shd_fixture (id int);", None),
            ("INSERT INTO other (id) VALUES (1);", None),
            (valid, {"shd_fixture", "shd_other"}),
            (valid, {"unmapped"}),
            (valid + "INSERT INTO shd_other (id) VALUES (2, 3);", None),
            (valid + "INSERT INTO shd_other (id) VALUES (2)", None),
            (valid.encode() + b"\xff", None),
        )
        for sql, only_tables in cases:
            with self.subTest(sql=sql, only_tables=only_tables):
                migrator = self.migrator(sql, only_tables=only_tables)
                with patch.object(migrator, "_connect") as connect, self.assertLogs("migrator", "ERROR"):
                    self.assertEqual(migrator.run(), 2)
                connect.assert_not_called()

    def test_valid_dry_run_counts_all_rows_without_target_connect(self):
        migrator = self.migrator("INSERT INTO shd_fixture (id) VALUES (1), (2);", dry_run=True)
        with patch.object(migrator, "_connect") as connect, patch.object(migrator, "_print_summary"):
            self.assertEqual(migrator.run(), 0)
        connect.assert_not_called()
        self.assertEqual([(stats.source_rows, stats.inserted) for stats in migrator.stats], [(2, 2)])

    def test_truncate_only_touches_targets_with_validated_source_rows(self):
        migrator = self.migrator("INSERT INTO shd_fixture (id) VALUES (1);")
        connection = MagicMock()
        cursor = connection.cursor.return_value.__enter__.return_value
        cursor.rowcount = 1
        with patch.object(migrator, "_connect", return_value=connection), patch.object(migrator, "_print_summary"):
            self.assertEqual(migrator.run(), 0)
        deletes = [call.args[0] for call in cursor.execute.call_args_list if call.args[0].startswith("DELETE")]
        self.assertEqual(deletes, ["DELETE FROM `fixture`"])
        connection.commit.assert_called_once()

    def test_input_replacement_does_not_mix_dump_snapshots(self):
        migrator = self.migrator("CREATE TABLE shd_fixture (id int); INSERT INTO shd_fixture VALUES (1);")
        replacement = self.dump.with_suffix(".replacement")
        replacement.write_bytes(b"\xff")
        pre_scan = DumpScanner.pre_scan_create_tables

        def replace_after_pre_scan(scanner, dump):
            columns = pre_scan(scanner, dump)
            replacement.replace(self.dump)
            return columns

        with patch.object(DumpScanner, "pre_scan_create_tables", replace_after_pre_scan):
            rows, _ = migrator._read_source_rows()
        self.assertEqual(rows, {"shd_fixture": [(["id"], [(1,)])]})

    def test_truncate_refuses_incomplete_shared_target_sources(self):
        mappers = [
            TableMapper("shd_email_log", "message_logs", [FieldMap("id", "id")]),
            TableMapper("shd_message_log", "message_logs", [FieldMap("id", "id")]),
        ]
        valid = "INSERT INTO shd_email_log (id) VALUES (1);"
        cases = (
            (valid, None),
            (valid + "INSERT INTO shd_message_log (id) VALUES (2);", {"shd_email_log"}),
        )
        for sql, only_tables in cases:
            with self.subTest(only_tables=only_tables):
                migrator = self.migrator(sql, mappers, only_tables=only_tables)
                with patch.object(migrator, "_connect") as connect, self.assertLogs("migrator", "ERROR"):
                    self.assertEqual(migrator.run(), 2)
                connect.assert_not_called()

        migrator = self.migrator(valid + "CREATE TABLE shd_message_log (id int);", mappers, dry_run=True)
        with patch.object(migrator, "_connect") as connect, patch.object(migrator, "_print_summary"):
            self.assertEqual(migrator.run(), 0)
        connect.assert_not_called()

    def test_truncate_validates_invoice_items_and_limits_archive_cleanup(self):
        mappers = [TableMapper("shd_invoices", "invoices", [FieldMap("id", "id")])]
        sql = "INSERT INTO shd_invoices (id, uid, status) VALUES (1, 1, 'Unpaid');"
        migrator = self.migrator(sql, mappers)
        with patch.object(migrator, "_connect") as connect, self.assertLogs("migrator", "ERROR"):
            self.assertEqual(migrator.run(), 2)
        connect.assert_not_called()

        sql += "CREATE TABLE shd_invoice_items (id int);"
        migrator = self.migrator(sql, mappers)
        connection = MagicMock()
        cursor = connection.cursor.return_value.__enter__.return_value
        cursor.rowcount = 1
        with patch.object(migrator, "_connect", return_value=connection), patch.object(migrator, "_print_summary"):
            self.assertEqual(migrator.run(), 0)
        deletes = [call.args for call in cursor.execute.call_args_list if call.args[0].startswith("DELETE")]
        self.assertEqual(deletes, [
            ("DELETE FROM mofang_migration_evidence WHERE source_table IN (%s,%s)", ["shd_invoice_items", "shd_invoices"]),
            ("DELETE FROM `invoice_items`",),
            ("DELETE FROM `invoices`",),
        ])


if __name__ == "__main__":
    unittest.main()
