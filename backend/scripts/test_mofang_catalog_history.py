"""验证目录导入的库存、分组、价格及可售策略。"""

import json
import unittest

from mofang_catalog_history import CatalogHistory


def batches(**tables):
    return {
        f"shd_{table}": [
            (list(row), [tuple(row.values())]) for row in rows
        ]
        for table, rows in tables.items()
    }


ROOT = {"id": 9, "name": "云服务", "hidden": 0}
GROUP = {"id": 14, "gid": 9, "name": "本地机房", "hidden": 0}
PRODUCT = {
    "id": 42, "gid": 14, "name": "月付实例", "stock_control": 1, "qty": 0,
    "auto_setup": "", "pay_type": "recurring", "pay_method": "prepayment",
    "is_truename": 1, "hidden": 0, "retired": 0, "zjmf_api_id": 0, "upstream_pid": 0,
    "tax": 0, "prorata_billing": 0, "allow_qty": 0,
}
PRICE = {
    "id": 49, "type": "product", "relid": 42, "currency": 1,
    "monthly": "15.12", "msetupfee": "2.30",
    "quarterly": -1, "semiannually": -1, "annually": -1,
}


def catalog(**overrides):
    return CatalogHistory(batches(**{
        "product_first_groups": [ROOT],
        "product_groups": [GROUP],
        "currencies": [{"id": 1, "code": "CNY"}],
        "pricing": [PRICE],
        **overrides,
    }))


class CatalogHistoryTest(unittest.TestCase):
    def test_reads_production_billing_json_without_releasing_unsupported_modes(self):
        history = catalog(pricing=[{**PRICE, "onetime": "65.00", "osetupfee": "3.00"}])
        for mode in ("free", "onetime"):
            with self.subTest(mode=mode):
                source = {**PRODUCT, "pay_type": json.dumps({"pay_type": mode, "pay_ontrial_status": 0})}
                row = {}
                history.patch_row("products", source, row)
                evidence = history.product_evidence[42]
                self.assertEqual(evidence["billing_mode"], mode)
                self.assertEqual(row["pricing"], {})
                self.assertEqual(row["status"], 0)
                self.assertIn(f"target_checkout_unsupported:{mode}", evidence["reasons"])
                self.assertEqual(evidence["pricing_rows"][0]["periods"]["onetime"], {
                    "amount": "65.00", "setup_fee": "3.00",
                })

        history = catalog()
        row = {}
        history.patch_row("products", {
            **PRODUCT, "pay_type": '{"pay_type":"recurring","pay_ontrial_status":0}',
        }, row)
        self.assertEqual(row["status"], 1)
        self.assertEqual(row["pricing"]["monthly"], "15.12")

    def test_corrupt_billing_data_and_trial_policy_remain_blocked(self):
        for value, reason in (
            ('{"pay_type":', "unknown_or_unsupported_payment_terms"),
            ('{"pay_type":"recurring","pay_ontrial_status":1}', "source_trial_policy_unsupported"),
            ('{"pay_type":["recurring"]}', "unknown_or_unsupported_payment_terms"),
        ):
            with self.subTest(value=value):
                history = catalog()
                row = {}
                history.patch_row("products", {**PRODUCT, "pay_type": value}, row)
                self.assertEqual(row["status"], 0)
                self.assertIn(reason, history.product_evidence[42]["reasons"])

    def test_finite_sold_out_and_unlimited_are_distinct(self):
        history = catalog()
        for source, expected in (
            (PRODUCT, 0),
            ({**PRODUCT, "stock_control": 0, "qty": 25}, -1),
            ({**PRODUCT, "stock_control": 1, "qty": -1}, 0),
            ({**PRODUCT, "stock_control": None, "qty": 25}, 0),
        ):
            target = {}
            history.patch_row("products", source, target)
            self.assertEqual(target["stock"], expected)
        self.assertEqual(target["status"], 0)
        self.assertIn("unknown_or_invalid_stock", history.product_evidence[42]["reasons"])

    def test_relation_keeps_three_level_offsets_and_parent_ids(self):
        history = catalog()
        second = {"first_product_group_id": 58}
        self.assertTrue(history.patch_row("second_product_groups", ROOT, second))
        self.assertEqual(second["id"], 109)
        self.assertEqual(second["first_product_group_id"], 58)
        self.assertEqual(history.group_evidence["second_product_groups", 9]["target_id"], 109)
        self.assertEqual(history.group_evidence["second_product_groups", 9]["first_group_id"], 58)

        third = {}
        self.assertTrue(history.patch_row("third_product_groups", GROUP, third))
        self.assertEqual(third["id"], 1014)
        self.assertEqual(third["second_product_group_id"], 109)
        self.assertEqual(history.group_evidence["third_product_groups", 14]["target_id"], 1014)
        self.assertEqual(history.group_evidence["third_product_groups", 14]["second_group_id"], 109)

        valid_product = {}
        history.patch_row("products", PRODUCT, valid_product)
        self.assertEqual(valid_product["product_group_id"], 1014)
        self.assertEqual(history.product_evidence[42]["target_group_id"], 1014)

        orphan = {**GROUP, "gid": 259}
        history = catalog(product_groups=[orphan])
        self.assertFalse(history.patch_row("third_product_groups", orphan, {}))
        target = {}
        history.patch_row("products", PRODUCT, target)
        self.assertIsNone(target["product_group_id"])
        self.assertEqual(target["status"], 0)

    def test_supported_price_and_global_fee_without_guessing_other_cycles(self):
        history = catalog()
        row = {}
        history.patch_row("products", PRODUCT, row)
        self.assertEqual(row["pricing"], {
            "monthly": "15.12", "quarterly": "-1.00", "semiannually": "-1.00", "annually": "-1.00",
        })
        self.assertEqual(row["setup_fee"], "2.30")
        self.assertEqual(row["status"], 1)
        self.assertEqual(row["auto_setup"], 0)
        self.assertIs(row["purchase_requires"]["require_verification"], True)

    def test_retains_zero_long_period_prices_and_original_setup_fees_in_evidence(self):
        history = catalog(pricing=[{
            **PRICE, "quarterly": "31.00", "qsetupfee": "3.40", "semiannually": "0.00",
            "ssetupfee": "1.20", "fourly": "45.99", "foursetupfee": "4.44",
        }])
        row = {}
        history.patch_row("products", PRODUCT, row)
        evidence = history.product_evidence[42]
        self.assertEqual(row["status"], 0)
        self.assertEqual(row["pricing"]["quarterly"], "31.00")
        self.assertNotIn("fourly", row["pricing"])
        self.assertEqual(row["setup_fee"], "0.00")
        self.assertEqual(evidence["pricing_rows"][0]["periods"]["fourly"], {"amount": "45.99", "setup_fee": "4.44"})
        self.assertEqual(evidence["pricing_rows"][0]["periods"]["semiannually"], {"amount": "0.00", "setup_fee": "1.20"})
        self.assertIn("variable_cycle_setup_fee", evidence["reasons"])
        self.assertIn("unsupported_sale_cycle_or_zero_price:semiannually", evidence["reasons"])

    def test_missing_option_names_and_unconfirmed_upstream_prevent_release(self):
        history = catalog(
            currencies=[],
            product_config_links=[{"id": 100, "gid": 101, "pid": 42}],
            product_config_options=[{"id": 102, "gid": 101, "option_type": 8}],
            product_config_options_sub=[{"id": 103, "config_id": 102}],
            zjmf_finance_api=[{"id": 5, "status": 1, "secret": "不进入核查输出"}],
        )
        target = {}
        source = {**PRODUCT, "auto_setup": None, "zjmf_api_id": 5, "upstream_pid": 107}
        history.patch_row("products", source, target)
        evidence = history.product_evidence[42]
        self.assertEqual(target["status"], 0)
        self.assertEqual(target["auto_setup"], 0)
        self.assertIsNone(target["config_options"])
        self.assertEqual(evidence["upstream"], {
            "source_provider_id": 5, "upstream_product_id": 107, "source_provider_present": True,
        })
        self.assertEqual(evidence["configuration"][0]["items"][0]["choices"][0]["source_id"], 103)
        self.assertIn("missing_option_labels", evidence["reasons"])
        self.assertIn("missing_provision_strategy", evidence["reasons"])
        self.assertIn("pricing_currency_unverified", evidence["reasons"])

    def test_complete_select_projected_with_exact_price_remains_held_for_checkout_validation(self):
        history = catalog(
            pricing=[PRICE, {
                "id": 104, "type": "configoptions", "relid": 103, "currency": 1,
                "monthly": "1.20", "msetupfee": "0.00",
            }],
            product_config_links=[{"id": 100, "gid": 101, "pid": 42}],
            product_config_options=[{
                "id": 102, "gid": 101, "option_type": 8, "option_name": "memory|内存", "senior": 0, "hidden": 0,
            }],
            product_config_options_sub=[{
                "id": 103, "config_id": 102, "option_name": "2048|2 GB", "hidden": 0,
            }],
        )
        target = {}
        history.patch_row("products", PRODUCT, target)
        option, = target["config_options"]
        self.assertEqual((option["field"], option["name"]), ("memory", "内存"))
        self.assertEqual(option["sub"][0]["value"], "2048")
        self.assertEqual(option["sub"][0]["pricing"], {"monthly": "1.20"})
        self.assertEqual(target["status"], 0)
        self.assertIn("option_checkout_parity_unverified", history.product_evidence[42]["reasons"])


if __name__ == "__main__":
    unittest.main()
