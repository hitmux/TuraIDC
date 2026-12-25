/**
 * 商品价格展示口径（列表式表格与卡片式卡片共用）。
 *
 * 单独成文件而不是各自写一份：两种展示形态并存在同一页，价格文案一旦分叉，
 * 运营切形态时会看到「表格 ¥88.00/月、卡片 ¥88元/月」这种对不上的情况。
 */

import { t } from "@/locales";

export function formatMoneyText(value) {
  const amount = Number(value || 0);
  return amount.toFixed(2);
}

/**
 * 商品列表价格拆成「金额 + 周期」两段：卡片式要把金额放大、周期做小字，
 * 列表式仍用拼好的整串。两处同源，避免金额口径分叉。
 */
export function formatProductListPriceParts(product) {
  const payType = String(product?.pay_type || "")
    .trim()
    .toLowerCase();
  const pricingEntries = Array.isArray(product?.pricing_entries)
    ? product.pricing_entries
    : [];

  // 免费领取：返回明确免费展示结构，避免落入「价格面议」
  const freeEntry = pricingEntries.find((item) => item?.cycle === "free");
  if (payType === "free" || freeEntry || product?.primary_cycle === "free") {
    return {
      amount: "0.00",
      cycle: t("product.price.freeLabel"),
      isFree: true,
    };
  }

  const pricing =
    product?.pricing && typeof product.pricing === "object"
      ? product.pricing
      : {};

  // 一次性买断：优先取 pricing_entries 的 one_time，其次 pricing.one_time 或 primary_price
  const oneTimeEntry = pricingEntries.find(
    (item) => item?.cycle === "one_time",
  );
  if (
    payType === "onetime" ||
    oneTimeEntry ||
    product?.primary_cycle === "one_time"
  ) {
    const rawAmount =
      oneTimeEntry?.amount ??
      pricing.one_time ??
      (product?.primary_cycle === "one_time" ? product?.primary_price : "");
    if (rawAmount !== "" && rawAmount !== null && rawAmount !== undefined) {
      const amount = Number(rawAmount);
      if (Number.isFinite(amount) && amount >= 0) {
        return {
          amount: formatMoneyText(amount),
          cycle: t("product.price.cycleOneTime"),
          isOneTime: true,
        };
      }
    }
  }

  const monthlyEntry = pricingEntries.find(
    (item) => item?.cycle === "monthly" && Number(item?.amount || 0) > 0,
  );
  const fallbackEntry =
    monthlyEntry ||
    pricingEntries.find((item) => Number(item?.amount || 0) > 0);

  if (fallbackEntry) {
    return {
      amount: formatMoneyText(fallbackEntry.amount),
      cycle: fallbackEntry.label || t("product.price.cycleMonthly"),
    };
  }

  const monthlyAmount = Number(pricing.monthly || 0);
  if (monthlyAmount > 0) {
    return {
      amount: formatMoneyText(monthlyAmount),
      cycle: t("product.price.cycleMonthly"),
    };
  }

  if (Number(product?.primary_price || 0) > 0) {
    return {
      amount: formatMoneyText(product.primary_price),
      cycle:
        product.primary_cycle === "monthly"
          ? t("product.price.cycleMonthly")
          : t("product.price.cycleFrom"),
    };
  }

  return null;
}

export function formatProductListPrice(product) {
  const parts = formatProductListPriceParts(product);
  if (!parts) {
    return "";
  }

  return parts.isFree ? parts.cycle : `¥${parts.amount}/${parts.cycle}`;
}

/**
 * 卡片式要的最小价格字段集合。列表式表格另有一套列渲染，不共用这里。
 */
export function resolveCardPrice(product) {
  const parts = formatProductListPriceParts(product);
  const agentPrice = Number(product?.agent_primary_price || 0);

  // 试用：后端已经给了 trial 块，卡片在这里一次性取出「试用价 + 天数」，
  // 不在模板里拼字符串（列表式与卡片式共用同一个口径）
  const trialEnabled = Boolean(product?.trial?.enabled);
  const trialDays = Number(product?.trial?.days || 0);
  // 时长单位：魔方按小时卖试用（如「6 小时 ¥0.50」），写死「天」会让客户
  // 以为能试用 6 天。单位由后端 trial.cycle_type 下发。
  const trialIsHour =
    String(product?.trial?.cycle_type || "").toLowerCase() === "hour";

  // 折后试用价：与主周期同一套用户层级折扣。优先用后端下发的
  // discounted_price（与配置页 quote 口径一致）；不能用 ||，否则折后 0 元
  // （免费试用）会错误回落到原价。旧缓存/旧响应缺失时才回落原价。
  const rawDiscountedTrialPrice = product?.trial?.discounted_price;
  const effectiveTrialPrice =
    rawDiscountedTrialPrice !== null &&
    rawDiscountedTrialPrice !== undefined &&
    rawDiscountedTrialPrice !== ""
      ? rawDiscountedTrialPrice
      : product?.trial?.price;

  return {
    hasAgentPrice: Boolean(product?.has_agent_discount) && agentPrice > 0,
    agentPrice,
    agentAmount: formatMoneyText(product?.agent_primary_price),
    agentOriginal: formatMoneyText(product?.primary_price),
    agentPercent: String(product?.agent_discount_percent || ""),
    isFree: Boolean(parts?.isFree),
    isOneTime: Boolean(parts?.isOneTime),
    listAmount: parts?.amount || "",
    listCycle: parts?.cycle || "",
    listPrice: parts
      ? parts.isFree
        ? parts.cycle
        : `¥${parts.amount}/${parts.cycle}`
      : "",
    trialEnabled: trialEnabled && trialDays > 0,
    trialDays,
    trialAmount: formatMoneyText(effectiveTrialPrice),
    trialText: trialIsHour
      ? t("product.price.trialBadgeHour", { days: trialDays })
      : t("product.price.trialBadgeDay", { days: trialDays }),
  };
}
