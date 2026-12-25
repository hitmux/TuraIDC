import assert from "node:assert/strict";
import test from "node:test";
import { computed, ref } from "vue";

import { resolveCardPrice } from "@/views/website/products/productPrice";
import { buildProductCostRows } from "@/views/website/products/productCostRows";
import { useWebsiteProductConfigurator } from "@/views/website/products/useWebsiteProductConfigurator";
import {
  acceptClientSession,
  removeClientSession,
} from "@/app/runtime/session";
import {
  getCatalogScope,
  isDirectThirdProduct,
  markDirectThirdProduct,
  peekCatalogChildren,
  peekCatalogTypes,
  resetSharedCatalog,
  setCatalogChildren,
  setCatalogTypes,
  unmarkDirectThirdProduct,
} from "@/views/website/products/sharedCatalogCache";

test("resolveCardPrice: 折后试用价为 0 时不得回退原价", () => {
  const zeroNum = resolveCardPrice({
    primary_price: "20.00",
    primary_cycle: "monthly",
    pricing: { monthly: "20.00" },
    trial: {
      enabled: true,
      days: 6,
      cycle_type: "hour",
      price: "0.50",
      discounted_price: 0,
    },
  });
  assert.equal(zeroNum.trialEnabled, true);
  assert.equal(zeroNum.trialAmount, "0.00");

  const zeroStr = resolveCardPrice({
    primary_price: "20.00",
    primary_cycle: "monthly",
    pricing: { monthly: "20.00" },
    trial: {
      enabled: true,
      days: 3,
      cycle_type: "day",
      price: "1.50",
      discounted_price: "0.00",
    },
  });
  assert.equal(zeroStr.trialAmount, "0.00");

  const fallback = resolveCardPrice({
    primary_price: "20.00",
    primary_cycle: "monthly",
    pricing: { monthly: "20.00" },
    trial: {
      enabled: true,
      days: 3,
      cycle_type: "day",
      price: "1.50",
      discounted_price: "",
    },
  });
  assert.equal(fallback.trialAmount, "1.50");
});

test("buildProductCostRows: 按 field/key 优先匹配、补齐剩余正价项并输出负向折扣与优惠券行", () => {
  const rows = buildProductCostRows({
    product: { id: 10, name: "香港标准型" },
    productDisplayName: "香港标准型",
    baseAmount: "100.00",
    setupFee: "10.00",
    summaryItems: [
      { key: "region", field: "area", formKey: "area#101", label: "区域", value: "香港" },
      { key: "cpu_spec", field: "cpu", formKey: "cpu#201", label: "CPU", value: "4 vCPU" },
      { key: "memory_spec", field: "memory", formKey: "memory#202", label: "内存", value: "8 GiB" },
      { key: "disk#301", field: "disk", formKey: "disk#301", label: "数据盘", value: "50G" },
      { key: "disk#302", field: "disk", formKey: "disk#302", label: "备份盘", value: "20G" },
    ],
    quoteItems: [
      { field: "area", label: "机房节点", amount: "15.00" },
      { field: "cpu", label: "处理器核数", amount: "20.00" },
      { field: "memory", label: "内存容量", amount: "10.00" },
      { field: "disk#301", label: "硬盘", amount: "12.00" },
      { field: "disk#302", label: "硬盘", amount: "8.00" },
      { field: "ipv4_extra", label: "额外 IPv4", amount: "5.00" },
      { field: "zero_opt", label: "免费项", amount: "0.00" },
    ],
    hasAgentDiscount: true,
    discountLabel: "客户折扣（VIP）",
    agentDiscountPercent: "9折",
    agentDiscountAmount: "18.00",
    appliedCoupon: {
      code: "SAVE10",
      name: "满减券",
      discount_amount: "10.00",
    },
  });

  const byKey = new Map(rows.map((row) => [row.key, row]));
  assert.equal(byKey.get("product")?.amount, "110.00");
  assert.equal(byKey.get("region")?.amount, "15.00");
  assert.equal(byKey.get("cpu_spec")?.amount, "20.00");
  assert.equal(byKey.get("memory_spec")?.amount, "10.00");
  assert.equal(byKey.get("disk#301")?.amount, "12.00");
  assert.equal(byKey.get("disk#302")?.amount, "8.00");

  const extraRow = rows.find((row) => row.key.startsWith("quote-extra-ipv4_extra"));
  assert.ok(extraRow, "未覆盖的正价报价项应补入明细表");
  assert.equal(extraRow.amount, "5.00");
  assert.equal(
    rows.some((row) => row.key.startsWith("quote-extra-zero_opt")),
    false,
    "0 元未覆盖项不应冗余补入",
  );

  const agentRow = byKey.get("discount-agent");
  assert.equal(agentRow?.isDiscount, true);
  assert.equal(agentRow?.amount, "18.00");

  const couponRow = byKey.get("discount-coupon");
  assert.equal(couponRow?.isDiscount, true);
  assert.equal(couponRow?.amount, "10.00");

  // 校验所有行代数和等于最终应付（110 + 15 + 20 + 10 + 12 + 8 + 5 - 18 - 10 = 152.00）
  const sum = rows.reduce(
    (acc, row) => acc + (row.isDiscount ? -Number(row.amount) : Number(row.amount)),
    0,
  );
  assert.equal(sum.toFixed(2), "152.00");
});

test("useWebsiteProductConfigurator: 按 semantic field 识别区域/系统与联动依赖，同时按 form_key 提交", () => {
  const detail = ref({
    id: 500,
    pricing_entries: [
      { cycle: "monthly", label: "月付", amount: "10.00", setup_fee: "0.00", total_amount: "10.00" },
    ],
    config_options: [
      {
        id: 101,
        field: "area",
        form_key: "area#101",
        name: "美国区域",
        hidden: 0,
        sort_order: 1,
        option_mode: "select",
        sub: [{ id: 1, option_name: "美国原生", value: "us", hidden: 0 }],
      },
      {
        id: 102,
        field: "area",
        form_key: "area#102",
        name: "香港区域",
        hidden: 0,
        sort_order: 2,
        option_mode: "select",
        sub: [{ id: 2, option_name: "香港BGP", value: "hk", hidden: 0 }],
      },
      {
        id: 201,
        field: "os",
        form_key: "os#201",
        name: "操作系统",
        hidden: 0,
        sort_order: 3,
        option_mode: "select",
        sub: [{ id: 10, version: "Ubuntu^22.04", option_name: "Ubuntu^22.04", value: "ubuntu22", option_name_first: "ubuntu22", hidden: 0 }],
      },
      {
        id: 301,
        field: "cpu",
        form_key: "cpu#301",
        name: "CPU 核数",
        hidden: 0,
        sort_order: 4,
        option_mode: "select",
        sub: [
          { id: 31, option_name: "2核", value: "2c", hidden: 0 },
          { id: 32, option_name: "4核", value: "4c", hidden: 0 },
        ],
      },
      {
        id: 401,
        field: "ddos_guard",
        form_key: "ddos_guard#401",
        name: "高防升级",
        hidden: 0,
        sort_order: 5,
        option_mode: "select",
        depends_on: { field: "area", values: ["hk"] },
        sub: [{ id: 41, option_name: "100G高防", value: "100g", hidden: 0 }],
      },
      {
        id: 402,
        field: "turbo_boost",
        form_key: "turbo_boost#402",
        name: "睿频加速",
        hidden: 0,
        sort_order: 6,
        option_mode: "select",
        depends_on: { field: "cpu", values: ["4c"] },
        sub: [{ id: 42, option_name: "开启", value: "on", hidden: 0 }],
      },
    ],
  });

  const cfg = useWebsiteProductConfigurator(detail);
  const selectedCycle = ref("");
  const quantity = ref(1);
  cfg.initProductDefaults({ selectedCycleRef: selectedCycle, quantityRef: quantity });

  // 两条 area 与 os 均不得泄漏进 allParsedConfigs / otherConfigs
  assert.equal(cfg.regionOptions.value.length, 2);
  assert.equal(Boolean(cfg.osConfig.value), true);
  assert.equal(
    cfg.allParsedConfigs.value.some((item) => item.field === "area" || item.field === "os"),
    false,
  );

  const ddosCfg = cfg.otherConfigs.value.find((item) => item.key === "ddos_guard#401");
  const turboCfg = cfg.otherConfigs.value.find((item) => item.key === "turbo_boost#402");
  assert.ok(ddosCfg);
  assert.ok(turboCfg);

  // 默认选中 area#101 (us) 与 cpu#301 (2c)：两条联动项均未满足，且原因可读
  assert.equal(cfg.isConfigDependencyMet(ddosCfg), false);
  assert.equal(cfg.isConfigDependencyMet(turboCfg), false);
  assert.ok(cfg.configDisabledReason(ddosCfg).includes("hk"));
  assert.ok(cfg.configDisabledReason(turboCfg).includes("CPU 核数"));

  // 切换到 area#102 (hk) 与 cpu#301 (4c)：联动放开，且提交载荷仍按 form_key 提交
  cfg.regionValue.value = "2";
  cfg.configForm["cpu#301"] = "32";

  assert.equal(cfg.isConfigDependencyMet(ddosCfg), true);
  assert.equal(cfg.isConfigDependencyMet(turboCfg), true);

  const payload = cfg.buildConfigPayload();
  assert.equal(payload["area#102"], "hk");
  assert.equal(payload["os#201"], "ubuntu22");
  assert.equal(payload["cpu#301"], "4c");
  assert.equal(payload["ddos_guard#401"], "100g");
  assert.equal(payload["turbo_boost#402"], "on");
});

test("sharedCatalogCache: 身份隔离、空子分组命中缓存且二级直挂商品登记具备响应式隔离", () => {
  resetSharedCatalog();
  removeClientSession();

  assert.equal(getCatalogScope(), "guest");
  setCatalogTypes([{ value: "guest-type" }]);
  assert.equal(peekCatalogTypes()?.[0]?.value, "guest-type");

  // 未缓存返回 null；显式缓存空数组 [] 返回 []（不误判未命中）
  assert.equal(peekCatalogChildren(112), null);
  setCatalogChildren(112, []);
  assert.deepEqual(peekCatalogChildren(112), []);

  // 不同登录账号之间缓存必须严格隔离，不串号
  acceptClientSession({
    authenticated: true,
    csrf_token: "csrf-a",
    user: { id: 1001 },
  });
  const scopeA = getCatalogScope();
  assert.ok(scopeA.startsWith("auth:") && scopeA !== "auth:");
  assert.equal(peekCatalogTypes(), null);
  setCatalogTypes([{ value: "user-1001-type" }]);
  assert.equal(peekCatalogTypes()?.[0]?.value, "user-1001-type");

  acceptClientSession({
    authenticated: true,
    csrf_token: "csrf-b",
    user: { id: 2002 },
  });
  const scopeB = getCatalogScope();
  assert.notEqual(scopeB, scopeA);
  assert.equal(peekCatalogTypes(), null);

  removeClientSession();
  assert.equal(getCatalogScope(), "guest");
  assert.equal(peekCatalogTypes()?.[0]?.value, "guest-type");

  // 按 groupId:thirdId 键隔离并触发 Vue computed 响应式更新
  const isDirect985 = computed(() => isDirectThirdProduct(112, 985));
  const isDirect986 = computed(() => isDirectThirdProduct(112, 986));
  assert.equal(isDirect985.value, false);
  assert.equal(isDirect986.value, false);

  markDirectThirdProduct(112, 985);
  assert.equal(isDirect985.value, true);
  assert.equal(isDirect986.value, false);

  unmarkDirectThirdProduct(112, 985);
  assert.equal(isDirect985.value, false);

  resetSharedCatalog();
});
