"""重建魔方目录的关系和价格证据，只有业务口径明确时才开放商品。"""

from __future__ import annotations

import json
from collections import defaultdict
from decimal import Decimal, InvalidOperation
from typing import Any


# 目标的商品配置只接受这四个周期；报价以正价为有效周期。
SALE_CYCLES = ("monthly", "quarterly", "semiannually", "annually")
SECOND_GROUP_ID_OFFSET = 100
THIRD_GROUP_ID_OFFSET = 1000
CYCLE_SETUP_FIELDS = {
    "hour": "hsetupfee",
    "day": "dsetupfee",
    "ontrial": "ontrialfee",
    "onetime": "osetupfee",
    "monthly": "msetupfee",
    "quarterly": "qsetupfee",
    "semiannually": "ssetupfee",
    "annually": "asetupfee",
    "biennially": "bsetupfee",
    "triennially": "tsetupfee",
    "fourly": "foursetupfee",
    "fively": "fivesetupfee",
    "sixly": "sixsetupfee",
    "sevenly": "sevensetupfee",
    "eightly": "eightsetupfee",
    "ninely": "ninesetupfee",
    "tenly": "tensetupfee",
}

CATALOG_AUX_TABLES = {
    "shd_product_first_groups",
    "shd_product_groups",
    "shd_pricing",
    "shd_currencies",
    "shd_product_config_links",
    "shd_product_config_options",
    "shd_product_config_options_links",
    "shd_product_config_options_sub",
    "shd_zjmf_finance_api",
}

# 与 HandlesOrderCalculation 的枚举字段相符；数量阶梯及联动仍由各自业务入口验证。
SELECT_FIELDS = {6: "cpu", 8: "memory", 10: "bw", 12: "area", 13: "system_disk_size"}

def _integer(value: Any) -> int | None:
    if value is None:
        return None
    try:
        number = Decimal(str(value))
        if number.is_finite() and -2147483648 <= number <= 2147483647:
            return int(number) if number == number.to_integral_value() else None
    except (InvalidOperation, ValueError):
        pass
    return None


def _money(value: Any) -> Decimal | None:
    if value is None:
        return None
    try:
        number = Decimal(str(value))
        if number.is_finite() and abs(number) <= Decimal("9999999999.99"):
            cents = number.quantize(Decimal("0.01"))
            if number == cents:
                return cents
    except (InvalidOperation, ValueError):
        pass
    return None


def _text(value: Any) -> str:
    return "" if value is None else str(value).strip()


def _row_value(row: dict, key: str) -> str | None:
    value = row.get(key)
    return None if value is None else str(value)


def _billing_mode(value: Any, reasons: list[str]) -> str | None:
    """生产使用 pay_type JSON，兼容早期导出的裸计费类型。"""
    modes = ("recurring", "free", "onetime")
    raw = _text(value)
    settings = value if isinstance(value, dict) else None
    if settings is None and raw.startswith("{"):
        try:
            settings = json.loads(raw)
        except (ValueError, RecursionError):
            return None
    if settings is None:
        return raw if raw in modes else None
    if not isinstance(settings, dict):
        return None
    if "pay_ontrial_status" in settings and _integer(settings["pay_ontrial_status"]) != 0:
        reasons.append("source_trial_policy_unsupported")
    mode = settings.get("pay_type")
    return mode if mode in modes else None



def _group_rows(rows: list[dict], field: str) -> dict[int, list[dict]]:
    result = defaultdict(list)
    for row in rows:
        key = _integer(row.get(field))
        if key is not None and key > 0:
            result[key].append(row)
    return dict(result)


class CatalogHistory:
    """为主迁移器的目录行提供映射，并保留逐商品核查结果。"""

    def __init__(self, source_rows: dict[str, list[tuple[list[str], list[tuple]]]]):
        tables = {
            table: [dict(zip(columns, row)) for columns, rows in batches for row in rows]
            for table, batches in source_rows.items()
            if table in CATALOG_AUX_TABLES
        }
        self.roots = _group_rows(tables.get("shd_product_first_groups", []), "id")
        self.groups = _group_rows(tables.get("shd_product_groups", []), "id")
        self.providers = _group_rows(tables.get("shd_zjmf_finance_api", []), "id")
        self.currencies = _group_rows(tables.get("shd_currencies", []), "id")
        self.links = _group_rows(tables.get("shd_product_config_links", []), "pid")
        self.options = _group_rows(tables.get("shd_product_config_options", []), "gid")
        self.subs = _group_rows(tables.get("shd_product_config_options_sub", []), "config_id")
        self.option_conditions = _group_rows(tables.get("shd_product_config_options_links", []), "config_id")
        pricing = tables.get("shd_pricing", [])
        self.pricing = _group_rows([row for row in pricing if row.get("type") == "product"], "relid")
        self.sub_pricing = _group_rows([row for row in pricing if row.get("type") == "configoptions"], "relid")
        self.product_evidence: dict[int, dict] = {}
        self.group_evidence: dict[tuple[str, int], dict] = {}

    def patch_row(self, target_table: str, source: dict, mapped: dict) -> bool:
        if target_table in ("first_product_groups", "second_product_groups", "third_product_groups"):
            return self._patch_group(target_table, source, mapped)
        if target_table == "products":
            self._patch_product(source, mapped)
        return True

    def _group_path(self, group_id: int | None) -> tuple[dict, dict] | None:
        groups = self.groups.get(group_id, [])
        if len(groups) != 1:
            return None
        group = groups[0]
        roots = self.roots.get(_integer(group.get("gid")), [])
        if len(roots) != 1:
            return None
        return group, roots[0]

    def _patch_group(self, target_table: str, source: dict, mapped: dict) -> bool:
        source_id = _integer(source.get("id"))
        if source_id is None or source_id <= 0:
            return False
        source_name = _text(source.get("name"))
        hidden = _integer(source.get("hidden"))
        reasons = []
        if not source_name:
            reasons.append("missing_group_name")
        if hidden not in (0, 1):
            reasons.append("unknown_group_visibility")
        evidence: dict[str, Any] = {"source_id": source_id, "reasons": reasons}

        if target_table == "second_product_groups":
            # shd_product_first_groups → second_product_groups（id = old_id + 100）。
            # 保留迁移器映射好的内置一级商品类型 first_product_group_id，不能覆写为 None。
            target_id = source_id + SECOND_GROUP_ID_OFFSET
            mapped["id"] = target_id
            evidence.update(
                target_id=target_id,
                first_group_id=_integer(mapped.get("first_product_group_id")),
            )
        elif target_table == "third_product_groups":
            # shd_product_groups → third_product_groups（id = old_id + 1000，second_product_group_id = gid + 100）。
            parent_source_id = _integer(source.get("gid"))
            target_id = source_id + THIRD_GROUP_ID_OFFSET
            target_parent_id = (
                parent_source_id + SECOND_GROUP_ID_OFFSET
                if parent_source_id is not None and parent_source_id > 0
                else None
            )
            if self._group_path(source_id) is None:
                reasons.append("missing_or_ambiguous_first_group")
            mapped["id"] = target_id
            mapped["second_product_group_id"] = target_parent_id
            evidence.update(
                target_id=target_id,
                source_parent_id=parent_source_id,
                second_group_id=target_parent_id,
            )

        self.group_evidence[(target_table, source_id)] = evidence
        mapped.update(
            name=source_name[:100] or f"历史分组 {source_id}",
            slug=f"mofang-{source_id}",
            is_visible=int(hidden == 0 and bool(source_name)),
        )
        # 三级组的父列非空，不能将缺失父级改成猜测值。
        return "missing_or_ambiguous_first_group" not in reasons

    def _patch_product(self, source: dict, mapped: dict) -> None:
        product_id = _integer(source.get("id"))
        group_id = _integer(source.get("gid"))
        group_path = self._group_path(group_id)
        reasons = []
        if group_path is None:
            reasons.append("missing_or_ambiguous_group")
        elif any(not _text(group.get("name")) or _integer(group.get("hidden")) != 0 for group in group_path):
            reasons.append("unverified_or_hidden_group")

        stock_control = _integer(source.get("stock_control"))
        quantity = _integer(source.get("qty"))
        if stock_control == 0:
            stock = -1
        elif stock_control == 1 and quantity is not None and quantity >= 0:
            stock = quantity
        else:
            stock = 0
            reasons.append("unknown_or_invalid_stock")

        # 空字符串表示人工开通，字段缺失与人工策略必须分别处理。
        auto_setup = _row_value(source, "auto_setup")
        if auto_setup is None:
            reasons.append("missing_provision_strategy")
        elif auto_setup not in ("", "payment"):
            reasons.append("unsupported_provision_strategy")
        billing_mode = _billing_mode(source.get("pay_type"), reasons)
        if billing_mode is None or source.get("pay_method") != "prepayment":
            reasons.append("unknown_or_unsupported_payment_terms")
        elif billing_mode in ("free", "onetime"):
            reasons.append(f"target_checkout_unsupported:{billing_mode}")
        if _integer(source.get("allow_qty")) != 0:
            reasons.append("unknown_or_unsupported_purchase_quantity_policy")
        if _integer(source.get("tax")) != 0 or _integer(source.get("prorata_billing")) != 0:
            reasons.append("unknown_or_unsupported_tax_or_proration")
        if not _text(source.get("name")):
            reasons.append("missing_product_name")

        requires_verification = _integer(source.get("is_truename"))
        if requires_verification not in (0, 1):
            reasons.append("unknown_identity_verification_policy")
        source_provider_id = _integer(source.get("zjmf_api_id"))
        upstream_product_id = _integer(source.get("upstream_pid"))
        provider = {
            "source_provider_id": source_provider_id,
            "upstream_product_id": upstream_product_id,
        }
        if source_provider_id and source_provider_id > 0 and upstream_product_id and upstream_product_id > 0:
            provider_rows = self.providers.get(source_provider_id, [])
            provider["source_provider_present"] = len(provider_rows) == 1
            # 源表的数字 ID 不能作为目标供应商和可售状态的证明。
            reasons.append("upstream_binding_unverified")
        elif source_provider_id != 0 or upstream_product_id != 0:
            reasons.append("unknown_or_incomplete_upstream_binding")
        elif auto_setup == "payment":
            reasons.append("native_automatic_provisioner_unverified")

        if billing_mode in ("free", "onetime"):
            # 保留原周期、一次性价格与安装费，避免把旧参考月价当成可下单周期。
            pricing, setup_fee = {}, "0.00"
            prices = [self._price_evidence(row) for row in self.pricing.get(product_id, [])]
        else:
            pricing, setup_fee, prices = self._map_pricing(product_id, reasons)
        configuration = self._configuration_evidence(product_id, reasons)
        config_options = (
            self._map_config_options(pricing, configuration)
            if source_provider_id == upstream_product_id == 0
            else None
        )
        if configuration and config_options is None:
            reasons.append("option_projection_unverified")
        elif config_options:
            # 缺省选项、实际账单和传参仍需在目标结算链逐商品验收。
            reasons.append("option_checkout_parity_unverified")
        hidden = _integer(source.get("hidden"))
        retired = _integer(source.get("retired"))
        if hidden not in (0, 1) or retired not in (0, 1):
            reasons.append("unknown_product_visibility")
        if hidden == 1 or retired == 1:
            reasons.append("source_product_not_for_sale")
        on_sale = not reasons

        target_group_id = (
            group_id + THIRD_GROUP_ID_OFFSET
            if group_path is not None and group_id is not None and group_id > 0
            else None
        )
        mapped.update(
            product_group_id=target_group_id,
            pricing=pricing,
            setup_fee=setup_fee,
            config_options=config_options,
            purchase_requires={"require_verification": requires_verification == 1}
            if requires_verification in (0, 1) else None,
            stock=stock,
            status=int(on_sale),
            auto_setup=0,
        )
        self.product_evidence[product_id] = {
            "source_id": product_id,
            "source_group_id": group_id,
            "target_group_id": mapped["product_group_id"],
            "stock_control": stock_control,
            "source_quantity": quantity,
            "target_stock": stock,
            "provision_strategy": auto_setup,
            "pay_type": _row_value(source, "pay_type"),
            "billing_mode": billing_mode,
            "pay_method": _row_value(source, "pay_method"),
            "require_verification": requires_verification,
            "upstream": provider,
            "pricing_rows": prices,
            "target_pricing": pricing,
            "target_setup_fee": setup_fee,
            "configuration": configuration,
            "options_projected": len(config_options or []),
            "released": on_sale,
            "reasons": reasons,
        }

    def _price_evidence(self, row: dict) -> dict:
        return {
            "source_id": _integer(row.get("id")),
            "currency_id": _integer(row.get("currency")),
            "periods": {
                cycle: {
                    "amount": _row_value(row, cycle),
                    "setup_fee": _row_value(row, fee_field),
                }
                for cycle, fee_field in CYCLE_SETUP_FIELDS.items()
            },
        }

    def _map_pricing(self, product_id: int, reasons: list[str]) -> tuple[dict, str, list[dict]]:
        rows = self.pricing.get(product_id, [])
        evidence = [self._price_evidence(row) for row in rows]
        if not rows:
            reasons.append("missing_pricing")
            return {}, "0.00", evidence

        supported = []
        for row in rows:
            currencies = self.currencies.get(_integer(row.get("currency")), [])
            if len(currencies) == 1 and _text(currencies[0].get("code")).upper() == "CNY":
                supported.append(row)
        if len(supported) == 1:
            row = supported[0]
        elif not supported and len(rows) == 1:
            # 用源数字建立核查投影。货币未知时始终下架。
            row = rows[0]
            reasons.append("pricing_currency_unverified")
        else:
            reasons.append("ambiguous_pricing_currency_or_rows")
            return {}, "0.00", evidence
        if len(rows) > 1:
            reasons.append("multiple_source_currency_rows")

        pricing = {}
        setup_fees = []
        for cycle, fee_field in CYCLE_SETUP_FIELDS.items():
            amount = _money(row.get(cycle))
            if amount is None:
                if cycle in SALE_CYCLES or row.get(cycle) is not None:
                    reasons.append(f"missing_or_invalid_price:{cycle}")
                continue
            if amount < 0:
                continue
            if cycle not in SALE_CYCLES or amount == 0:
                reasons.append(f"unsupported_sale_cycle_or_zero_price:{cycle}")
                continue
            fee = _money(row.get(fee_field))
            if fee is None or fee < 0:
                reasons.append(f"missing_or_invalid_setup_fee:{cycle}")
                continue
            setup_fees.append(fee)
            pricing[cycle] = str(amount)
        if not pricing:
            reasons.append("no_supported_price")
            return {}, "0.00", evidence

        # 目标只有商品级初装费，不得把某个周期的初装费套用到其他周期。
        if len(set(setup_fees)) != 1:
            reasons.append("variable_cycle_setup_fee")
        # Product::getPriceByBillingCycle 会对缺失周期按月付推价。
        # 显式负值保留「源商品该周期不可售」的约束。
        for cycle in SALE_CYCLES:
            pricing.setdefault(cycle, "-1.00")
        return pricing, str(setup_fees[0]) if len(set(setup_fees)) == 1 else "0.00", evidence

    def _configuration_evidence(self, product_id: int, reasons: list[str]) -> list[dict]:
        configuration = []
        for link in self.links.get(product_id, []):
            group_id = _integer(link.get("gid"))
            items = []
            for option in self.options.get(group_id, []):
                option_id = _integer(option.get("id"))
                choices = [
                    {
                        "source_id": _integer(sub.get("id")),
                        "label_present": bool(_text(sub.get("option_name"))),
                        "target_bind_id_present": bool(_integer(sub.get("upstream_id"))),
                        "hidden": _integer(sub.get("hidden")),
                        "qty_minimum": _integer(sub.get("qty_minimum")),
                        "qty_maximum": _integer(sub.get("qty_maximum")),
                        "pricing_ids": [
                            _integer(price.get("id"))
                            for price in self.sub_pricing.get(_integer(sub.get("id")), [])
                        ],
                    }
                    for sub in self.subs.get(option_id, [])
                ]
                items.append({
                    "source_id": option_id,
                    "type": _integer(option.get("option_type")),
                    "label_present": bool(_text(option.get("option_name"))),
                    "hidden": _integer(option.get("hidden")),
                    "qty_minimum": _integer(option.get("qty_minimum")),
                    "qty_maximum": _integer(option.get("qty_maximum")),
                    "condition_ids": [
                        _integer(condition.get("id"))
                        for condition in self.option_conditions.get(option_id, [])
                    ],
                    "choices": choices,
                })
            configuration.append({
                "link_id": _integer(link.get("id")),
                "option_group_id": group_id,
                "items": items,
            })

        if configuration:
            if any(not link["items"] for link in configuration):
                reasons.append("missing_option_definitions")
            if any(
                not item["label_present"] or any(not choice["label_present"] for choice in item["choices"])
                for link in configuration
                for item in link["items"]
            ):
                reasons.append("missing_option_labels")
        return configuration

    def _map_config_options(self, pricing: dict, evidence: list[dict]) -> list[dict] | None:
        if not evidence or not pricing:
            return None
        sale_cycles = [cycle for cycle, price in pricing.items() if Decimal(price) > 0]
        result = []
        field_names = set()
        for group in evidence:
            definitions = self.options.get(group["option_group_id"], [])
            if not definitions:
                return None
            for option in definitions:
                option_id = _integer(option.get("id"))
                option_type = _integer(option.get("option_type"))
                option_field = SELECT_FIELDS.get(option_type)
                option_name = _text(option.get("option_name"))
                display_name = option_name.split("|", 1)[-1].strip()
                if (
                    not option_id or not display_name or not option_field
                    or option_field in field_names or self.option_conditions.get(option_id)
                    or _integer(option.get("senior")) != 0
                    or _integer(option.get("hidden")) not in (0, 1)
                ):
                    return None
                field_names.add(option_field)
                choices = []
                seen_values = set()
                for sub in self.subs.get(option_id, []):
                    choice = self._map_config_choice(sub, sale_cycles)
                    if choice is None or choice["value"] in seen_values:
                        return None
                    seen_values.add(choice["value"])
                    choices.append(choice)
                if not any(choice["hidden"] == 0 for choice in choices):
                    return None
                result.append({
                    "id": option_id,
                    "field": option_field,
                    "name": display_name,
                    "option_name": option_name,
                    "option_type": option_type,
                    "option_mode": "select",
                    "hidden": _integer(option.get("hidden")),
                    "sort_order": _integer(option.get("order")) or 0,
                    "sub": sorted(choices, key=lambda choice: (choice["sort_order"], choice["id"])),
                })
        return sorted(result, key=lambda option: (option["sort_order"], option["id"]))

    def _map_config_choice(self, sub: dict, sale_cycles: list[str]) -> dict | None:
        sub_id = _integer(sub.get("id"))
        name = _text(sub.get("option_name"))
        value, separator, label = name.partition("|")
        value = value.strip()
        label = label.strip() if separator else value
        hidden = _integer(sub.get("hidden"))
        if not sub_id or not value or len(value) > 100 or not label or hidden not in (0, 1):
            return None

        rows = self.sub_pricing.get(sub_id, [])
        if len(rows) != 1:
            return None
        row = rows[0]
        currency_rows = self.currencies.get(_integer(row.get("currency")), [])
        if len(currency_rows) != 1 or _text(currency_rows[0].get("code")).upper() != "CNY":
            return None

        prices = {}
        for cycle in sale_cycles:
            price = _money(row.get(cycle))
            # 目标只有回退的费用字段，不能把初装费与正常选项费叠加。
            if price is None or price < 0 or _money(row.get(CYCLE_SETUP_FIELDS[cycle])) != 0:
                return None
            prices[cycle] = str(price)

        return {
            "id": sub_id,
            "value": value,
            "option_name_first": value,
            "option_name": label,
            "hidden": hidden,
            "sort_order": _integer(sub.get("sort_order")) or 0,
            "pricing": prices,
        }
