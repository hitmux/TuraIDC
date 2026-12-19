#!/usr/bin/env python3
"""精确统计魔方 dump 各表 INSERT 行数（流式解析，不载入全部）。"""
from __future__ import annotations

import sys
from pathlib import Path

from mofang_to_turaidc_migrator import DumpScanner, SqlDumpError


def count_rows(dump_path: Path) -> dict[str, int]:
    counts: dict[str, int] = {}
    scanner = DumpScanner(dump_path)
    with scanner.open_checked() as dump:
        scanner.pre_scan_create_tables(dump)
        dump.seek(0)
        for table, _, rows in scanner.scan(dump):
            counts[table] = counts.get(table, 0) + len(rows)
    return counts


def main() -> int:
    if len(sys.argv) < 2:
        print("用法：python backend/scripts/count_mofang_rows.py <dump.sql>", file=sys.stderr)
        return 2
    dump = Path(sys.argv[1])
    try:
        counts = count_rows(dump)
    except (OSError, SqlDumpError) as exc:
        print(f"无法统计 dump 行数：{exc}", file=sys.stderr)
        return 2
    interesting = [
        "shd_clients", "shd_user", "shd_products", "shd_product_groups", "shd_product_first_groups",
        "shd_orders", "shd_invoices", "shd_invoice_items", "shd_host", "shd_user_products",
        "shd_configuration", "shd_upper_reaches", "shd_servers", "shd_pricing", "shd_ticket",
        "shd_ticket_reply", "shd_knowledge_base", "shd_knowledge_base_cats", "shd_pay_log",
        "shd_email_templates", "shd_message_template", "shd_email_log", "shd_message_log",
        "shd_activity_log", "shd_admin_log", "shd_promo_code", "shd_voucher", "shd_credit",
        "shd_accounts", "shd_currencies", "shd_news", "shd_base_info", "shd_plugin",
        "shd_payment_gateways", "shd_customfields", "shd_customfieldsvalues", "shd_contacts",
        "shd_role", "shd_auth_rule", "shd_auth_access", "shd_certifi_person", "shd_certifi_company",
        "shd_certification", "shd_sms_country", "shd_withdraw", "shd_contract",
        "shd_product_config_groups", "shd_product_config_options", "shd_product_config_links",
    ]
    print("=== 关键表行数 ===")
    for t in interesting:
        print(f"  {t:45s} {counts.get(t, 0):>8}")

    print("\n=== 全部非零行表 TOP 60 ===")
    for t, n in sorted(counts.items(), key=lambda kv: kv[1], reverse=True)[:60]:
        if n > 0:
            print(f"  {n:>8}  {t}")

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
