"""迁入账务与软删边界回归。"""
import unittest
from decimal import Decimal

from mofang_history import History, invoice_amounts


def batch(*rows):
    return [(list(row), [tuple(row.values())]) for row in rows]


def source_invoice(**extra):
    return {"id": 10, "uid": 7, "status": "Paid", "type": "product",
            "subtotal": "25.00", "total": "25.00", "credit": "0.00", **extra}


class MofangFinanceTest(unittest.TestCase):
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
