"""旧站账务证据和关系的统一解释。这里不会触发收款或履约。"""
import re
from collections import Counter, defaultdict
from decimal import Decimal, ROUND_HALF_UP


ZERO = Decimal("0.00")
CENT = Decimal("0.01")
INVOICE_STATUSES = {"Unpaid": 0, "Paid": 1, "Cancelled": 2, "Overdue": 3, "Refunded": 5}
DISCOUNT_LINES = {"discount", "promo", "promotion"}
ARCHIVE_FIELDS = {
    "shd_accounts": "uid invoice_id gateway currency trans_id amount_in amount_out fees refund refund_credit "
                    "pay_time create_time update_time delete_time",
    "shd_invoice_items": "uid invoice_id type rel_id amount taxed due_time create_time update_time delete_time",
    "shd_renew_cycle": "uid relid paid type status duration new_cycle new_recurring_amount recurringchange "
                       "expire_time create_time update_time delete_time",
    "shd_zpay_intent": "status expected_type expected_amount invoice_id merchant_id out_trade_no platform_trade_no "
                      "create_time update_time paid_time",
    "shd_invoices": "uid type status total subtotal credit tax tax2 payment payment_status due_time paid_time "
                    "create_time update_time delete_time",
    "shd_orders": "uid invoiceid status amount pay_time create_time update_time delete_time",
    "shd_host": "uid orderid productid domainstatus dcimid billingcycle amount nextduedate initiative_renew "
                "create_time update_time delete_time",
    "shd_promo_code": "type value is_discount recurfor recurring lifelong one_time only_new_client only_old_client "
                     "once_per_client start_time expiration_time max_times used",
    "shd_ticket": "uid dptid host_id admin_id status priority create_time update_time last_reply_time",
    "shd_ticket_reply": "uid tid admin_id create_time",
    "shd_certifi_person": "auth_user_id status create_time update_time",
    "shd_certifi_company": "auth_user_id status create_time update_time",
}
for table, fields in ARCHIVE_FIELDS.items():
    ARCHIVE_FIELDS[table] = fields.split()


def money(value):
    amount = Decimal(str(value)) if value not in (None, "") else ZERO
    if not amount.is_finite():
        raise ValueError("源站金额无效")
    return amount.quantize(CENT, rounding=ROUND_HALF_UP)


def active(row):
    return not int(row.get("delete_time") or 0)


def zpay_invoice_id(row):
    original = str(row.get("out_trade_no") or "")
    if not re.fullmatch(r"[0-9]{1,32}", original):
        return None
    value = int(original)
    return value if 0 < value <= 2**64 - 1 else None


def receipt_trade(row, field):
    return str(row.get(field) or "")


def invoice_amounts(invoice, items, accounts):
    """重建应收和已入账，区分抵扣、外收、折扣、费用与退款。"""
    gross = money(invoice.get("subtotal"))
    total = money(invoice.get("total"))
    credit = money(invoice.get("credit"))
    status = invoice.get("status")
    owner = int(invoice.get("uid") or 0)
    items = [row for row in items if active(row)]
    accounts = [row for row in accounts if active(row)]
    reasons = []
    if any(int(row.get("uid") or 0) != owner for row in [*items, *accounts]):
        reasons.append("finance_owner_mismatch")
    if any(str(row.get("currency") or "").upper() != "CNY" for row in accounts):
        reasons.append("finance_currency_unverified")
    if any(money(row.get(key)) < ZERO for row in accounts for key in ("amount_in", "amount_out", "fees")):
        reasons.append("finance_ledger_amount_invalid")
    incoming = sum((money(row.get("amount_in")) for row in accounts), ZERO)
    outgoing = sum((money(row.get("amount_out")) for row in accounts), ZERO)
    fees = sum((money(row.get("fees")) for row in accounts), ZERO)
    line_total = sum((money(row.get("amount")) for row in items), ZERO)
    discount = -sum((min(money(row.get("amount")), ZERO) for row in items
                     if row.get("type") in DISCOUNT_LINES), ZERO)
    tax = money(invoice.get("tax")) + money(invoice.get("tax2"))
    # 旧站通常将 credit 从 total 扣除。部分全额余额续费仍保留抵扣前的 total。
    candidates = {value for value in (gross, total + credit) if value >= ZERO}
    amt = max(gross, total, ZERO)
    if items and line_total + tax in candidates:
        amt = line_total + tax
    elif gross >= ZERO and total + credit == gross:
        amt = gross
    elif status in ("Paid", "Refunded") and incoming + credit in candidates and incoming + credit >= ZERO:
        amt = incoming + credit
    else:
        reasons.append("finance_receivable_unverified")
    if items and line_total + tax != amt:
        reasons.append("finance_line_total_mismatch")
    if credit < ZERO or credit > amt or incoming + credit > amt or outgoing > incoming + credit:
        reasons.append("finance_amount_out_of_range")
    if status not in INVOICE_STATUSES:
        reasons.append("finance_status_unverified")
    if status in ("Paid", "Refunded") and incoming + credit != amt:
        reasons.append("finance_paid_evidence_missing")
    if status in ("Unpaid", "Overdue") and (
        invoice.get("payment_status") == "Paid" or int(invoice.get("paid_time") or 0)
        or (amt > ZERO and incoming + credit >= amt)
    ):
        reasons.append("finance_unpaid_state_conflict")
    if status == "Cancelled" and (incoming or outgoing or credit):
        reasons.append("finance_cancelled_with_transactions")
    if status == "Refunded" and (not outgoing or outgoing != incoming + credit):
        reasons.append("finance_refund_evidence_missing")
    if status not in ("Paid", "Refunded") and outgoing:
        reasons.append("finance_refund_state_conflict")
    paid = ZERO if reasons else incoming + credit
    target_status = INVOICE_STATUSES.get(status, 0)
    if status == "Paid" and outgoing > ZERO and not reasons:
        target_status = 5 if outgoing == paid else 6
    refund = outgoing if target_status in (5, 6) and not reasons else None
    return {"amount": amt, "paid_amount": paid, "discount": discount, "status": target_status,
            "refund_amount": refund, "balance_applied": credit, "external_received": incoming,
            "external_refunded": outgoing, "fees": fees, "reasons": reasons}


class History:
    def __init__(self, batches):
        tables = ("shd_clients", "shd_products", *ARCHIVE_FIELDS)
        self.rows = {}
        for table in tables:
            rows = {}
            for columns, source in batches.get(table, ()):
                for values in source:
                    row = dict(zip(columns, values))
                    key = int(row["id"])
                    if key in rows:
                        raise ValueError(f"重复源主键 {table}:{key}")
                    rows[key] = row
            self.rows[table] = rows
        self.items = self.index("shd_invoice_items", "invoice_id")
        self.accounts = self.index("shd_accounts", "invoice_id")
        self.renewals = self.index("shd_renew_cycle", "relid")
        self.services = self.index("shd_host", "orderid")
        self.orders = self.index("shd_orders", "invoiceid")
        self.zpay_intents, self.zpay_paid_invoices = self.reconcile_zpay()
        self.invoices = {}
        for key, row in self.rows["shd_invoices"].items():
            self.invoices[key] = self.invoice(key, row)

    def reconcile_zpay(self):
        intents = self.rows["shd_zpay_intent"]
        invoice_ids = {key: zpay_invoice_id(intent) for key, intent in intents.items()}
        invoice_counts = Counter(invoice_ids.values())
        trades = Counter(receipt_trade(intent, "platform_trade_no").strip().casefold() for intent in intents.values())
        receipt_counts = Counter(
            receipt_trade(row, "trans_id").strip().casefold()
            for row in self.rows["shd_accounts"].values()
            if active(row) and row.get("gateway") == "Zpay" and money(row.get("amount_in")) > ZERO
        )
        dispositions = {}
        paid_invoices = {}
        for key, intent in intents.items():
            invoice_id = invoice_ids[key]
            row = self.rows["shd_invoices"].get(invoice_id)
            trade = receipt_trade(intent, "platform_trade_no")
            disposition = {"state": "needs_reconciliation", "invoice_id": invoice_id}
            dispositions[key] = disposition
            supplied_invoice_id = intent.get("invoice_id")
            if (
                invoice_id is None or invoice_counts[invoice_id] != 1
                or (supplied_invoice_id not in (None, "", 0, "0") and str(supplied_invoice_id) != str(invoice_id))
                or not re.fullmatch(r"[A-Za-z0-9]{1,64}", str(intent.get("merchant_id") or ""))
                or intent.get("expected_type") not in ("alipay", "wxpay")
                or money(intent.get("expected_amount")) <= ZERO
            ):
                continue
            if intent.get("status") == "initiated" and not trade and not int(intent.get("paid_time") or 0):
                if row is None:
                    disposition["state"] = "initiated_invoice_missing"
                elif active(row) and money(intent.get("expected_amount")) == money(row.get("total")) and (
                    not int(row.get("paid_time") or 0) and row.get("payment_status") != "Paid"
                    and not self.accounts[invoice_id]
                    and row.get("status") in ("Unpaid", "Cancelled")
                ):
                    disposition["state"] = "initiated_invoice_" + row["status"].lower()
                continue
            if (
                intent.get("status") != "paid" or not re.fullmatch(r"[A-Za-z0-9_-]{1,64}", trade)
                or trades[trade.casefold()] != 1
                or receipt_counts[trade.casefold()] != 1 or not int(intent.get("paid_time") or 0)
                or row is None or not active(row) or row.get("status") != "Paid" or row.get("payment") != "Zpay"
            ):
                continue
            ledger = self.accounts[invoice_id]
            if len(ledger) != 1:
                continue
            receipt = ledger[0]
            if (
                receipt.get("gateway") != "Zpay" or receipt.get("currency") != "CNY"
                or not self.owned(ledger, int(row.get("uid") or 0))
                or receipt_trade(receipt, "trans_id") != trade
                or money(receipt.get("amount_out")) != ZERO or int(receipt.get("refund") or 0)
                or int(receipt.get("refund_credit") or 0)
                or money(receipt.get("amount_in")) != money(intent.get("expected_amount"))
                or money(row.get("total")) != money(intent.get("expected_amount"))
                or invoice_amounts(row, self.items[invoice_id], ledger)["reasons"]
            ):
                continue
            disposition.update(state="confirmed_paid", account_id=int(receipt["id"]))
            paid_invoices[invoice_id] = key
        return dispositions, paid_invoices

    def index(self, table, field):
        by_key = defaultdict(list)
        for row in self.rows[table].values():
            key = int(row.get(field) or 0)
            if key and active(row):
                by_key[key].append(row)
        return by_key

    @staticmethod
    def owned(rows, owner):
        return [row for row in rows if int(row.get("uid") or 0) == owner]

    def invoice(self, key, row):
        result = invoice_amounts(row, self.items[key], self.accounts[key])
        owner = int(row.get("uid") or 0)
        order_refs = self.orders[key]
        order_id = int(order_refs[0]["id"]) if len(order_refs) == 1 and self.owned(order_refs, owner) else None
        reasons = list(result["reasons"])
        if not active(row):
            reasons.append("historical_invoice_deleted")
        if order_refs and order_id is None:
            reasons.append("order_invoice_identity_unverified")
        rows = self.owned(self.items[key], owner)
        links = [line for line in rows if line.get("type") in ("host", "renew")]
        service = None
        cycle = None
        renew_details = []
        for line in links:
            source_service = self.rows["shd_host"].get(int(line.get("rel_id") or 0))
            if not source_service or not active(source_service) or not self.owned([source_service], owner):
                reasons.append("invoice_service_identity_unverified")
                source_service = None
            elif len(links) == 1:
                service = source_service
            if line["type"] != "renew":
                continue
            records = self.renewals[int(line["id"])]
            if len(records) != 1 or not self.owned(records, owner):
                reasons.append("renewal_cycle_identity_unverified")
                continue
            renewal = records[0]
            renew_details.append({"line_id": line["id"], "source_service_id": line.get("rel_id"),
                                  "service_id": source_service["id"] if source_service else None,
                                  "cycle_id": renewal["id"], "cycle": renewal.get("new_cycle"),
                                  "paid": renewal.get("paid"), "status": renewal.get("status")})
            if len(links) == 1:
                cycle = renewal.get("new_cycle") or None
            if row["status"] == "Paid" and (renewal.get("paid"), renewal.get("status")) != ("Y", "Completed"):
                reasons.append("paid_renewal_needs_recovery")
            if row["status"] in ("Unpaid", "Overdue") and (
                not source_service or source_service.get("domainstatus") != "Active"
            ):
                reasons.append("renewal_service_not_active")
        verified_zpay = self.zpay_paid_invoices.get(key)
        # 取消账单不代表原支付已终结。
        if row["status"] in ("Unpaid", "Overdue", "Cancelled") and (
            row.get("payment") or row.get("payment_status") or int(row.get("paid_time") or 0)
            or result["paid_amount"]
        ):
            reasons.append("legacy_payment_attempt_unverified")
        if row["status"] in ("Unpaid", "Overdue"):
            reasons.append("legacy_invoice_action_unverified")
        elif row["status"] in ("Paid", "Refunded") and result["external_received"] and verified_zpay is None:
            reasons.append("legacy_external_transaction_identity_unverified")
        payment_state = "needs_reconciliation" if reasons else "verified"
        if payment_state == "verified" and verified_zpay is not None:
            # 已核对历史入账。仍由原网关负责后续资金操作，不能将旧流水变成目标可退支付。
            payment_state = "legacy_posted"
        return {
            **{name: result[name] for name in ("amount", "discount", "paid_amount", "status", "refund_amount")},
            "order_id": order_id,
            "service_id": service["id"] if service else None,
            "product_id": service["productid"] if service and service["productid"] in self.rows["shd_products"] else None,
            "billing_cycle": cycle or (service.get("billingcycle") if service and row.get("type") != "renew" else None),
            "config_snapshot": {
                "migration_payment_state": payment_state,
                "stock_reserved": 0,
                "legacy": {"source_status": row["status"], "reasons": sorted(set(reasons)),
                           "renewal_completed": (
                               row.get("type") == "renew" and row["status"] == "Paid" and
                               active(row) and service is not None and not result["reasons"] and
                               len(renew_details) == 1 and (renew_details[0]["paid"],
                                   renew_details[0]["status"]) == ("Y", "Completed")
                           ),
                           "renewals": renew_details,
                           **({"zpay_intent_id": verified_zpay} if verified_zpay is not None else {})},
            },
        }

    def adapt(self, target, row, mapped):
        if target not in {"invoices", "orders", "services", "tickets"}:
            return
        key = int(row["id"])
        owner = int(row.get("uid") or 0)
        if target == "invoices":
            prior_paid = mapped.get("paid_amount")
            prior_refund = mapped.get("refund_amount")
            prior_method = mapped.get("refund_method")
            invoice_data = self.invoices[key]
            mapped.update(invoice_data)
            if row.get("status") == "Refunded":
                # 源表已明确记录退款元数据时，避免对账缺失分支把已核实的源退款字段抹成 None/0。
                if invoice_data["refund_amount"] is None and prior_refund is not None:
                    prior_refund_amount = money(prior_refund)
                    if prior_refund_amount > ZERO:
                        mapped["refund_amount"] = prior_refund_amount
                if invoice_data["paid_amount"] == ZERO and prior_paid is not None:
                    prior_paid_amount = money(prior_paid)
                    if prior_paid_amount > ZERO:
                        mapped["paid_amount"] = prior_paid_amount
            if mapped.get("status") in (5, 6) and mapped.get("refund_amount"):
                if prior_method is not None and str(prior_method).strip():
                    mapped["refund_method"] = str(prior_method).strip()[:32]
                elif not mapped.get("refund_method"):
                    mapped["refund_method"] = "legacy"
            if not mapped.get("paid_amount") and row["status"] not in ("Paid", "Refunded"):
                mapped["paid_at"] = None
        elif target == "orders":
            invoice = int(row.get("invoiceid") or 0)
            linked = self.invoices.get(invoice)
            service_rows = self.owned(self.services[key], owner)
            service = service_rows[0] if len(service_rows) == 1 else None
            mapped["config_snapshot"] = {
                "stock_reserved": 0,
                "legacy": {"source_status": row["status"], "invoice_id": invoice or None},
            }
            if service:
                mapped["service_id"] = service["id"]
                mapped["billing_cycle"] = service.get("billingcycle")
                product = int(service["productid"])
                if product in self.rows["shd_products"]:
                    mapped["product_id"] = product
            if row["status"] in ("Cancelled", "Fraud", "Terminated") or not active(row):
                return
            if not linked or linked["order_id"] != key:
                mapped["status"] = 0
                mapped["config_snapshot"]["legacy"]["reasons"] = ["order_invoice_identity_unverified"]
                mapped["config_snapshot"]["legacy"]["payment_review_pending"] = True
                return
            if "historical_invoice_deleted" in linked["config_snapshot"]["legacy"]["reasons"]:
                mapped["status"] = 0
                mapped["config_snapshot"]["legacy"]["reasons"] = ["historical_invoice_deleted"]
                mapped["config_snapshot"]["legacy"]["payment_review_pending"] = True
                return
            mapped["paid_amount"] = linked["paid_amount"]
            if linked["status"] == 1 and linked["paid_amount"] == linked["amount"]:
                if service and service.get("domainstatus") in ("Active", "Deleted", "Suspended", "Cancelled", "Completed"):
                    mapped["status"] = 3
                else:
                    mapped["status"] = 1
            elif linked["status"] == 5:
                mapped["status"] = 5
            elif linked["status"] in (0, 3):
                mapped["status"] = 0
            elif linked["status"] == 1:
                mapped["status"] = 0
                mapped["config_snapshot"]["legacy"]["reasons"] = ["finance_paid_evidence_missing"]
                mapped["config_snapshot"]["legacy"]["payment_review_pending"] = True
        elif target == "services":
            order = int(row.get("orderid") or 0)
            source_order = self.rows["shd_orders"].get(order)
            if not source_order or not active(source_order) or int(source_order.get("uid") or 0) != owner:
                mapped["order_id"] = None
            else:
                invoice = int(source_order.get("invoiceid") or 0)
                if self.invoices.get(invoice, {}).get("order_id") == order:
                    linked = self.rows["shd_invoices"][invoice]
                    if active(linked):
                        mapped["invoice_id"] = invoice
            # 保留原自动续费意向，等服务过期、计价和上游身份核验后再启用。
            mapped["auto_renew"] = 0
            mapped["provision_data"] = {"legacy": {"lifecycle_review_pending": True}}
        elif target == "tickets":
            service = self.rows["shd_host"].get(int(row.get("host_id") or 0))
            if not service or not active(service) or not self.owned([service], owner):
                mapped["service_id"] = None

    def evidence_rows(self):
        for table, fields in ARCHIVE_FIELDS.items():
            for key, row in self.rows[table].items():
                invoice_id = (key if table == "shd_invoices"
                              else int(row.get("invoice_id") or row.get("invoiceid") or 0))
                if table == "shd_renew_cycle":
                    item = self.rows["shd_invoice_items"].get(int(row.get("relid") or 0), {})
                    invoice_id = int(item.get("invoice_id") or 0)
                if table == "shd_host":
                    order = self.rows["shd_orders"].get(int(row.get("orderid") or 0), {})
                    invoice_id = int(order.get("invoiceid") or 0)
                payload = {name: row[name] for name in fields if name in row}
                if table == "shd_zpay_intent":
                    reconciliation = self.zpay_intents[key]
                    invoice_id = reconciliation["invoice_id"]
                    payload["reconciliation"] = reconciliation
                yield {"source_table": table, "source_id": key, "legacy_invoice_id": invoice_id or None,
                       "legacy_user_id": int(row.get("uid") or 0) or None,
                       "payload": payload}

    def invoice_items(self):
        for key, rows in self.items.items():
            invoice = self.rows["shd_invoices"].get(key)
            if invoice is None:
                continue
            for line in self.owned(rows, int(invoice["uid"])):
                typ = str(line.get("type") or "normal")
                amount = money(line.get("amount"))
                yield {
                    "invoice_id": key, "item_name": str(line.get("description") or f"旧站账单明细 #{line['id']}")[:200],
                    "item_type": "discount" if typ in DISCOUNT_LINES else typ[:30],
                    "quantity": 1, "unit_price": amount, "discount_amount": ZERO,
                    "line_amount": amount,
                    "meta_json": {"legacy_source_id": line["id"], "legacy_type": typ,
                                  "legacy_service_reference": line.get("rel_id")},
                }
