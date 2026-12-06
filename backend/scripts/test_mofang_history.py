"""迁入账务与软删边界回归。"""
import unittest
from decimal import Decimal

from mofang_history import History, invoice_amounts


def batch(*rows):
    return [(list(row), [tuple(row.values())]) for row in rows]


def source_invoice(**extra):
    return {"id": 10, "uid": 7, "status": "Paid", "type": "product",
            "subtotal": "25.00", "total": "25.00", "credit": "0.00", **extra}


def zpay_intent(**extra):
    return {"id": 99, "out_trade_no": "10", "merchant_id": "TestMerchant", "platform_trade_no": "fixture-trade-1",
            "expected_type": "alipay", "status": "paid", "expected_amount": "25.00", "paid_time": 100, **extra}


def zpay_account(**extra):
    return {"id": 49, "invoice_id": 10, "uid": 7, "gateway": "Zpay", "currency": "CNY",
            "trans_id": "fixture-trade-1", "amount_in": "25.00", **extra}


class MofangFinanceTest(unittest.TestCase):
    def test_paid_zpay_is_reconciled_but_not_an_operational_payment(self):
        history = History({
            "shd_invoices": batch(source_invoice(payment="Zpay")),
            "shd_zpay_intent": batch(zpay_intent(callback_token="fixture-must-not-be-archived")),
            "shd_accounts": batch(zpay_account()),
        })
        self.assertEqual(history.invoices[10]["paid_amount"], Decimal("25.00"))
        snapshot = history.invoices[10]["config_snapshot"]
        self.assertEqual(snapshot["migration_payment_state"], "legacy_posted")
        self.assertEqual(snapshot["legacy"]["zpay_intent_id"], 99)
        self.assertEqual(snapshot["legacy"]["reasons"], [])
        archived = next(row for row in history.evidence_rows() if row["source_table"] == "shd_zpay_intent")
        self.assertEqual(archived["payload"]["reconciliation"], {
            "state": "confirmed_paid", "invoice_id": 10, "account_id": 49,
        })
        self.assertNotIn("callback_token", archived["payload"])

    def test_zpay_rejects_wrong_receipts_and_ambiguous_source_identity(self):
        cases = (
            ([zpay_intent(merchant_id=None)], [zpay_account()]),
            ([zpay_intent(expected_amount="24.99")], [zpay_account()]),
            ([zpay_intent()], [zpay_account(uid=8)]),
            ([zpay_intent()], [zpay_account(currency="USD")]),
            ([zpay_intent()], [zpay_account(trans_id="unrelated")]),
            ([zpay_intent(platform_trade_no="INVALID TRADE")], [zpay_account(trans_id="INVALID TRADE")]),
            ([zpay_intent(platform_trade_no=" fixture-trade-1")], [zpay_account(trans_id=" fixture-trade-1")]),
            ([zpay_intent()], [zpay_account(delete_time=100)]),
            ([zpay_intent()], [zpay_account(refund=15)]),
            ([zpay_intent(invoice_id=11)], [zpay_account()]),
            ([zpay_intent(), zpay_intent(id=100, out_trade_no="11", merchant_id="DifferentMerchant")],
             [zpay_account()]),
            ([zpay_intent()], [zpay_account(), zpay_account(id=50, invoice_id=11, trans_id="FIXTURE-TRADE-1")]),
            ([zpay_intent(), zpay_intent(id=100, platform_trade_no="another-trade")], [zpay_account()]),
            ([zpay_intent(), zpay_intent(id=100, invoice_id=11, platform_trade_no="another-trade")], [zpay_account()]),
        )
        for intents, accounts in cases:
            with self.subTest(intents=intents, accounts=accounts):
                history = History({
                    "shd_invoices": batch(source_invoice(payment="Zpay")),
                    "shd_zpay_intent": batch(*intents),
                    "shd_accounts": batch(*accounts),
                })
                self.assertEqual(history.zpay_intents[99]["state"], "needs_reconciliation")
                self.assertEqual(history.invoices[10]["config_snapshot"]["migration_payment_state"],
                                 "needs_reconciliation")

    def test_initiated_dispositions_do_not_release_a_payment_session(self):
        for status, expected in (("Unpaid", "unpaid"), ("Cancelled", "cancelled"), (None, "missing")):
            with self.subTest(status=status):
                history = History({
                    "shd_invoices": batch(source_invoice(status=status, payment="Zpay")) if status else [],
                    "shd_zpay_intent": batch(zpay_intent(status="initiated", paid_time=0, platform_trade_no="")),
                })
                self.assertEqual(history.zpay_intents[99]["state"], "initiated_invoice_" + expected)
                if status == "Unpaid":
                    self.assertEqual(history.invoices[10]["config_snapshot"]["migration_payment_state"],
                                     "needs_reconciliation")

    def test_cancelled_invoice_preserves_unverified_payment_attempt(self):
        cases = (
            ({"payment": "UserCustom", "payment_status": "", "paid_time": 0}, True),
            ({"payment": "EpayAlipay"}, True),
            ({"payment_status": "Paid"}, True),
            ({"paid_time": 100}, True),
            ({"payment": "", "payment_status": "", "paid_time": "0"}, False),
        )
        for fields, pending in cases:
            with self.subTest(fields=fields):
                invoice = source_invoice(status="Cancelled", **fields)
                history = History({"shd_invoices": batch(invoice)})
                mapped = {"paid_at": "1970-01-01 00:01:40"}
                history.adapt("invoices", invoice, mapped)
                self.assertEqual(mapped["status"], 2)
                self.assertEqual(mapped["paid_amount"], Decimal("0.00"))
                self.assertIsNone(mapped["paid_at"])
                self.assertEqual(mapped["config_snapshot"]["migration_payment_state"],
                                 "needs_reconciliation" if pending else "verified")
                self.assertEqual(mapped["config_snapshot"]["legacy"]["reasons"],
                                 ["legacy_payment_attempt_unverified"] if pending else [])

    def test_same_owner_and_amount_on_renewal_never_confirms_usercustom_purchase(self):
        history = History({
            "shd_invoices": batch(source_invoice(payment="UserCustom"),
                                  source_invoice(id=11, type="renew", payment="Zpay")),
            "shd_accounts": batch(zpay_account(invoice_id=11)),
            "shd_zpay_intent": batch(zpay_intent(out_trade_no="11")),
            "shd_orders": batch({"id": 30, "uid": 7, "invoiceid": 10, "status": "Active"}),
        })
        self.assertEqual(history.invoices[10]["paid_amount"], Decimal("0.00"))
        self.assertEqual(history.invoices[11]["paid_amount"], Decimal("25.00"))
        self.assertIn("finance_paid_evidence_missing", history.invoices[10]["config_snapshot"]["legacy"]["reasons"])
        order = {}
        history.adapt("orders", history.rows["shd_orders"][30], order)
        self.assertIs(order["config_snapshot"]["legacy"]["payment_review_pending"], True)

    def test_partial_balance_and_gateway_postings_are_separate(self):
        invoice = source_invoice(credit="19.90", total="5.10")
        item = {"uid": 7, "type": "host", "amount": "25.00"}
        account = {"uid": 7, "currency": "CNY", "amount_in": "5.10"}
        result = invoice_amounts(invoice, [item], [account])
        self.assertEqual(result["amount"], Decimal("25.00"))
        self.assertEqual(result["paid_amount"], Decimal("25.00"))
        self.assertEqual(result["balance_applied"], Decimal("19.90"))
        self.assertEqual(result["external_received"], Decimal("5.10"))
        self.assertEqual(result["discount"], Decimal("0.00"))

    def test_legacy_fully_credited_renewal_total_is_not_doubled(self):
        invoice = source_invoice(type="renew", credit="25.00")
        result = invoice_amounts(invoice, [{"uid": 7, "type": "renew", "amount": "25.00"}], [])
        self.assertEqual(result["amount"], Decimal("25.00"))
        self.assertEqual(result["paid_amount"], Decimal("25.00"))
        self.assertEqual(result["reasons"], [])

    def test_no_inferred_paid_and_invalid_owner_is_not_allocated(self):
        invoice = source_invoice()
        self.assertIn("finance_paid_evidence_missing", invoice_amounts(invoice, [], [])["reasons"])
        result = invoice_amounts(invoice, [], [{"uid": 8, "currency": "CNY", "amount_in": "25.00"}])
        self.assertIn("finance_owner_mismatch", result["reasons"])
        self.assertEqual(result["paid_amount"], 0)

    def test_historical_refund_never_loses_original_receipt(self):
        invoice = source_invoice(status="Refunded")
        incoming = {"uid": 7, "currency": "CNY", "amount_in": "25.00"}
        refund = {"uid": 7, "currency": "CNY", "amount_out": "25.00"}
        result = invoice_amounts(invoice, [], [incoming, refund])
        self.assertEqual(result["paid_amount"], Decimal("25.00"))
        self.assertEqual(result["refund_amount"], Decimal("25.00"))

    def test_cancelled_order_and_deleted_service_are_not_reenabled(self):
        invoice = source_invoice()
        order = {"id": 22, "uid": 7, "invoiceid": 10, "status": "Cancelled"}
        host = {"id": 33, "uid": 7, "orderid": 22, "productid": 55, "domainstatus": "Active",
                "delete_time": 1}
        item = {"id": 44, "uid": 7, "invoice_id": 10, "type": "host", "rel_id": 33,
                "amount": "25.00"}
        account = {"id": 55, "uid": 7, "invoice_id": 10, "currency": "CNY",
                   "amount_in": "25.00", "trans_id": "synthetic-55"}
        history = History({"shd_invoices": batch(invoice), "shd_orders": batch(order),
                           "shd_host": batch(host), "shd_invoice_items": batch(item),
                           "shd_accounts": batch(account)})
        mapped = {"status": 4}
        history.adapt("orders", order, mapped)
        self.assertEqual(mapped["status"], 4)
        self.assertIsNone(history.invoices[10]["service_id"])
        entry = next(row for row in history.evidence_rows() if row["source_table"] == "shd_accounts")
        self.assertEqual(entry["payload"]["trans_id"], "synthetic-55")

    def test_missing_host_still_preserves_renewal_identity(self):
        invoice = source_invoice(type="renew")
        item = {"id": 44, "uid": 7, "invoice_id": 10, "type": "renew", "rel_id": 33,
                "amount": "25.00"}
        cycle = {"id": 99, "uid": 7, "relid": 44, "paid": "Y", "status": "Completed", "new_cycle": "monthly"}
        history = History({"shd_invoices": batch(invoice), "shd_invoice_items": batch(item),
                           "shd_renew_cycle": batch(cycle)})
        legacy = history.invoices[10]["config_snapshot"]["legacy"]
        self.assertEqual(legacy["renewals"][0]["cycle_id"], 99)
        self.assertIsNone(legacy["renewals"][0]["service_id"])
        self.assertFalse(legacy["renewal_completed"])


if __name__ == "__main__":
    unittest.main()
