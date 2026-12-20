#!/usr/bin/env python3
"""魔方财务 → 图拉云 turaidc 全量定制迁移器

特性：
- 按语句流式解析源 MySQL dump，缓存迁移所需数据
- 自定义 INSERT 语句解析器（正确处理引号/转义/二进制 hex）
- 每张核心表配置字段映射器（列名映射 + 值转换）
- pricing 字段：shd_pricing 多列周期价格 → products.pricing JSON
- 密码保留 `###md5` 格式，由 ZjmfLegacyPasswordVerifier 验证
- 时间戳(Unix) → MySQL datetime 字符串；0 视为 NULL
- 批量插入 + 每表事务；失败回滚并报告
- 支持 dry-run 模式：仅解析+映射+计数，不写库
- 支持指定表清单（白名单）

连接配置按优先级合并：命令行参数 > 环境变量 MOFANG_MIGRATE_* > 配置文件
（默认读取脚本同目录 mofang_migrate.conf，可用 --config 指定）。
未提供 --dump 时会自动发现项目根/脚本目录下的 25y_*.sql dump 文件。

用法:
    # 零参数：从 mofang_migrate.conf 读取配置，自动发现 dump
    python backend/scripts/mofang_to_turaidc_migrator.py --dry-run

    # dry-run 全量预演（全部参数手动指定，优先级最高）
    python backend/scripts/mofang_to_turaidc_migrator.py \\
        --dump /path/to/legacy_dump.sql \\
        --host 127.0.0.1 --port 3306 \\
        --user turaidc --password <PASSWORD> \\
        --database turaidc --dry-run

    # 实际迁移（按白名单表）
    python backend/scripts/mofang_to_turaidc_migrator.py \\
        --dump /path/to/legacy_dump.sql \\
        --host 127.0.0.1 --port 3306 \\
        --user turaidc --password <PASSWORD> \\
        --database turaidc \\
        --tables shd_clients,shd_products,shd_orders,shd_invoices,shd_host,shd_ticket

    # 全量迁移
    python backend/scripts/mofang_to_turaidc_migrator.py \\
        --dump ... --host ... --database turaidc

配置示例见脚本同目录 mofang_migrate.conf.example（复制为 mofang_migrate.conf
即可免输参数；该文件含密码，已加入 .gitignore 不会提交）。
"""
from __future__ import annotations

import argparse
import json
import logging
import os
import re
import sys
from configparser import RawConfigParser
from contextlib import contextmanager
from dataclasses import dataclass, field
from datetime import datetime, timezone
from decimal import Decimal, InvalidOperation
from pathlib import Path
from typing import TYPE_CHECKING, Any, Callable, Iterable, Iterator, TextIO
from zoneinfo import ZoneInfo

from mofang_catalog_history import CATALOG_AUX_TABLES, CatalogHistory
from mofang_history import ARCHIVE_FIELDS, History, money

if TYPE_CHECKING:
    import pymysql

logger = logging.getLogger("migrator")
LEGACY_BILLING_TIMEZONE = ZoneInfo("Asia/Shanghai")

# =============================================================================
# 一、SQL INSERT 流式解析器
# =============================================================================

_IDENTIFIER = r"(?:`(?:``|[^`])+`|[A-Za-z0-9_$]+)"
_QUOTED_VALUE = r"""(?:'(?:\\[\s\S]|''|[^'\\])*'|"(?:\\[\s\S]|""|[^"\\])*")"""
_SQL_BOUNDARY = re.compile(r"""['"`\\;#]|--(?=\s|$)|/\*(?:!|M!)?|(?i:\bINSERT\b)""")
_CREATE_HEADER = re.compile(rf"CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?({_IDENTIFIER})\s*\(", re.I)
_COLUMN_START = re.compile(rf"({_IDENTIFIER})\s+")
_CREATE_BOUNDARY = re.compile(rf"{_QUOTED_VALUE}|`(?:``|[^`])*`|[(),]")
_TABLE_CONSTRAINT = re.compile(r"(?:PRIMARY|KEY|UNIQUE|CONSTRAINT|FOREIGN|INDEX|FULLTEXT|SPATIAL|CHECK)\b", re.I)
_DATA_STATEMENT = re.compile(r"(?:INSERT|REPLACE|LOAD|UPDATE|DELETE|TRUNCATE|MERGE|CALL|WITH)\b", re.I)
_COMMENT_VERSION = re.compile(r"\s*(?:[0-9]+\s*)?")
_INSERT_HEADER = re.compile(rf"INSERT\s+INTO\s+({_IDENTIFIER})\s*", re.I)
_COLUMN_LIST = re.compile(rf"\(\s*({_IDENTIFIER}(?:\s*,\s*{_IDENTIFIER})*)\s*\)\s*")
_COLUMN_IDENTIFIER = re.compile(_IDENTIFIER)
_VALUES = re.compile(r"VALUES\b\s*", re.I)
_VALUE = re.compile(
    rf"\s*((?:_binary\s*)?{_QUOTED_VALUE}|0x[0-9a-f]+|x'(?:[0-9a-f]{{2}})*'|NULL"
    r"|[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?)\s*([,)])\s*",
    re.I,
)
_SPACE = re.compile(r"\s*")
_MYSQL_ESCAPES = {
    "0": "\x00", "b": "\b", "n": "\n", "r": "\r", "t": "\t",
    "Z": "\x1a", "%": r"\%", "_": r"\_",
}


class SqlDumpError(ValueError):
    """SQL dump 格式或编码不满足迁移输入要求。"""


def _sql_statements(lines: Iterable[str]) -> Iterable[tuple[int, str]]:
    """仅在引号和注释以外的分号处切分 SQL，保留引号内的原始换行。"""
    parts: list[str] = []
    start_line = 1
    comment_line = 1
    quote = ""
    in_comment = False
    executable_comment: list[str] | None = None

    def append(part: str, line: int) -> None:
        nonlocal start_line
        if not parts:
            if not part.strip():
                return
            start_line = line
        parts.append(part)

    for line, raw in enumerate(lines, start=1):
        start = 0
        cursor = 0
        while cursor < len(raw):
            if in_comment:
                end = raw.find("*/", cursor)
                if end == -1:
                    if executable_comment is not None:
                        executable_comment.append(raw[cursor:])
                    break
                if executable_comment is not None:
                    executable_comment.append(raw[cursor:end])
                    body = "".join(executable_comment)
                    if _DATA_STATEMENT.match(body, _COMMENT_VERSION.match(body).end()):
                        raise SqlDumpError(f"第 {comment_line} 行可执行注释包含不支持的数据语句")
                    executable_comment = None
                in_comment = False
                start = cursor = end + 2
                continue
            match = _SQL_BOUNDARY.search(raw, cursor)
            if match is None:
                break
            token = match.group()
            cursor = match.end()
            if quote:
                if token == "\\" and quote != "`":
                    cursor += 1
                elif token == quote:
                    if raw.startswith(quote, cursor):
                        cursor += 1
                    else:
                        quote = ""
                continue
            if token in ("'", '"', "`"):
                quote = token
            elif token in ("#", "--") or token.startswith("/*"):
                append(raw[start:match.start()] + " ", line)
                if token.startswith("/*"):
                    in_comment = True
                    comment_line = line
                    executable_comment = [] if token.endswith("!") else None
                else:
                    start = len(raw)
                    break
            elif token == ";":
                append(raw[start:match.start()], line)
                if parts:
                    yield start_line, "".join(parts).strip()
                    parts.clear()
                start = cursor
            elif token.upper() == "INSERT" and (parts or raw[start:match.start()].strip()):
                raise SqlDumpError(f"第 {line} 行 INSERT 前的 SQL 语句缺少结束分号")
        if not in_comment:
            append(raw[start:], line)

    if in_comment:
        raise SqlDumpError(f"第 {comment_line} 行起的 SQL 注释未闭合")
    if parts:
        raise SqlDumpError(f"第 {start_line} 行起的 SQL 语句未闭合")


def _identifier(raw: str) -> str:
    return raw[1:-1].replace("``", "`") if raw.startswith("`") else raw


def _create_columns(statement: str, cursor: int, location: str) -> list[str]:
    columns: list[str] = []
    depth = 0
    start = cursor
    for match in _CREATE_BOUNDARY.finditer(statement, cursor):
        token = match.group()
        if token == "(":
            depth += 1
        elif token == ")" and depth:
            depth -= 1
        elif depth == 0 and token in (",", ")"):
            definition = statement[start:match.start()].lstrip()
            if not _TABLE_CONSTRAINT.match(definition):
                column = _COLUMN_START.match(definition)
                if column is None:
                    raise SqlDumpError(f"{location} CREATE TABLE 列定义无效")
                columns.append(_identifier(column[1]))
            if token == ")":
                if not columns or len({name.casefold() for name in columns}) != len(columns):
                    raise SqlDumpError(f"{location} CREATE TABLE 缺少列定义或列名重复")
                return columns
            start = match.end()
    raise SqlDumpError(f"{location} CREATE TABLE 列定义未闭合")


def _parse_sql_value(raw: str) -> Any:
    value = raw
    if len(value) == 4 and value.upper() == "NULL":
        return None
    if value[:7].lower() == "_binary":
        value = value[7:].lstrip()
    if value[0] in "'\"":
        quote = value[0]
        return re.sub(
            r"\\(.)|" + quote * 2,
            lambda match: _MYSQL_ESCAPES.get(match[1], match[1]) if match[1] is not None else quote,
            value[1:-1],
            flags=re.S,
        )
    if value[:2].lower() == "0x":
        digits = value[2:]
        return bytes.fromhex("0" * (len(digits) % 2) + digits).decode("utf-8")
    if value[:2].lower() == "x'":
        return bytes.fromhex(value[2:-1]).decode("utf-8")
    if re.fullmatch(r"[+-]?[0-9]+", value):
        return int(value)
    return Decimal(value)


def _parse_rows(statement: str, cursor: int, width: int, location: str) -> list[tuple[Any, ...]]:
    rows: list[tuple[Any, ...]] = []
    while True:
        if not statement.startswith("(", cursor):
            raise SqlDumpError(f"{location} 第 {len(rows) + 1} 行记录缺少起始括号")
        row: list[Any] = []
        cursor = _SPACE.match(statement, cursor + 1).end()
        while True:
            field = _VALUE.match(statement, cursor)
            if field is None:
                raise SqlDumpError(f"{location} 第 {len(rows) + 1} 行记录存在不支持的值或元组未闭合")
            try:
                row.append(_parse_sql_value(field[1]))
            except UnicodeDecodeError:
                raise SqlDumpError(f"{location} 第 {len(rows) + 1} 行记录的十六进制值不是 UTF-8") from None
            except (ValueError, InvalidOperation):
                raise SqlDumpError(f"{location} 第 {len(rows) + 1} 行记录存在无效数值") from None
            cursor = field.end()
            if field[2] == ")":
                break
        if len(row) != width:
            raise SqlDumpError(f"{location} 第 {len(rows) + 1} 行记录的列数为 {len(row)}，预期 {width}")
        rows.append(tuple(row))
        if cursor == len(statement):
            return rows
        if statement[cursor] != ",":
            raise SqlDumpError(f"{location} VALUES 元组后存在不支持的内容")
        cursor = _SPACE.match(statement, cursor + 1).end()


class DumpScanner:
    """按语句产出 (table, columns, rows)，无显式列名时采用 CREATE TABLE 列序。"""

    def __init__(self, dump_path: Path):
        self.dump_path = dump_path
        self._create_table_columns: dict[str, list[str]] = {}

    @contextmanager
    def open_checked(self) -> Iterator[TextIO]:
        with self.dump_path.open("r", encoding="utf-8-sig", newline="") as dump:
            before = os.fstat(dump.fileno())
            yield dump
            after = os.fstat(dump.fileno())
            if (before.st_size, before.st_mtime_ns) != (after.st_size, after.st_mtime_ns):
                raise SqlDumpError("dump 文件在扫描期间发生变化")

    def _statements(self, dump: TextIO | None) -> Iterable[tuple[int, str]]:
        try:
            if dump is not None:
                yield from _sql_statements(dump)
            else:
                with self.dump_path.open("r", encoding="utf-8-sig", newline="") as file:
                    yield from _sql_statements(file)
        except UnicodeDecodeError:
            raise SqlDumpError("dump 文件不是有效 UTF-8") from None

    def pre_scan_create_tables(self, dump: TextIO | None = None) -> dict[str, list[str]]:
        columns: dict[str, list[str]] = {}
        for line, statement in self._statements(dump):
            if match := _CREATE_HEADER.match(statement):
                table = _identifier(match[1])
                location = f"第 {line} 行 {table!r}"
                names = _create_columns(statement, match.end(), location)
                if table in columns and columns[table] != names:
                    raise SqlDumpError(f"{location} 多处 CREATE TABLE 的列定义不一致")
                columns[table] = names
        self._create_table_columns = columns
        return columns

    def scan(self, dump: TextIO | None = None) -> Iterable[tuple[str, list[str], list[tuple[Any, ...]]]]:
        for line, statement in self._statements(dump):
            if _DATA_STATEMENT.match(statement) is None:
                continue
            header = _INSERT_HEADER.match(statement)
            if header is None:
                raise SqlDumpError(f"第 {line} 行不是受支持的 INSERT INTO 语句")
            table = _identifier(header[1])
            location = f"第 {line} 行 {table!r}"
            cursor = header.end()
            declared_columns = self._create_table_columns.get(table, [])
            explicit_columns = _COLUMN_LIST.match(statement, cursor)
            if explicit_columns:
                columns = [_identifier(col.group()) for col in _COLUMN_IDENTIFIER.finditer(explicit_columns[1])]
                if len({name.casefold() for name in columns}) != len(columns):
                    raise SqlDumpError(f"{location} INSERT 列名重复")
                if declared_columns:
                    names = {name.casefold(): name for name in declared_columns}
                    try:
                        columns = [names[name.casefold()] for name in columns]
                    except KeyError:
                        raise SqlDumpError(f"{location} INSERT 列名未在 CREATE TABLE 中定义") from None
                cursor = explicit_columns.end()
            else:
                columns = declared_columns
            values = _VALUES.match(statement, cursor)
            if values is None:
                raise SqlDumpError(f"{location} INSERT 列定义或 VALUES 子句无效")
            if not columns:
                raise SqlDumpError(f"{location} INSERT 缺少列顺序，请在 dump 中保留 CREATE TABLE 或显式列名")
            yield table, columns, _parse_rows(statement, values.end(), len(columns), location)


# =============================================================================
# 二、列映射器（每张核心表一份）
# =============================================================================

def ts_to_datetime(ts: Any) -> str | None:
    """Unix 时间戳 → 'YYYY-MM-DD HH:MM:SS'；0/None → None"""
    if ts is None or ts == 0 or ts == "":
        return None
    try:
        t = int(ts)
        # MySQL 5.7/8.0 TIMESTAMP 共享 UTC 范围。
        if not 0 < t <= 2147483647:
            return None
        return datetime.fromtimestamp(t, timezone.utc).strftime("%Y-%m-%d %H:%M:%S")
    except (ValueError, TypeError, OSError, OverflowError):
        return None


def ts_to_date(ts: Any) -> str | None:
    """Unix 时间戳 → 'YYYY-MM-DD'"""
    try:
        value = int(ts or 0)
        return datetime.fromtimestamp(value, LEGACY_BILLING_TIMEZONE).date().isoformat() if value > 0 else None
    except (ValueError, TypeError, OSError, OverflowError):
        return None


def to_int(v: Any, default: int = 0) -> int:
    if v is None or v == "":
        return default
    try:
        return int(v)
    except (ValueError, TypeError):
        try:
            return int(float(v))
        except (ValueError, TypeError):
            return default


def to_str(v: Any, default: str = "") -> str:
    if v is None:
        return default
    return str(v)


def nullable_str(v: Any) -> str | None:
    """空字符串 → None，其他保留"""
    if v is None:
        return None
    s = str(v).strip()
    return s if s else None


def status_to_int(v: Any, mapping: dict[str, int], default: int = 0) -> int:
    """字符串状态 → int"""
    if v is None:
        return default
    return mapping.get(str(v).strip(), default)


def invert_bool(v: Any) -> int:
    """0→1, 1→0 (hidden=1 → is_visible=0)"""
    return 0 if to_int(v) else 1


@dataclass
class FieldMap:
    """字段映射规则"""
    src: str | None  # 源列名；None 表示静态字段
    tgt: str
    fn: Callable[[Any], Any] | None = None
    static: Any = None  # 当 src=None 时使用


@dataclass
class TableMapper:
    """表映射器"""
    source_table: str
    target_table: str
    fields: list[FieldMap]
    order: int = 0  # 迁移顺序

    def map_row(self, source_row: dict[str, Any]) -> dict[str, Any]:
        result: dict[str, Any] = {}
        for fm in self.fields:
            if fm.src is None:
                if fm.static is not None or fm.tgt not in result:
                    result[fm.tgt] = fm.static
                continue
            v = source_row.get(fm.src)
            if fm.fn:
                v = fm.fn(v)
            if v is not None:
                result[fm.tgt] = v
        return result


# =============================================================================
# 三、各表映射器配置
# =============================================================================

# 时间戳字段转换
def _ts(v): return ts_to_datetime(v)
def _ts_date(v): return ts_to_date(v)


MAPPERS: list[TableMapper] = [
    # ---------- settings (shd_configuration) ----------
    TableMapper(
        source_table="shd_configuration",
        target_table="settings",
        order=10,
        fields=[
            FieldMap(src=None, tgt="id", static=None),  # auto_increment
            FieldMap(src=None, tgt="group_key", static="general"),
            FieldMap(src="setting", tgt="item_key"),
            FieldMap(src="value", tgt="item_value", fn=to_str),
        ],
    ),

    # ---------- first_product_groups (shd_product_first_groups) ----------
    TableMapper(
        source_table="shd_product_first_groups",
        target_table="first_product_groups",
        order=20,
        fields=[
            FieldMap(src="id", tgt="id"),
            FieldMap(src="name", tgt="name", fn=to_str),
            FieldMap(src=None, tgt="code", static=None),
            FieldMap(src=None, tgt="product_type", static=None),
            FieldMap(src="name", tgt="slug"),  # 用 name 当 slug 简易处理
            FieldMap(src=None, tgt="description", static=None),
            FieldMap(src=None, tgt="icon", static=None),
            FieldMap(src=None, tgt="banner_image", static=None),
            FieldMap(src="order", tgt="sort_order", fn=lambda v: to_int(v)),
            FieldMap(src="hidden", tgt="is_visible", fn=invert_bool),
            FieldMap(src=None, tgt="is_system", static=0),
            FieldMap(src="create_time", tgt="created_at", fn=_ts),
            FieldMap(src="update_time", tgt="updated_at", fn=_ts),
        ],
    ),

    # ---------- second_product_groups (shd_product_groups, gid=0 即二级) ----------
    # 注：源库 shd_product_groups.gid 指向 first_groups.id，因此均为二级组
    TableMapper(
        source_table="shd_product_groups",
        target_table="second_product_groups",
        order=30,
        fields=[
            FieldMap(src="id", tgt="id"),
            FieldMap(src="gid", tgt="first_product_group_id", fn=lambda v: to_int(v) or None),
            FieldMap(src="name", tgt="name", fn=to_str),
            FieldMap(src="name", tgt="slug"),
            FieldMap(src="headline", tgt="description", fn=nullable_str),
            FieldMap(src=None, tgt="banner_image", static=None),
            FieldMap(src="order", tgt="sort_order", fn=lambda v: to_int(v)),
            FieldMap(src="hidden", tgt="is_visible", fn=invert_bool),
            FieldMap(src="create_time", tgt="created_at", fn=_ts),
            FieldMap(src="update_time", tgt="updated_at", fn=_ts),
        ],
    ),

    # ---------- suppliers (shd_upper_reaches) ----------
    TableMapper(
        source_table="shd_upper_reaches",
        target_table="suppliers",
        order=40,
        fields=[
            FieldMap(src="id", tgt="id"),
            FieldMap(src="name", tgt="name", fn=to_str),
            FieldMap(src="name", tgt="code"),  # 简易 code
            FieldMap(src=None, tgt="contact_name", static=None),
            FieldMap(src="phone", tgt="contact_phone", fn=nullable_str),
            FieldMap(src=None, tgt="contact_email", static=None),
            FieldMap(src=None, tgt="website", static=None),
            FieldMap(src=None, tgt="status", static=1),
            FieldMap(src=None, tgt="sort_order", static=0),
            FieldMap(src="bz", tgt="notes", fn=nullable_str),
            FieldMap(src="create_time", tgt="created_at", fn=_ts),
            FieldMap(src=None, tgt="updated_at", static=None),
        ],
    ),

    # ---------- users (shd_clients) ----------
    TableMapper(
        source_table="shd_clients",
        target_table="users",
        order=50,
        fields=[
            FieldMap(src="id", tgt="id"),
            FieldMap(src="email", tgt="email", fn=nullable_str),
            FieldMap(src="password", tgt="password", fn=to_str),  # 保留 ###md5 原样
            FieldMap(src="username", tgt="nickname", fn=lambda v: to_str(v) or "user"),
            FieldMap(src="phonenumber", tgt="phone", fn=nullable_str),
            FieldMap(src="companyname", tgt="company", fn=to_str),
            FieldMap(src="qq", tgt="qq", fn=to_str),
            FieldMap(src=None, tgt="alipay_real_name", static=""),
            FieldMap(src=None, tgt="alipay_account", static=""),
            FieldMap(src=None, tgt="referral_code", static=None),
            FieldMap(src=None, tgt="referrer_user_id", static=None),
            FieldMap(src=None, tgt="member_level_id", static=None),
            FieldMap(src=None, tgt="total_sales_amount", static=0),
            FieldMap(src=None, tgt="referred_at", static=None),
            # status: 1激活→1正常, 0未激活→0禁用, 2关闭→0禁用
            FieldMap(src="status", tgt="status", fn=lambda v: 1 if to_int(v) == 1 else 0),
            FieldMap(src=None, tgt="login_email_alert", static=1),
            FieldMap(src=None, tgt="login_notify", static=1),
            FieldMap(src=None, tgt="login_location_alert", static=1),
            FieldMap(src=None, tgt="password_change_alert", static=1),
            FieldMap(src=None, tgt="phone_change_alert", static=1),
            FieldMap(src=None, tgt="email_change_alert", static=1),
            FieldMap(src="marketing_emails_opt_in", tgt="marketing_alert", fn=lambda v: to_int(v)),
            FieldMap(src=None, tgt="is_verified", static=0),  # 目标字段表示实名，不能用邮箱确认代替
            FieldMap(src=None, tgt="real_name", static=""),
            FieldMap(src=None, tgt="id_card", static=""),
            FieldMap(src=None, tgt="verification_status", static=0),
            FieldMap(src=None, tgt="verification_message", static=""),
            FieldMap(src=None, tgt="verification_certify_id", static=None),
            FieldMap(src=None, tgt="verified_at", static=None),
            FieldMap(src="lastloginip", tgt="last_login_ip", fn=nullable_str),
            FieldMap(src="lastlogin", tgt="last_login_at", fn=_ts),
            FieldMap(src="notes", tgt="admin_note", fn=nullable_str),
            FieldMap(src="create_time", tgt="created_at", fn=_ts),
            FieldMap(src="update_time", tgt="updated_at", fn=_ts),
            FieldMap(src=None, tgt="deleted_at", static=None),
        ],
    ),

    # ---------- user_accounts (shd_clients.balance → cash_balance) ----------
    TableMapper(
        source_table="shd_clients",
        target_table="user_accounts",
        order=51,
        fields=[
            FieldMap(src="id", tgt="user_id"),
            FieldMap(src="credit", tgt="cash_balance", fn=money),
            FieldMap(src="credit_limit", tgt="credit_limit", fn=money),
            FieldMap(src=None, tgt="referral_frozen_balance", static=0),
            FieldMap(src=None, tgt="referral_available_balance", static=0),
            FieldMap(src=None, tgt="referral_pending_withdrawal_balance", static=0),
            FieldMap(src=None, tgt="referral_withdrawn_balance", static=0),
            FieldMap(src=None, tgt="version", static=0),
            FieldMap(src="create_time", tgt="created_at", fn=_ts),
            FieldMap(src="update_time", tgt="updated_at", fn=_ts),
        ],
    ),

    # ---------- products (shd_products) ----------
    TableMapper(
        source_table="shd_products",
        target_table="products",
        order=60,
        fields=[
            FieldMap(src="id", tgt="id"),
            FieldMap(src="gid", tgt="product_group_id", fn=lambda v: to_int(v) or None),
            FieldMap(src="server_type", tgt="service_type_code", fn=nullable_str),
            FieldMap(src="type", tgt="product_type", fn=lambda v: to_str(v) or "other"),
            FieldMap(src=None, tgt="console_template", static="compute"),
            FieldMap(src="name", tgt="custom_display_name", fn=nullable_str),
            FieldMap(src="description", tgt="remark", fn=lambda v: to_str(v)[:255] if v else None),
            # pricing 由后处理填入（先设空 JSON 占位，避免 NOT NULL 约束失败）
            FieldMap(src=None, tgt="pricing", static="{}"),
            FieldMap(src=None, tgt="setup_fee", static=0),
            FieldMap(src=None, tgt="config_options", static=None),
            FieldMap(src=None, tgt="purchase_requires", static=None),
            FieldMap(src="qty", tgt="stock", fn=lambda v: to_int(v, -1) if to_int(v) != 0 else -1),
            FieldMap(src="retired", tgt="status", fn=invert_bool),
            FieldMap(src="order", tgt="sort_order", fn=lambda v: to_int(v)),
            FieldMap(src="auto_setup", tgt="auto_setup", fn=lambda v: 1 if to_str(v) in ("on", "payment", "order") else 0),
            FieldMap(src="create_time", tgt="created_at", fn=_ts),
            FieldMap(src="update_time", tgt="updated_at", fn=_ts),
            FieldMap(src=None, tgt="deleted_at", static=None),
        ],
    ),

    # ---------- orders (shd_orders) ----------
    # 状态映射：Pending→0, Active→1, Completed→3, Cancelled→4, Suspend→2, Fraud→4
    TableMapper(
        source_table="shd_orders",
        target_table="orders",
        order=70,
        fields=[
            FieldMap(src="id", tgt="id"),
            FieldMap(src="uid", tgt="user_id", fn=lambda v: to_int(v)),
            FieldMap(src="ordernum", tgt="order_no", fn=to_str),
            FieldMap(src=None, tgt="product_id", static=None),
            FieldMap(src=None, tgt="product_spec_snapshot", static=None),
            FieldMap(src=None, tgt="product_type_snapshot", static=None),
            FieldMap(src=None, tgt="service_id", static=None),
            FieldMap(src=None, tgt="type", static="new"),
            FieldMap(src=None, tgt="coupon_id", static=None),
            FieldMap(src=None, tgt="user_coupon_id", static=None),
            FieldMap(src="promo_code", tgt="coupon_code", fn=nullable_str),
            FieldMap(src="amount", tgt="amount", fn=money),
            FieldMap(src=None, tgt="currency", static="CNY"),
            FieldMap(src="promo_value", tgt="discount", fn=money),
            FieldMap(src=None, tgt="paid_amount", static=0),
            FieldMap(src=None, tgt="billing_cycle", static=None),
            FieldMap(src=None, tgt="quantity", static=1),
            FieldMap(src=None, tgt="config_snapshot", static=None),
            FieldMap(src=None, tgt="config_pricing_snapshot", static=None),
            FieldMap(src=None, tgt="coupon_snapshot", static=None),
            FieldMap(src=None, tgt="service_snapshot", static=None),
            FieldMap(
                src="status",
                tgt="status",
                fn=lambda v: {"Pending": 0, "Active": 1, "Suspend": 2, "Completed": 3, "Cancelled": 4, "Fraud": 4, "Terminated": 4}.get(str(v).strip(), 0),
            ),
            FieldMap(src="pay_time", tgt="paid_at", fn=_ts),
            FieldMap(src=None, tgt="deleted_at", static=None),
            FieldMap(src="create_time", tgt="created_at", fn=_ts),
            FieldMap(src="update_time", tgt="updated_at", fn=_ts),
            FieldMap(src="notes", tgt="remark", fn=lambda v: to_str(v)[:255] if v else None),
            FieldMap(src=None, tgt="operator", static=None),
            FieldMap(src=None, tgt="trace_id", static=None),
            FieldMap(src=None, tgt="projection_type", static="provisioning"),
        ],
    ),

    # ---------- invoices (shd_invoices) ----------
    TableMapper(
        source_table="shd_invoices",
        target_table="invoices",
        order=80,
        fields=[
            FieldMap(src="id", tgt="id"),
            FieldMap(src="uid", tgt="user_id", fn=lambda v: to_int(v)),
            FieldMap(src="invoice_num", tgt="invoice_no", fn=nullable_str),
            FieldMap(src=None, tgt="order_id", static=None),
            FieldMap(src=None, tgt="origin_invoice_id", static=None),
            FieldMap(src=None, tgt="product_id", static=None),
            FieldMap(src=None, tgt="product_spec_snapshot", static=None),
            FieldMap(src=None, tgt="product_type_snapshot", static=None),
            FieldMap(src=None, tgt="service_id", static=None),
            FieldMap(src=None, tgt="coupon_id", static=None),
            FieldMap(src=None, tgt="user_coupon_id", static=None),
            FieldMap(src=None, tgt="coupon_code", static=None),
            FieldMap(src="type", tgt="type", fn=lambda v: {"recharge": "recharge", "product": "new", "renew": "renew"}.get(str(v).strip(), "normal")),
            FieldMap(src="subtotal", tgt="amount", fn=money),
            FieldMap(src=None, tgt="currency", static="CNY"),
            FieldMap(src=None, tgt="discount", static=0),
            FieldMap(src=None, tgt="billing_cycle", static=None),
            FieldMap(src=None, tgt="quantity", static=1),
            FieldMap(src=None, tgt="config_snapshot", static=None),
            FieldMap(src=None, tgt="config_pricing_snapshot", static=None),
            FieldMap(src=None, tgt="coupon_snapshot", static=None),
            FieldMap(src=None, tgt="paid_amount", static=0),
            FieldMap(
                src="status",
                tgt="status",
                fn=lambda v: {"Paid": 1, "Unpaid": 0, "Draft": 0, "Overdue": 3, "Cancelled": 2, "Refunded": 5, "Collections": 0}.get(str(v).strip(), 0),
            ),
            FieldMap(src="due_time", tgt="due_date", fn=_ts_date),
            FieldMap(src="paid_time", tgt="paid_at", fn=_ts),
            FieldMap(src=None, tgt="deleted_at", static=None),
            FieldMap(src=None, tgt="refund_trace_id", static=None),
            FieldMap(src=None, tgt="refund_method", static=None),
            FieldMap(src=None, tgt="refund_amount", static=None),
            FieldMap(src=None, tgt="refunded_at", static=None),
            FieldMap(src="create_time", tgt="created_at", fn=_ts),
            FieldMap(src="update_time", tgt="updated_at", fn=_ts),
            FieldMap(src="notes", tgt="remark", fn=lambda v: to_str(v)[:255] if v else None),
            FieldMap(src=None, tgt="operator", static=None),
            FieldMap(src=None, tgt="trace_id", static=None),
        ],
    ),

    # ---------- services (shd_host) ----------
    # 状态：Pending→0, Active→1, Suspended→2, Cancelled→4, Fraud→0, Completed→3, Deleted→4
    TableMapper(
        source_table="shd_host",
        target_table="services",
        order=90,
        fields=[
            FieldMap(src="id", tgt="id"),
            FieldMap(src="uid", tgt="user_id", fn=lambda v: to_int(v)),
            FieldMap(src="productid", tgt="product_id", fn=lambda v: to_int(v)),
            FieldMap(src="orderid", tgt="order_id", fn=lambda v: to_int(v) or None),
            FieldMap(src=None, tgt="invoice_id", static=None),
            FieldMap(src="domain", tgt="name", fn=lambda v: to_str(v) or "service"),
            FieldMap(src="domain", tgt="domain", fn=to_str),
            FieldMap(src="billingcycle", tgt="billing_cycle", fn=lambda v: to_str(v) or "monthly"),
            FieldMap(src="amount", tgt="amount", fn=money),
            FieldMap(src=None, tgt="locked_pricing", static=None),
            FieldMap(
                src="domainstatus",
                tgt="status",
                fn=lambda v: {"Active": 1, "Pending": 0, "Suspended": 2, "Cancelled": 4, "Fraud": 0, "Completed": 3, "Deleted": 4, "Verifiy_Active": 1, "Overdue_Active": 1, "Issue_Active": 1}.get(str(v).strip(), 0),
            ),
            FieldMap(src=None, tgt="provision_data", static=None),
            FieldMap(src="nextduedate", tgt="expires_at", fn=_ts),
            FieldMap(src="initiative_renew", tgt="auto_renew", fn=lambda v: to_int(v)),
            FieldMap(src="suspendreason", tgt="suspended_reason", fn=nullable_str),
            FieldMap(src="create_time", tgt="created_at", fn=_ts),
            FieldMap(src="update_time", tgt="updated_at", fn=_ts),
            FieldMap(src=None, tgt="deleted_at", static=None),
            FieldMap(src="remark", tgt="remark", fn=lambda v: to_str(v)[:255] if v else None),
            FieldMap(src=None, tgt="operator", static=None),
            FieldMap(src=None, tgt="trace_id", static=None),
        ],
    ),

    # ---------- tickets (shd_ticket) ----------
    TableMapper(
        source_table="shd_ticket",
        target_table="tickets",
        order=100,
        fields=[
            FieldMap(src="id", tgt="id"),
            FieldMap(src="uid", tgt="user_id", fn=lambda v: to_int(v)),
            FieldMap(src="dptid", tgt="department", fn=lambda v: "support" if to_int(v) == 0 else f"dpt_{to_int(v)}"),
            FieldMap(src="title", tgt="subject", fn=lambda v: to_str(v) or "(无主题)"),
            FieldMap(
                src="priority",
                tgt="priority",
                fn=lambda v: {"low": 1, "中": 2, "medium": 2, "high": 3, "紧急": 4, "urgent": 4}.get(str(v).strip().lower(), 2),
            ),
            FieldMap(
                src="status",
                tgt="status",
                fn=lambda v: {"1": 0, "2": 1, "3": 2, "4": 3}.get(str(v).strip(), 0),
            ),
            FieldMap(src="host_id", tgt="service_id", fn=lambda v: to_int(v) or None),
            FieldMap(src=None, tgt="assignee_id", static=None),  # 旧站管理员主键与目标无已验证映射
            FieldMap(src="create_time", tgt="created_at", fn=_ts),
            FieldMap(src="update_time", tgt="updated_at", fn=_ts),
            FieldMap(src=None, tgt="close_reason", static=None),
        ],
    ),

    # ---------- ticket_replies (shd_ticket_reply) ----------
    TableMapper(
        source_table="shd_ticket_reply",
        target_table="ticket_replies",
        order=110,
        fields=[
            FieldMap(src="id", tgt="id"),
            FieldMap(src="tid", tgt="ticket_id", fn=lambda v: to_int(v)),
            FieldMap(src="uid", tgt="user_id", fn=lambda v: to_int(v)),
            FieldMap(src="content", tgt="content", fn=lambda v: to_str(v) or ""),
            FieldMap(src="admin_id", tgt="is_staff", fn=lambda v: 1 if to_int(v) else 0),
            FieldMap(src=None, tgt="attachments", static=None),
            FieldMap(src=None, tgt="quote_reply_id", static=None),
            FieldMap(src=None, tgt="recalled_at", static=None),
            FieldMap(src="create_time", tgt="created_at", fn=_ts),
        ],
    ),

    # ---------- content_articles (shd_knowledge_base) ----------
    TableMapper(
        source_table="shd_knowledge_base",
        target_table="content_articles",
        order=120,
        fields=[
            FieldMap(src="id", tgt="id"),
            FieldMap(src=None, tgt="content_type", static="help"),
            FieldMap(src=None, tgt="category_id", static=None),
            FieldMap(src="title", tgt="title", fn=lambda v: to_str(v) or "(无标题)"),
            FieldMap(src="title", tgt="slug"),
            FieldMap(src=None, tgt="summary", static=None),
            FieldMap(src="article", tgt="content", fn=lambda v: to_str(v) or ""),
            FieldMap(src=None, tgt="category_name", static=None),
            FieldMap(src=None, tgt="keywords", static=None),
            FieldMap(src=None, tgt="cover_image", static=None),
            FieldMap(src="hidden", tgt="status", fn=lambda v: 1 if to_int(v) == 0 else 0),  # hidden=0 → published
            FieldMap(src=None, tgt="is_pinned", static=0),
            FieldMap(src=None, tgt="is_recommended", static=0),
            FieldMap(src="order", tgt="sort_order", fn=lambda v: to_int(v)),
            FieldMap(src="views", tgt="view_count", fn=lambda v: to_int(v)),
            FieldMap(src=None, tgt="require_reread_at", static=None),
            FieldMap(src=None, tgt="publish_at", static=None),
            FieldMap(src=None, tgt="last_published_at", static=None),
            FieldMap(src="create_by", tgt="created_by", fn=lambda v: to_int(v) or None),
            FieldMap(src=None, tgt="updated_by", static=None),
            FieldMap(src=None, tgt="operator", static=None),
            FieldMap(src=None, tgt="remark", static=None),
            FieldMap(src=None, tgt="trace_id", static=None),
            FieldMap(src="create_time", tgt="created_at", fn=_ts),
            FieldMap(src=None, tgt="updated_at", static=None),
            FieldMap(src=None, tgt="deleted_at", static=None),
        ],
    ),

    # ---------- content_categories (shd_knowledge_base_cats) ----------
    TableMapper(
        source_table="shd_knowledge_base_cats",
        target_table="content_categories",
        order=121,
        fields=[
            FieldMap(src="id", tgt="id"),
            FieldMap(src=None, tgt="content_type", static="help"),
            FieldMap(src="name", tgt="name", fn=lambda v: to_str(v) or "category"),
            FieldMap(src="name", tgt="slug"),
            FieldMap(src="description", tgt="description", fn=nullable_str),
            FieldMap(src="hidden", tgt="status", fn=invert_bool),
            FieldMap(src=None, tgt="sort_order", static=0),
            FieldMap(src=None, tgt="created_by", static=None),
            FieldMap(src=None, tgt="updated_by", static=None),
            FieldMap(src=None, tgt="created_at", static=None),
            FieldMap(src=None, tgt="updated_at", static=None),
        ],
    ),

    # ---------- coupons (shd_promo_code) ----------
    TableMapper(
        source_table="shd_promo_code",
        target_table="coupons",
        order=130,
        fields=[
            FieldMap(src="id", tgt="id"),
            FieldMap(src=None, tgt="coupon_campaign_id", static=None),
            FieldMap(src="code", tgt="name", fn=nullable_str),
            FieldMap(src="code", tgt="code", fn=nullable_str),
            FieldMap(src=None, tgt="description", static=None),
            FieldMap(src=None, tgt="distribution_type", static="public"),
            FieldMap(src=None, tgt="discount_scope", static="first_month"),
            FieldMap(src="type", tgt="discount_type", fn=lambda v: "percentage" if v == "percent" else to_str(v)),
            FieldMap(src="value", tgt="discount_value", fn=money),
            FieldMap(src=None, tgt="min_amount", static=0),
            FieldMap(src=None, tgt="max_discount_amount", static=None),
            FieldMap(src=None, tgt="billing_cycles", static=None),
            FieldMap(src=None, tgt="product_ids", static=None),
            FieldMap(src="one_time", tgt="first_order_only", fn=lambda v: to_int(v)),
            FieldMap(src="max_times", tgt="total_usage_limit", fn=lambda v: to_int(v) or None),
            FieldMap(src="once_per_client", tgt="per_user_limit", fn=lambda v: 1 if to_int(v) else None),
            FieldMap(src="used", tgt="used_count", fn=lambda v: to_int(v)),
            FieldMap(src=None, tgt="status", static=0),  # 旧优惠限制与生效范围需独立验证后启用
            FieldMap(src=None, tgt="sort_order", static=0),
            FieldMap(src="start_time", tgt="starts_at", fn=_ts),
            FieldMap(src="expiration_time", tgt="expires_at", fn=_ts),
            FieldMap(src="notes", tgt="remark", fn=lambda v: to_str(v)[:255] if v else None),
            FieldMap(src=None, tgt="operator", static=None),
            FieldMap(src=None, tgt="trace_id", static=None),
            FieldMap(src="start_time", tgt="created_at", fn=_ts),
            FieldMap(src="expiration_time", tgt="updated_at", fn=_ts),
        ],
    ),

    # ---------- activity_logs (shd_activity_log) ----------
    TableMapper(
        source_table="shd_activity_log",
        target_table="activity_logs",
        order=140,
        fields=[
            FieldMap(src="id", tgt="id"),
            FieldMap(src=None, tgt="actor_type", static="system"),
            FieldMap(src="activeid", tgt="actor_id", fn=lambda v: to_int(v) or None),
            FieldMap(src="user", tgt="actor_name", fn=lambda v: to_str(v) or "system"),
            FieldMap(src=None, tgt="module", static="system"),
            FieldMap(src="usertype", tgt="action", fn=lambda v: to_str(v) or "unknown"),
            FieldMap(src="description", tgt="description", fn=lambda v: to_str(v) or ""),
            FieldMap(src=None, tgt="subject_type", static=None),
            FieldMap(src="type_data_id", tgt="subject_id", fn=lambda v: to_int(v) or None),
            FieldMap(src=None, tgt="context", static=None),
            FieldMap(src="ipaddr", tgt="ip_address", fn=nullable_str),
            FieldMap(src="create_time", tgt="created_at", fn=_ts),
            FieldMap(src=None, tgt="updated_at", static=None),
        ],
    ),

    # ---------- operation_logs (shd_admin_log) ----------
    TableMapper(
        source_table="shd_admin_log",
        target_table="operation_logs",
        order=141,
        fields=[
            FieldMap(src="id", tgt="id"),
            FieldMap(src="activeid", tgt="user_id", fn=lambda v: to_int(v) or None),
            FieldMap(src=None, tgt="user_type", static="admin"),
            FieldMap(src="usertype", tgt="action", fn=lambda v: to_str(v) or "login"),
            FieldMap(src=None, tgt="module", static="auth"),
            FieldMap(src="type_data_id", tgt="subject_id", fn=lambda v: to_int(v) or None),
            FieldMap(src=None, tgt="context", static=None),
            FieldMap(src="ipaddress", tgt="ip_address", fn=nullable_str),
            FieldMap(src="logintime", tgt="created_at", fn=_ts),
        ],
    ),

    # ---------- message_logs from shd_email_log ----------
    TableMapper(
        source_table="shd_email_log",
        target_table="message_logs",
        order=150,
        fields=[
            FieldMap(src="id", tgt="id"),
            FieldMap(src=None, tgt="plugin_id", static=None),
            FieldMap(src=None, tgt="driver_key", static=None),
            FieldMap(src=None, tgt="trace_id", static=None),
            FieldMap(src=None, tgt="channel", static="email"),
            FieldMap(src="to", tgt="recipient", fn=lambda v: to_str(v) or ""),
            FieldMap(src=None, tgt="template_code", static=None),
            FieldMap(src="subject", tgt="subject", fn=nullable_str),
            FieldMap(src="message", tgt="content", fn=lambda v: to_str(v) or ""),
            FieldMap(src=None, tgt="params_json", static=None),
            FieldMap(src=None, tgt="provider", static=None),
            FieldMap(src=None, tgt="request_id", static=None),
            FieldMap(src="status", tgt="status", fn=lambda v: "sent" if to_int(v) == 1 else "failed"),
            FieldMap(src="fail_reason", tgt="error_msg", fn=nullable_str),
            FieldMap(src=None, tgt="sent_at", static=None),
            FieldMap(src=None, tgt="origin_type", static=None),
            FieldMap(src="uid", tgt="origin_id", fn=lambda v: to_int(v) or None),
            FieldMap(src="create_time", tgt="created_at", fn=_ts),
            FieldMap(src=None, tgt="updated_at", static=None),
        ],
    ),

    # ---------- message_logs from shd_message_log ----------
    TableMapper(
        source_table="shd_message_log",
        target_table="message_logs",
        order=151,
        fields=[
            FieldMap(src="id", tgt="id"),
            FieldMap(src=None, tgt="plugin_id", static=None),
            FieldMap(src=None, tgt="driver_key", static=None),
            FieldMap(src=None, tgt="trace_id", static=None),
            FieldMap(src=None, tgt="channel", static="sms"),
            FieldMap(src="phone", tgt="recipient", fn=lambda v: to_str(v) or ""),
            FieldMap(src="template_code", tgt="template_code", fn=nullable_str),
            FieldMap(src=None, tgt="subject", static=None),
            FieldMap(src="content", tgt="content", fn=lambda v: to_str(v) or ""),
            FieldMap(src=None, tgt="params_json", static=None),
            FieldMap(src=None, tgt="provider", static=None),
            FieldMap(src=None, tgt="request_id", static=None),
            FieldMap(src="status", tgt="status", fn=lambda v: "sent" if to_int(v) == 1 else "failed"),
            FieldMap(src="fail_reason", tgt="error_msg", fn=nullable_str),
            FieldMap(src=None, tgt="sent_at", static=None),
            FieldMap(src=None, tgt="origin_type", static=None),
            FieldMap(src="uid", tgt="origin_id", fn=lambda v: to_int(v) or None),
            FieldMap(src="create_time", tgt="created_at", fn=_ts),
            FieldMap(src=None, tgt="updated_at", static=None),
        ],
    ),

    # ---------- gateway_logs (shd_pay_log) ----------
    TableMapper(
        source_table="shd_pay_log",
        target_table="gateway_logs",
        order=160,
        fields=[
            FieldMap(src="id", tgt="id"),
            FieldMap(src=None, tgt="plugin_id", static=None),
            FieldMap(src=None, tgt="gateway_key", static=None),
            FieldMap(src="payment", tgt="gateway", fn=lambda v: to_str(v) or "unknown"),
            FieldMap(src=None, tgt="action", static="precreate"),
            FieldMap(src="trans_id", tgt="out_trade_no", fn=lambda v: str(v) if v is not None else None),
            FieldMap(src=None, tgt="trade_no", static=None),
            FieldMap(src="invoice_id", tgt="invoice_id", fn=lambda v: to_int(v) or None),
            FieldMap(src=None, tgt="trace_id", static=None),
            FieldMap(src=None, tgt="request_data", static=None),
            FieldMap(src=None, tgt="response_data", static=None),
            FieldMap(src="status", tgt="result_status", fn=lambda v: "success" if to_str(v) in ("Success", "success", "1") else "pending"),
            FieldMap(src="description", tgt="error_msg", fn=nullable_str),
            FieldMap(src=None, tgt="ip_address", static=None),
            FieldMap(src="create_time", tgt="created_at", fn=_ts),
            FieldMap(src=None, tgt="updated_at", static=None),
        ],
    ),
]


# =============================================================================
# 四、迁移器主类
# =============================================================================

@dataclass
class DbConfig:
    host: str = "127.0.0.1"
    port: int = 3306
    user: str = ""
    password: str = ""
    database: str = ""


@dataclass
class MigrationStats:
    table: str
    target: str
    source_rows: int = 0
    inserted: int = 0
    failed: int = 0
    skipped: int = 0
    errors: list[str] = field(default_factory=list)

    def __str__(self) -> str:
        return (f"  {self.table:32s} → {self.target:30s} "
                f"源行 {self.source_rows:>6}  入库 {self.inserted:>6}  "
                f"失败 {self.failed:>4}  跳过 {self.skipped:>4}")


class Migrator:
    def __init__(
        self,
        dump_path: Path,
        db_config: DbConfig,
        mappers: list[TableMapper] | None = None,
        only_tables: set[str] | None = None,
        batch_size: int = 500,
        dry_run: bool = False,
        truncate_first: bool = False,
    ):
        self.dump_path = dump_path
        self.cfg = db_config
        self.mappers = mappers if mappers is not None else MAPPERS
        self.only_tables = only_tables
        self.batch_size = batch_size
        self.dry_run = dry_run
        self.truncate_first = truncate_first
        self.conn: pymysql.Connection | None = None

        # 按源表分组映射器（同一源表可能映射到多个目标表，如 shd_email_log+shd_message_log→message_logs）
        self._source_to_mappers: dict[str, list[TableMapper]] = {}
        for m in self.mappers:
            self._source_to_mappers.setdefault(m.source_table, []).append(m)

        # 按迁移顺序排序
        self._ordered_mappers = sorted(self.mappers, key=lambda m: m.order)

        self.stats: list[MigrationStats] = []
        self._stats_by_key: dict[tuple[str, str], MigrationStats] = {}

        # 辅助表：用于后处理（不直接迁移，但需扫描保留数据）
        # 例如 shd_pricing 用于 products.pricing JSON 转换
        self.auxiliary_tables: set[str] = {"shd_clients", "shd_products", *CATALOG_AUX_TABLES, *ARCHIVE_FIELDS}
        self._buffers = {}

    def _stats_for(self, source: str, target: str) -> MigrationStats:
        key = (source, target)
        if key not in self._stats_by_key:
            s = MigrationStats(table=source, target=target)
            self._stats_by_key[key] = s
            self.stats.append(s)
        return self._stats_by_key[key]

    def _connect(self) -> pymysql.Connection:
        import pymysql
        from pymysql.cursors import DictCursor

        return pymysql.connect(
            host=self.cfg.host,
            port=self.cfg.port,
            user=self.cfg.user,
            password=self.cfg.password,
            database=self.cfg.database,
            charset="utf8mb4",
            cursorclass=DictCursor,
            autocommit=False,
            connect_timeout=15,
            read_timeout=300,
            write_timeout=300,
        )

    def run(self) -> int:
        logger.info("=== 魔方财务 → 图拉云 turaidc 全量迁移器启动 ===")
        logger.info("源 dump: %s", self.dump_path)
        logger.info("目标库: %s:%s/%s", self.cfg.host, self.cfg.port, self.cfg.database)
        logger.info("模式: %s", "DRY-RUN" if self.dry_run else "EXECUTE")
        logger.info("白名单表: %s", self.only_tables or "(全部)")

        if not self.dump_path.is_file():
            logger.error("dump 文件不存在: %s", self.dump_path)
            return 2

        try:
            source_rows, source_tables = self._read_source_rows()
        except SqlDumpError as error:
            logger.error("dump 预检失败: %s", error)
            return 2
        except OSError as error:
            logger.error("无法读取 dump: %s", error.strerror or type(error).__name__)
            return 2
        selected = [m for m in self._ordered_mappers
                    if m.source_table in source_rows
                    and (self.only_tables is None or m.source_table in self.only_tables)]
        if not selected:
            logger.error("dump 预检失败: 没有匹配迁移映射的源记录")
            return 2
        if self.only_tables is not None:
            missing_tables = self.only_tables - {m.source_table for m in selected}
            if missing_tables:
                logger.error("dump 预检失败: 白名单表没有可迁移源记录: %s", ", ".join(sorted(missing_tables)))
                return 2

        targets = {m.target_table for m in selected}
        if self.truncate_first:
            selected_sources = source_tables if self.only_tables is None else source_tables & self.only_tables
            missing = {m.source_table for m in self._ordered_mappers
                       if m.target_table in targets and m.source_table not in selected_sources}
            if "invoices" in targets and "shd_invoice_items" not in source_tables:
                missing.add("shd_invoice_items")
            if missing:
                logger.error("dump 预检失败: 清空目标投影缺少所需源表: %s", ", ".join(sorted(missing)))
                return 2

        self.history = History(source_rows)
        self.catalog = CatalogHistory(source_rows)
        try:
            if not self.dry_run:
                self.conn = self._connect()
                with self.conn.cursor() as cur:
                    cur.execute("SET time_zone = '+00:00'")
                    # orders、invoices 和 services 的历史外键形成循环。
                    cur.execute("SET FOREIGN_KEY_CHECKS=0")
                if self.truncate_first:
                    self._truncate_targets(targets, source_tables)
            for mapper in selected:
                self._migrate_table(mapper, source_rows[mapper.source_table])
            if self.conn is not None:
                if "second_product_groups" in targets:
                    self._sync_third_product_groups(source_rows["shd_product_groups"])
                if "invoices" in targets:
                    self._insert_rows("mofang_migration_evidence", self.history.evidence_rows())
                    self._insert_rows("invoice_items", self.history.invoice_items())
                if targets & {"products", "first_product_groups", "second_product_groups"}:
                    self._insert_rows("mofang_migration_evidence", self._catalog_evidence())
                if any(entry.failed or entry.skipped for entry in self.stats):
                    self.conn.rollback()
                else:
                    if "second_product_groups" in targets:
                        targets.add("third_product_groups")
                    if "invoices" in targets:
                        targets.add("invoice_items")
                    self._check_relations(targets)
                    self.conn.commit()
        except Exception as error:
            if self.conn is not None:
                self.conn.rollback()
            logger.error("迁移批次未提交: %s (%s)", type(error).__name__, error.args[0] if error.args else "unknown")
            return 2
        finally:
            if self.conn is not None:
                self.conn.close()
                self.conn = None
            self._print_summary()
        return 2 if any(entry.failed or entry.skipped for entry in self.stats) else 0

    def _read_source_rows(self) -> tuple[dict[str, list[tuple[list[str], list[tuple[Any, ...]]]]], set[str]]:
        source_rows: dict[str, list[tuple[list[str], list[tuple[Any, ...]]]]] = {}
        scanner = DumpScanner(self.dump_path)
        with scanner.open_checked() as dump:
            create_cols = scanner.pre_scan_create_tables(dump)
            dump.seek(0)
            logger.info("识别 %d 张表的列结构，开始验证 INSERT 语句", len(create_cols))
            for table, columns, rows in scanner.scan(dump):
                if table in self._source_to_mappers or table in self.auxiliary_tables:
                    source_rows.setdefault(table, []).append((columns, rows))

        logger.info("扫描完成，命中 %d 张源表", len(source_rows))
        for table, batches in source_rows.items():
            logger.info("  %s: %d 行（%d 批次）", table, sum(len(rows) for _, rows in batches), len(batches))
        return source_rows, create_cols.keys() | source_rows.keys()

    def _insert_rows(self, table, rows) -> None:
        batch = []
        for row in rows:
            batch.append(row)
            if len(batch) >= self.batch_size:
                self._batch_insert(table, batch)
                batch.clear()
        if batch:
            self._batch_insert(table, batch)

    def _catalog_evidence(self):
        for key, payload in self.catalog.product_evidence.items():
            yield {"source_table": "shd_products", "source_id": key, "payload": payload}
        for (table, key), payload in self.catalog.group_evidence.items():
            source_table = "shd_product_first_groups" if table == "first_product_groups" else "shd_product_groups"
            yield {"source_table": source_table, "source_id": key, "payload": payload}

    def _foreign_keys(self, cursor):
        cursor.execute("""
            SELECT TABLE_NAME AS child, COLUMN_NAME AS link,
                   REFERENCED_TABLE_NAME AS parent, REFERENCED_COLUMN_NAME AS parent_key
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_SCHEMA = DATABASE()
        """)
        return cursor.fetchall()

    def _check_relations(self, targets: set[str]) -> None:
        """外键可因循环关联而暂缓，提交前校验恢复完整性。"""
        with self.conn.cursor() as cursor:
            for key in self._foreign_keys(cursor):
                child, parent, link, parent_key = (key[name] for name in ("child", "parent", "link", "parent_key"))
                if child not in targets:
                    continue
                missing = f"p.`{parent_key}` IS NULL" if parent in targets else "1=1"
                # 业务数据和它的身份父级同批导入，防止仅凭相同数字连接其他来源的记录。
                sql = f"""
                    SELECT 1 FROM `{child}` AS c
                    LEFT JOIN `{parent}` AS p ON c.`{link}` = p.`{parent_key}`
                    WHERE c.`{link}` IS NOT NULL AND {missing}
                    LIMIT 1
                """
                cursor.execute(sql)
                if cursor.fetchone():
                    raise ValueError(f"需在同批导入并核对父记录 {child}.{link} → {parent}")
            for child, col, parent in (("invoices", "order_id", "orders"), ("invoices", "service_id", "services"),
                                       ("orders", "service_id", "services"), ("services", "order_id", "orders"),
                                       ("services", "invoice_id", "invoices"), ("tickets", "service_id", "services")):
                if child not in targets or parent not in targets:
                    continue
                cursor.execute(f"""
                    SELECT 1 FROM `{child}` AS c JOIN `{parent}` AS p ON c.`{col}` = p.id
                    WHERE c.user_id <> p.user_id LIMIT 1
                """)
                if cursor.fetchone():
                    raise ValueError(f"关联双方客户不一致 {child}.{col} → {parent}")

    def _truncate_targets(self, targets: set[str], source_tables: set[str]) -> None:
        """按显式清空选项替换目标投影，在迁移事务中保留回滚能力。"""
        assert self.conn is not None
        targets = targets.copy()
        if "second_product_groups" in targets:
            targets.add("third_product_groups")
        if "invoices" in targets:
            targets.add("invoice_items")
        logger.info("清空目标投影表（%d 张）...", len(targets))
        with self.conn.cursor() as cur:
            for foreign_key in self._foreign_keys(cur):
                child, parent, link, parent_key = (
                    foreign_key[name] for name in ("child", "parent", "link", "parent_key")
                )
                if parent not in targets or child in targets:
                    continue
                cur.execute(f"""
                    SELECT 1 FROM `{child}` AS c
                    JOIN `{parent}` AS p ON c.`{link}` = p.`{parent_key}`
                    LIMIT 1
                """)
                if cur.fetchone():
                    raise ValueError(f"不能替换仍被批次外数据引用的父表 {parent} ← {child}.{link}")
            evidence = set(ARCHIVE_FIELDS) if "invoices" in targets else set()
            evidence.update(m.source_table for m in self._ordered_mappers
                            if m.target_table in targets & {"products", "first_product_groups", "second_product_groups"})
            evidence.intersection_update(source_tables)
            if evidence:
                placeholders = ",".join(["%s"] * len(evidence))
                cur.execute(f"DELETE FROM mofang_migration_evidence WHERE source_table IN ({placeholders})",
                            sorted(evidence))
            for table in sorted(targets):
                cur.execute(f"DELETE FROM `{table}`")

    def _post_map_fix(self, mapper: "TableMapper", mapped: dict) -> None:
        """行级后处理：修复特定表的数据兼容性问题"""
        tgt = mapper.target_table

        if tgt == "invoices":
            # invoice_no 为无效值时（空/None/字符串"NULL"/INV-0/纯0），用 id 生成唯一值
            inv_no = to_str(mapped.get("invoice_no"))
            norm = inv_no.strip().upper() if inv_no else ""
            INVALID_NO = {"", "INV-0", "0", "NULL", "NONE", "N/A", "-"}
            if not inv_no or norm in INVALID_NO:
                inv_id = to_int(mapped.get("id")) or 0
                mapped["invoice_no"] = f"INV-{inv_id:08d}"

        elif tgt == "orders":
            # order_no 为空时用 id 生成唯一后缀；源数据存在少量重复 order_no，由单行降级过滤
            ono = to_str(mapped.get("order_no"))
            if not ono or ono.upper() in ("NULL", "0", ""):
                oid = to_int(mapped.get("id")) or 0
                mapped["order_no"] = f"ORD-{oid:08d}"

        elif tgt == "operation_logs":
            # 不迁移源 id，避免与应用运行期间写入的日志主键冲突
            mapped.pop("id", None)

    def _migrate_table(
        self,
        mapper: TableMapper,
        batches: list[tuple[list[str], list[tuple]]],
    ) -> None:
        stats = self._stats_for(mapper.source_table, mapper.target_table)
        logger.info("[%s → %s] 开始迁移", mapper.source_table, mapper.target_table)

        for columns, rows in batches:
            for row in rows:
                stats.source_rows += 1
                # 将行打包为 dict（按列名）
                source_dict: dict[str, Any] = {}
                if columns:
                    for i, col in enumerate(columns):
                        source_dict[col] = row[i] if i < len(row) else None
                else:
                    # 无列名：按位置拿不到字段名，跳过
                    stats.skipped += 1
                    stats.errors.append(f"无列名 INSERT 跳过，row_count={len(row)}")
                    continue

                mapped = mapper.map_row(source_dict)
                # 简单校验
                if not mapped:
                    stats.skipped += 1
                    continue

                # 行级后处理：修复特定表的数据兼容性
                self._post_map_fix(mapper, mapped)
                self.history.adapt(mapper.target_table, source_dict, mapped)
                if mapper.target_table in {"orders", "invoices", "services"}:
                    mapped["deleted_at"] = _ts(source_dict.get("delete_time"))
                    if to_int(source_dict.get("delete_time")) > 0 and mapped["deleted_at"] is None:
                        raise ValueError(f"归档时间超出目标范围 {mapper.source_table}:{mapped['id']}")
                if mapper.target_table == "coupons" and not mapped.get("code"):
                    mapped["code"] = f"LEGACY-PROMO-{mapped['id']}"
                    mapped["name"] = f"历史优惠 {mapped['id']}"
                elif mapper.target_table == "coupons" and not mapped.get("name"):
                    mapped["name"] = mapped["code"]
                if not self.catalog.patch_row(mapper.target_table, source_dict, mapped):
                    stats.skipped += 1
                    continue

                if self.dry_run:
                    stats.inserted += 1
                    continue

                # 实际写入由批量缓冲处理
                self._buffer_insert(mapper, mapped, stats)

        # flush 剩余
        if not self.dry_run:
            self._flush_buffer(mapper, stats)

        logger.info("[%s → %s] 完成", mapper.source_table, mapper.target_table)

    def _buffer_insert(self, mapper: TableMapper, row: dict, stats: MigrationStats) -> None:
        key = f"{mapper.source_table}::{mapper.target_table}"
        buf = self._buffers.setdefault(key, [])
        buf.append(row)
        if len(buf) >= self.batch_size:
            self._flush_buffer(mapper, stats)

    def _flush_buffer(self, mapper: TableMapper, stats: MigrationStats) -> None:
        key = f"{mapper.source_table}::{mapper.target_table}"
        buf = self._buffers.pop(key, [])
        if not buf:
            return
        assert self.conn is not None
        try:
            self._batch_insert(mapper.target_table, buf)
            stats.inserted += len(buf)
        except Exception:
            stats.failed += len(buf)
            raise

    def _batch_insert(self, table: str, rows: list[dict]) -> None:
        if not rows:
            return
        assert self.conn is not None
        cols = list(rows[0].keys())
        # 统一所有行的列（处理可选字段差异）
        all_cols = set(cols)
        for r in rows[1:]:
            all_cols.update(r.keys())
        cols = sorted(all_cols)
        placeholders = ",".join(["%s"] * len(cols))
        col_names = ",".join(f"`{c}`" for c in cols)
        sql = f"INSERT INTO `{table}` ({col_names}) VALUES ({placeholders})"
        values: list[tuple] = []
        for r in rows:
            row = tuple(self._serialize_value(r.get(c)) for c in cols)
            values.append(row)
        with self.conn.cursor() as cur:
            cur.executemany(sql, values)
            affected = cur.rowcount
        # 调试：如果 affected 与 len(rows) 不匹配，打印警告
        if affected != len(rows) and affected != -1:
            logger.warning("[%s] executemany 影响 %d 行，但预期 %d 行", table, affected, len(rows))

    def _sync_third_product_groups(self, product_groups_batches: list[tuple[list[str], list[tuple]]]) -> None:
        """把 shd_product_groups 的数据复制到 third_product_groups

        源库只有两级组（first_groups + product_groups）。
        目标库 products.product_group_id 外键指向 third_product_groups.id。
        为使外键约束满足，把二级组数据也写入 third_product_groups。
        """
        if not product_groups_batches:
            logger.info("[third_groups] 源 shd_product_groups 无数据，跳过")
            return
        assert self.conn is not None
        logger.info("[third_groups] 同步二级组数据到 third_product_groups")

        source_ids = sorted({int(dict(zip(columns, row))["id"])
                             for columns, rows in product_groups_batches for row in rows})
        placeholders = ",".join(["%s"] * len(source_ids))
        with self.conn.cursor() as cur:
            cur.execute(f"""
                SELECT id, first_product_group_id, name, slug, description,
                       sort_order, is_visible, created_at, updated_at
                FROM second_product_groups WHERE id IN ({placeholders})
            """, source_ids)
            rows = cur.fetchall()

        if not rows:
            logger.info("[third_groups] second_product_groups 表为空，跳过")
            return

        # 写入 third_product_groups
        cols = ["id", "second_product_group_id", "name", "slug", "description",
                "sort_order", "is_visible", "created_at", "updated_at"]
        placeholders = ",".join(["%s"] * len(cols))
        col_names = ",".join(f"`{c}`" for c in cols)
        sql = f"INSERT INTO `third_product_groups` ({col_names}) VALUES ({placeholders})"
        values = [
            (r["id"], r["id"], r["name"], r["slug"],
             r["description"], r["sort_order"], r["is_visible"],
             r["created_at"], r["updated_at"])
            for r in rows
        ]
        with self.conn.cursor() as cur:
            cur.executemany(sql, values)
        logger.info("[third_groups] 完成，写入 %d 行", len(values))

    @staticmethod
    def _serialize_value(v: Any) -> Any:
        """将 Python 对象转换为 pymysql 可识别的值"""
        if v is None:
            return None
        if isinstance(v, (dict, list)):
            return json.dumps(v, ensure_ascii=False, default=str)
        if isinstance(v, bool):
            return 1 if v else 0
        return v

    def _print_summary(self) -> None:
        print("\n" + "=" * 90)
        print("迁移汇总")
        print("=" * 90)
        total_src = total_ins = total_fail = total_skip = 0
        for s in self.stats:
            print(s)
            total_src += s.source_rows
            total_ins += s.inserted
            total_fail += s.failed
            total_skip += s.skipped
        print("-" * 90)
        print(f"  合计:  源行 {total_src}  入库 {total_ins}  失败 {total_fail}  跳过 {total_skip}")

        # 错误打印前 10 条
        all_errors = [e for s in self.stats for e in s.errors]
        if all_errors:
            print("\n错误样例（前 10）:")
            for e in all_errors[:10]:
                print(f"  - {e}")


# =============================================================================
# 五、入口
# =============================================================================

CONFIG_ENV_PREFIX = "MOFANG_MIGRATE_"
DEFAULT_CONFIG_PATH = Path(__file__).resolve().parent / "mofang_migrate.conf"


def _env_value(key: str) -> str | None:
    """读取环境变量 MOFANG_MIGRATE_<KEY>（key 大写），未设置返回 None"""
    return os.environ.get(CONFIG_ENV_PREFIX + key.upper()) or None


def _load_config_file(config_path: Path) -> dict[str, str]:
    """解析 mofang_migrate.conf（INI 格式，[db] / [source] 两节）

    示例：
        [db]
        host = 127.0.0.1
        port = 3306
        user = turaidc
        password = <PASSWORD>
        database = turaidc

        [source]
        dump = /path/to/legacy_dump.sql
    """
    if not config_path.is_file():
        return {}
    parser = RawConfigParser()
    try:
        parser.read(config_path, encoding="utf-8")
    except Exception as e:
        logger.warning("配置文件 %s 解析失败，忽略: %s", config_path, e)
        return {}

    result: dict[str, str] = {}
    for section in ("db", "source"):
        if parser.has_section(section):
            for key in parser.options(section):
                value = parser.get(section, key).strip()
                if value:
                    result[f"{section}.{key}"] = value
    return result


def _discover_dump_files() -> list[Path]:
    """自动发现项目根 / 脚本目录下的魔方财务 dump 文件（25y_*.sql）"""
    script_dir = Path(__file__).resolve().parent
    project_root = script_dir.parent.parent
    candidates: dict[str, Path] = {}
    for base in (project_root, script_dir):
        for pattern in ("25y_*.sql", "*_mysql_data_*.sql"):
            for p in sorted(base.glob(pattern)):
                candidates[str(p.resolve())] = p.resolve()
    return sorted(candidates.values(), key=lambda p: p.stat().st_mtime, reverse=True)


def _pick_from_list(items: list[str], prompt: str, default_index: int = 0) -> str:
    print(prompt)
    for i, item in enumerate(items, start=1):
        marker = " (默认)" if i - 1 == default_index else ""
        print(f"  {i}. {item}{marker}")
    while True:
        try:
            raw = input(f"请输入序号 [1-{len(items)}]（回车选默认）: ").strip()
        except EOFError:
            print("  无输入，使用默认项。")
            return items[default_index]
        if raw == "":
            return items[default_index]
        try:
            idx = int(raw)
        except ValueError:
            print("  输入无效，请重新输入。")
            continue
        if 1 <= idx <= len(items):
            return items[idx - 1]
        print("  序号超出范围，请重新输入。")


def main() -> int:
    logging.basicConfig(
        level=logging.INFO,
        format="[%(asctime)s] %(levelname)s %(message)s",
        datefmt="%H:%M:%S",
    )

    p = argparse.ArgumentParser(description="魔方财务 → 图拉云 turaidc 全量定制迁移器")
    p.add_argument("--dump", help="源 MySQL dump 路径（缺省时自动发现 25y_*.sql 或读取配置）")
    p.add_argument("--config", default=str(DEFAULT_CONFIG_PATH), help="配置文件路径（INI，默认脚本同目录 mofang_migrate.conf）")
    p.add_argument("--host", help="目标库主机")
    p.add_argument("--port", type=int, help="目标库端口")
    p.add_argument("--user", help="目标库用户")
    p.add_argument("--password", help="目标库密码（也可用环境变量 MOFANG_MIGRATE_PASSWORD，避免明文入命令行）")
    p.add_argument("--database", help="目标库名")
    p.add_argument("--tables", default="", help="逗号分隔的白名单表名（默认全部）")
    p.add_argument("--batch-size", type=int, default=500)
    p.add_argument("--dry-run", action="store_true", help="仅预演，不写库")
    p.add_argument("--truncate", action="store_true", help="迁移前清空有源记录的目标投影（危险！仅干净库使用）")
    args = p.parse_args()

    # 合并配置：命令行 > 环境变量 > 配置文件
    file_cfg = _load_config_file(Path(args.config))

    def resolve(cli_value, file_key: str) -> str | None:
        env_key = file_key.split(".", 1)[1].upper()
        if cli_value not in (None, ""):
            return str(cli_value)
        env = _env_value(env_key)
        if env:
            return env
        return file_cfg.get(file_key)

    host = resolve(args.host, "db.host") or "127.0.0.1"
    port_raw = resolve(args.port if args.port else None, "db.port") or "3306"
    try:
        port = int(port_raw)
    except ValueError:
        logger.warning("端口值无效: %s，使用默认 3306", port_raw)
        port = 3306
    user = resolve(args.user, "db.user")
    password = resolve(args.password, "db.password")
    database = resolve(args.database, "db.database") or "turaidc"

    # dump 路径：命令行 > 环境变量 > 配置文件 > 自动发现
    dump = resolve(args.dump, "source.dump")
    if dump:
        dump_path = Path(dump)
    else:
        discovered = _discover_dump_files()
        if not discovered:
            logger.error(
                "未找到 dump 文件。请用 --dump 指定源 dump 路径，"
                "或在配置文件中配置 [source] dump，"
                "或把 25y_*.sql 放到项目根目录/backend/scripts 下。"
            )
            return 2
        if len(discovered) == 1:
            dump_path = discovered[0]
            logger.info("自动发现 dump: %s", dump_path)
        elif sys.stdin.isatty():
            chosen = _pick_from_list(
                [str(p) for p in discovered],
                "发现多个 dump 文件，请选择:",
            )
            dump_path = Path(chosen)
        else:
            dump_path = discovered[0]
            logger.warning(
                "检测到 %d 个 dump 文件，非交互模式默认选用最新的: %s",
                len(discovered),
                dump_path,
            )

    # 缺少连接凭据时给出清晰指引（凭据来自命令行/环境变量/配置文件）
    if not args.dry_run and (not user or not password):
        logger.error(
            "缺少目标库连接凭据（user/password）。请用 --user/--password 指定，"
            "或设置环境变量 %sUSER / %sPASSWORD，"
            "或在配置文件 %s 的 [db] 节填写。",
            CONFIG_ENV_PREFIX,
            CONFIG_ENV_PREFIX,
            DEFAULT_CONFIG_PATH,
        )
        return 2

    only_tables: set[str] | None = None
    if args.tables:
        only_tables = {t.strip() for t in args.tables.split(",") if t.strip()}

    cfg = DbConfig(
        host=host,
        port=port,
        user=user or "",
        password=password or "",
        database=database,
    )

    migrator = Migrator(
        dump_path=dump_path,
        db_config=cfg,
        only_tables=only_tables,
        batch_size=args.batch_size,
        dry_run=args.dry_run,
        truncate_first=args.truncate,
    )
    return migrator.run()


if __name__ == "__main__":
    raise SystemExit(main())
