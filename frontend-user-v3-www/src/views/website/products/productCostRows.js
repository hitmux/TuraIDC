import { t } from "@/locales";
import {
  normalizeMoneyText,
  OS_KEYS,
  REGION_FIELD_KEYS,
} from "@/utils/websiteProductConfig";

function normalizeFieldToken(value) {
  return String(value ?? "")
    .trim()
    .toLowerCase();
}

function buildItemFieldCandidates(item) {
  const exact = new Set();
  const base = new Set();
  const add = (value, target) => {
    const token = normalizeFieldToken(value);
    if (token) {
      target.add(token);
      const stripped = token.split("#")[0].trim();
      if (stripped) {
        base.add(stripped);
      }
    }
  };

  add(item?.formKey, exact);
  add(item?.key, exact);
  add(item?.field, base);

  const keyToken = normalizeFieldToken(item?.key);
  if (keyToken === "cpu_spec") {
    add("cpu", base);
    add("core", base);
  } else if (keyToken === "memory_spec") {
    add("memory", base);
    add("ram", base);
  } else if (keyToken === "region") {
    REGION_FIELD_KEYS.forEach((fieldKey) => add(fieldKey, base));
  } else if (keyToken === "os") {
    OS_KEYS.forEach((fieldKey) => add(fieldKey, base));
  }

  return { exact, base };
}

function findMatchingQuoteIndex(summaryItem, quoteItems, consumedIndices) {
  const { exact, base } = buildItemFieldCandidates(summaryItem);

  // 1. 优先按精确 form_key / key 匹配（含 #id 后缀，避免重复 field 串行）
  for (let index = 0; index < quoteItems.length; index += 1) {
    if (consumedIndices.has(index)) continue;
    const quoteField = normalizeFieldToken(
      quoteItems[index]?.field || quoteItems[index]?.key,
    );
    if (quoteField && exact.has(quoteField)) {
      return index;
    }
  }

  // 2. 次优按语义 field（含 cpu_spec/memory_spec/region/os 别名与去 #id 基键）匹配
  for (let index = 0; index < quoteItems.length; index += 1) {
    if (consumedIndices.has(index)) continue;
    const quoteField = normalizeFieldToken(
      quoteItems[index]?.field || quoteItems[index]?.key,
    );
    if (!quoteField) continue;
    const quoteBase = quoteField.split("#")[0].trim();
    if (base.has(quoteField) || (quoteBase && base.has(quoteBase))) {
      return index;
    }
  }

  // 3. 最后才回退按 label 文本匹配（兼容历史或上游缺失 field 的报价项）
  const summaryLabel = String(summaryItem?.label ?? "").trim();
  if (!summaryLabel) {
    return -1;
  }

  for (let index = 0; index < quoteItems.length; index += 1) {
    if (consumedIndices.has(index)) continue;
    const quoteLabel = String(quoteItems[index]?.label ?? "").trim();
    if (quoteLabel && quoteLabel === summaryLabel) {
      return index;
    }
  }

  return -1;
}

/**
 * 构建费用明细行（商品基础价+初装费 + 选配项加价 + 未覆盖正价加价项 + 折扣/优惠券负向行），
 * 保证列表式移动端抽屉与卡片式配置页抽屉口径完全一致，且各行之和等于应付总价。
 */
export function buildProductCostRows({
  product,
  productDisplayName = "",
  baseAmount = "0.00",
  setupFee = "0.00",
  summaryItems = [],
  quoteItems = [],
  hasAgentDiscount = false,
  discountLabel = "",
  agentDiscountPercent = "",
  agentDiscountAmount = "0.00",
  appliedCoupon = null,
} = {}) {
  const rows = [];
  const productBaseAmount = Number(baseAmount || 0) + Number(setupFee || 0);

  if (product) {
    rows.push({
      key: "product",
      // 首行是商品本身：列头已经写了「配置名称」，这里再写一次「配置名称」等于重名
      label: t("layout.nav.products"),
      detail: productDisplayName,
      amount: normalizeMoneyText(productBaseAmount),
    });
  }

  const normalizedQuoteItems = Array.isArray(quoteItems) ? quoteItems : [];
  const normalizedSummaryItems = Array.isArray(summaryItems)
    ? summaryItems
    : [];
  const consumedIndices = new Set();

  normalizedSummaryItems.forEach((item) => {
    const matchedIndex = findMatchingQuoteIndex(
      item,
      normalizedQuoteItems,
      consumedIndices,
    );
    if (matchedIndex >= 0) {
      consumedIndices.add(matchedIndex);
    }
    const matchedQuote =
      matchedIndex >= 0 ? normalizedQuoteItems[matchedIndex] : null;
    rows.push({
      key: item.key,
      label: item.label,
      detail: item.value,
      amount: normalizeMoneyText(matchedQuote?.amount || 0),
    });
  });

  // 未被 summaryItems 覆盖的正价报价项一并补齐，避免明细漏项导致行之和小于总价
  normalizedQuoteItems.forEach((quoteItem, index) => {
    if (consumedIndices.has(index)) return;
    if (Number(quoteItem?.amount || 0) <= 0) return;

    const fieldKey = String(quoteItem?.field || quoteItem?.key || index).trim();
    rows.push({
      key: `quote-extra-${fieldKey}-${index}`,
      label: String(quoteItem?.label || fieldKey || "").trim(),
      detail: String(quoteItem?.value || "-").trim() || "-",
      amount: normalizeMoneyText(quoteItem?.amount || 0),
    });
  });

  // 折扣行（代理/客户折扣）
  if (hasAgentDiscount && Number(agentDiscountAmount || 0) > 0) {
    rows.push({
      key: "discount-agent",
      label: discountLabel || t("product.list.agentDiscountPlain"),
      detail: String(agentDiscountPercent || "-").trim() || "-",
      amount: normalizeMoneyText(agentDiscountAmount),
      isDiscount: true,
    });
  }

  // 优惠券行
  if (appliedCoupon && Number(appliedCoupon.discount_amount || 0) > 0) {
    rows.push({
      key: "discount-coupon",
      label: t("product.detail.coupon"),
      detail:
        String(
          appliedCoupon.code ||
            appliedCoupon.name ||
            appliedCoupon.discount_label ||
            "-",
        ).trim() || "-",
      amount: normalizeMoneyText(appliedCoupon.discount_amount),
      isDiscount: true,
    });
  }

  return rows;
}
