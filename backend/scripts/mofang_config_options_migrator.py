#!/usr/bin/env python3
"""魔方财务 → 图拉云：组装 products.config_options 配置项 JSON

来源表（老站 dump，shd_ 前缀）：
- shd_product_config_links   产品配置关联（按 pid 关联产品）
- shd_product_config_options 配置项定义
- shd_product_config_options_sub 配置项子选项
- shd_pricing                （可选）子选项价格，仅用于参考

目标：products.config_options 必须是配置项数组，每项含：
  field / name / option_type / hidden / sub / qty_minimum / qty_maximum / parameter / unit

硬性要求（防止报价接口 500）：
- 严禁把对接元数据（mofang_host / zjmf_api_id / upstream_pid）写进 config_options；
  对接字段应放 product_upstream_bindings。
- OS 配置项（option_type=5）的每个 sub 必须填充 version 字段，格式 `大类^版本`，
  前端 buildOsGroups 依赖该格式分组。

用法：
  python3 mofang_config_options_migrator.py --dump 25y_*.sql [--output update.sql] [--dry-run]
"""

from __future__ import annotations

import argparse
import json
import logging
import sys
from pathlib import Path
from typing import Any, Iterable

logging.basicConfig(level=logging.INFO, format="[%(levelname)s] %(message)s")
logger = logging.getLogger("config-options-migrator")

# 与后端 HandlesOrderCalculation::TYPE_FIELD_MAP 保持一致
TYPE_FIELD_MAP = {
    4: "ip_num",
    5: "os",
    6: "cpu",
    7: "cpu",
    8: "memory",
    9: "memory",
    10: "bw",
    11: "bw",
    12: "area",
    13: "system_disk_size",
    14: "system_disk_size",
    16: "cpu",
    17: "memory",
    18: "bw",
    19: "system_disk_size",
}

OS_OPTION_TYPE = 5


def _import_scanner():
    """复用主迁移器的 DumpScanner（同目录）。"""
    sys.path.insert(0, str(Path(__file__).resolve().parent))
    from mofang_to_turaidc_migrator import DumpScanner  # type: ignore

    return DumpScanner


def _row_to_dict(columns: list[str], row: tuple) -> dict[str, Any]:
    return dict(zip(columns, row))


def _opt(d: dict[str, Any], *names: str, default: Any = None) -> Any:
    for name in names:
        if name in d and d[name] is not None:
            return d[name]
    return default


def _to_int(v: Any, default: int = 0) -> int:
    try:
        return int(float(v))
    except (TypeError, ValueError):
        return default


def _to_str(v: Any, default: str = "") -> str:
    if v is None:
        return default
    return str(v).strip()


def _clean_os_version(raw: str) -> str:
    """把 sub.option_name 解析成 `大类^版本` 格式。

    源数据常见混乱格式：
      - `12|CentOS^CentOS-7.6.1810-x64`（id|大类^版本）
      - `Windows^Windows^Windows7`（多余 ^）
      - `Windows2022|Windows`（名称|大类，无版本）
    """
    text = _to_str(raw)
    if not text:
        return ""

    # 去掉 `数字|` 前缀（老站 id 前缀）
    text = text.split("|", 1)[-1].strip()

    # 合并连续的 ^
    while "^^" in text:
        text = text.replace("^^", "^")

    parts = [p.strip() for p in text.split("^") if p.strip()]
    if not parts:
        return ""

    if len(parts) == 1:
        # 无版本：大类即唯一段，版本留空由后端兜底
        return f"{parts[0]}^"

    # 大类 = 第一个段；版本 = 其余段合并（保留 Windows7-2008R2 等）
    family = parts[0]
    version = "^".join(parts[1:])

    return f"{family}^{version}"


def _split_option_name(raw_name: str) -> tuple[str, str]:
    """拆分魔方 3.7.6 `field|显示名称` 格式的配置项名称。"""
    text = _to_str(raw_name)
    if "|" in text:
        left, right = text.split("|", 1)
        left_clean = left.strip()
        right_clean = right.strip()
        if (
            left_clean
            and right_clean
            and left_clean.isascii()
            and (left_clean[0].isalpha() or left_clean[0] == "_")
            and all(ch.isalnum() or ch == "_" for ch in left_clean)
        ):
            return left_clean, right_clean
    return "", text


def _field_for_option(option: dict[str, Any]) -> str:
    explicit = _to_str(_opt(option, "field"), "")
    if explicit:
        return explicit
    inferred, _ = _split_option_name(_to_str(_opt(option, "option_name", "name"), ""))
    if inferred:
        return inferred
    option_type = _to_int(_opt(option, "option_type", "type"), -1)
    return TYPE_FIELD_MAP.get(option_type, "")


def _build_option_item(
    option_id: int,
    option: dict[str, Any],
    subs_by_option: dict[int, list[dict[str, Any]]],
    link: dict[str, Any] | None = None,
) -> dict[str, Any]:
    raw_name = _to_str(_opt(option, "option_name", "name"), f"配置项{option_id}")
    _, display_name = _split_option_name(raw_name)
    qty_min_raw = _opt(link, "qty_minimum", "qtymin") if link else None
    qty_max_raw = _opt(link, "qty_maximum", "qtymax") if link else None
    if qty_min_raw is None:
        qty_min_raw = _opt(option, "qty_minimum", "qtymin")
    if qty_max_raw is None:
        qty_max_raw = _opt(option, "qty_maximum", "qtymax")

    item: dict[str, Any] = {
        "field": _field_for_option(option),
        "name": display_name or f"配置项{option_id}",
        "option_type": _to_int(_opt(option, "option_type", "type"), 0),
        "hidden": 1 if _to_int(_opt(option, "hidden"), 0) == 1 else 0,
        "qty_minimum": _to_int(qty_min_raw, 0),
        "qty_maximum": _to_int(qty_max_raw, 0),
        "parameter": _to_str(_opt(option, "parameter", "param"), ""),
        "unit": _to_str(_opt(option, "unit"), ""),
    }

    subs = sorted(
        subs_by_option.get(option_id, []),
        key=lambda row: (_to_int(_opt(row, "sort_order", "order"), 0), _to_int(_opt(row, "id", "sub_id"), 0)),
    )
    normalized_subs: list[dict[str, Any]] = []
    for sub in subs:
        option_name = _to_str(_opt(sub, "option_name", "name"), "")
        normalized: dict[str, Any] = {
            "id": _to_int(_opt(sub, "id", "sub_id")),
            "option_name": option_name,
        }
        # OS 子项必须带 version（大类^版本）
        if item["option_type"] == OS_OPTION_TYPE:
            normalized["version"] = _clean_os_version(
                _opt(sub, "version", default=option_name)  # type: ignore[arg-type]
            )
        normalized_subs.append(normalized)

    if normalized_subs:
        item["sub"] = normalized_subs

    return item


def _build_config_options(
    links: list[dict[str, Any]],
    options_by_id: dict[int, dict[str, Any]],
    subs_by_option: dict[int, list[dict[str, Any]]],
    options_by_gid: dict[int, list[dict[str, Any]]] | None = None,
) -> dict[int, list[dict[str, Any]]]:
    """按产品 pid 聚合 config_options。

    兼容两种魔方关联模型：
    1. 选项直连：shd_product_config_links 含 config_id / option_id / cid；
    2. 配置组关联（ZJMF 3.7.6）：shd_product_config_links 含 gid -> shd_product_config_options.gid。
    """
    result: dict[int, list[dict[str, Any]]] = {}
    seen_product_options: dict[int, set[int]] = {}
    by_gid = options_by_gid or {}

    for link in links:
        pid = _to_int(_opt(link, "pid", "product_id"))
        if pid <= 0:
            continue

        direct_option_id = _to_int(_opt(link, "config_id", "option_id", "cid"))
        if direct_option_id > 0:
            option = options_by_id.get(direct_option_id)
            if option is None:
                logger.warning("[skip] 配置项 %d 无定义，产品 %d 忽略该关联", direct_option_id, pid)
                continue
            seen = seen_product_options.setdefault(pid, set())
            if direct_option_id in seen:
                continue
            seen.add(direct_option_id)
            result.setdefault(pid, []).append(
                _build_option_item(direct_option_id, option, subs_by_option, link=link)
            )
            continue

        gid = _to_int(_opt(link, "gid", "group_id"))
        if gid <= 0:
            continue

        group_options = sorted(
            by_gid.get(gid, []),
            key=lambda row: (_to_int(_opt(row, "order", "sort_order"), 0), _to_int(_opt(row, "id"), 0)),
        )
        if not group_options:
            logger.warning("[skip] 配置组 %d 下无配置项，产品 %d 忽略该关联", gid, pid)
            continue

        seen = seen_product_options.setdefault(pid, set())
        for option in group_options:
            option_id = _to_int(_opt(option, "id"))
            if option_id <= 0 or option_id in seen:
                continue
            seen.add(option_id)
            result.setdefault(pid, []).append(
                _build_option_item(option_id, option, subs_by_option, link=link)
            )

    return result


def _emit_sql(products: dict[int, list[dict[str, Any]]], output: Path | None) -> tuple[int, int]:
    lines: list[str] = []
    total_os_items = 0
    missing_version = 0

    for pid in sorted(products):
        payload = json.dumps(products[pid], ensure_ascii=False)
        escaped = payload.replace("\\", "\\\\").replace("'", "\\'")
        lines.append(
            "UPDATE `products` SET `config_options` = '%s' WHERE `id` = %d;"
            % (escaped, pid)
        )
        for item in products[pid]:
            if item["option_type"] == OS_OPTION_TYPE:
                total_os_items += 1
                for sub in item.get("sub", []):
                    version = _to_str(sub.get("version", ""))
                    if not version or version.endswith("^"):
                        missing_version += 1

    sql = "\n".join(lines)
    if output is None:
        print(sql)
    else:
        output.write_text(sql, encoding="utf-8")
        logger.info("SQL 已写入 %s（%d 行）", output, len(lines))

    return total_os_items, missing_version


def main() -> int:
    parser = argparse.ArgumentParser(description="组装 products.config_options 配置项 JSON")
    parser.add_argument("--dump", required=True, help="魔方财务 dump SQL 文件（25y_*.sql）")
    parser.add_argument("--output", default=None, help="输出 UPDATE SQL 文件（默认 stdout）")
    parser.add_argument("--dry-run", action="store_true", help="只统计，不输出 SQL")
    args = parser.parse_args()

    dump_path = Path(args.dump)
    if not dump_path.is_file():
        logger.error("dump 文件不存在：%s", dump_path)
        return 1

    scanner = _import_scanner()(dump_path)

    links: list[dict[str, Any]] = []
    options_by_id: dict[int, dict[str, Any]] = {}
    options_by_gid: dict[int, list[dict[str, Any]]] = {}
    subs_by_option: dict[int, list[dict[str, Any]]] = {}

    with scanner.open_checked() as dump:
        scanner.pre_scan_create_tables(dump)
        dump.seek(0)
        for table, columns, rows in scanner.scan(dump):
            for row in rows:
                d = _row_to_dict(columns, row)
                if table.endswith("product_config_links"):
                    links.append(d)
                elif table.endswith("product_config_options_sub"):
                    owner = _to_int(_opt(d, "config_id", "pid", "gid"))
                    if owner > 0:
                        subs_by_option.setdefault(owner, []).append(d)
                elif table.endswith("product_config_options"):
                    oid = _to_int(_opt(d, "id"))
                    if oid > 0:
                        options_by_id[oid] = d
                        gid = _to_int(_opt(d, "gid", "group_id"))
                        if gid > 0:
                            options_by_gid.setdefault(gid, []).append(d)

    logger.info(
        "解析完成：links=%d options=%d subs=%d",
        len(links),
        len(options_by_id),
        sum(len(v) for v in subs_by_option.values()),
    )

    products = _build_config_options(links, options_by_id, subs_by_option, options_by_gid)
    logger.info("涉及产品数：%d", len(products))

    os_items, missing_version = _emit_sql(products, None if args.dry_run else Path(args.output) if args.output else None)
    logger.info("os_items=%d missing_version=%d", os_items, missing_version)

    if args.dry_run:
        logger.info("--dry-run：未输出 SQL")

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
