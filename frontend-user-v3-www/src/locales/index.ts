import elementZhCn from "element-plus/es/locale/lang/zh-cn";
import { computed, shallowRef } from "vue";
import type { I18nOptions } from "vue-i18n";
import { createI18n } from "vue-i18n";
import {
  DEFAULT_LOCALE,
  SUPPORTED_LOCALES,
  applyDocumentLang,
  isSupportedLocale,
  localeStorageKey,
  resolveInitialLocale,
} from "@turaidc/shared/locale";
import type { SupportedLocale } from "@turaidc/shared/locale";

import zhCnMessages from "./lang/zh_CN.json";

// 存储 key 与另两端统一到 turaidc-locale 前缀，并按应用区分
// （管理端 / 控制台同域部署时共用 key 会互相覆盖语言偏好）。
export const localeConfigKey = localeStorageKey("www");

// 支持四语言：简体中文 / 繁體中文（台灣）/ 繁體中文（香港）/ English。
// 语言名称用自身语言显示，不做翻译。
export const supportedLocales = SUPPORTED_LOCALES;
export type { SupportedLocale };

const LOCALE_LABELS: Record<SupportedLocale, string> = {
  zh_CN: "简体中文",
  zh_TW: "繁體中文（台灣）",
  zh_HK: "繁體中文（香港）",
  en_US: "English",
};

// 默认仅静态引入简体中文，其余 Element Plus 语言包按需动态 import。
const elementLocaleLoaders: Record<SupportedLocale, () => Promise<unknown>> = {
  zh_CN: async () => elementZhCn,
  zh_TW: () => import("element-plus/es/locale/lang/zh-tw").then((m) => m.default),
  zh_HK: () => import("element-plus/es/locale/lang/zh-hk").then((m) => m.default),
  en_US: () => import("element-plus/es/locale/lang/en").then((m) => m.default),
};

const langModules = import.meta.glob<{ default: Record<string, unknown> }>(
  "./lang/*.json",
);

const langCode: SupportedLocale[] = [];
interface LanguageOption {
  content: string;
  value: SupportedLocale;
}

const langList: LanguageOption[] = [];

Object.keys(langModules).forEach((file) => {
  const code = file.match(/\.\/lang\/([^.]+)\.json$/)?.[1] as SupportedLocale | undefined;
  if (!code || !supportedLocales.includes(code)) return;
  langCode.push(code);
  langList.push({ content: LOCALE_LABELS[code] || code, value: code });
});

export { langCode };

const loadedLocales = new Set<SupportedLocale>(["zh_CN"]);
const loadingPromises = new Map<SupportedLocale, Promise<void>>();
const loadedComponentLocales: Partial<Record<SupportedLocale, unknown>> = {
  zh_CN: elementZhCn,
};

export const componentsLocale = shallowRef<unknown>(elementZhCn);

const messages: I18nOptions["messages"] = {
  zh_CN: { ...(zhCnMessages as Record<string, unknown>), componentsLocale: elementZhCn },
};

// 首屏语言：显式选择 > 浏览器偏好 > 默认简体中文。
// 此前完全不看浏览器偏好，海外访客首屏一律是中文。
// shared/locale 内部已处理 SSR（无 window 时回落默认）与隐私模式的存储异常，
// 归一化规则与后端 SetLocale 中间件一致。
function getInitialLocale(): SupportedLocale {
  return resolveInitialLocale({ storageKey: localeConfigKey });
}

export const initialLocale = getInitialLocale();

// 与另两端对齐：首帧就把 <html lang> 设成实际语言。
// 原先只有 useLocale() 被调用时才设置，挂在布局里的组件晚于首帧执行。
applyDocumentLang(initialLocale);

export const i18n = createI18n({
  legacy: false,
  locale: initialLocale,
  fallbackLocale: "zh_CN",
  messages,
  globalInjection: true,
});

export async function loadLocaleMessages(target: SupportedLocale): Promise<void> {
  if (loadedLocales.has(target)) {
    return;
  }

  const inFlight = loadingPromises.get(target);
  if (inFlight) {
    return inFlight;
  }

  const loader = langModules[`./lang/${target}.json`];
  const uiLoader = elementLocaleLoaders[target];
  if (!loader || !uiLoader) {
    return;
  }

  const task = Promise.all([loader(), uiLoader()])
    .then(([msgModule, uiLocale]) => {
      loadedComponentLocales[target] = uiLocale;
      i18n.global.setLocaleMessage(target, {
        ...msgModule.default,
        componentsLocale: uiLocale,
      });
      loadedLocales.add(target);
      if (i18n.global.locale.value === target) {
        componentsLocale.value = uiLocale;
      }
    })
    .finally(() => {
      loadingPromises.delete(target);
    });

  loadingPromises.set(target, task);
  return task;
}

let localeSwitchSeq = 0;

export async function setLocale(lang: string): Promise<SupportedLocale> {
  const validLang: SupportedLocale = isSupportedLocale(lang) ? lang : DEFAULT_LOCALE;
  const seq = ++localeSwitchSeq;
  await loadLocaleMessages(validLang);
  if (seq !== localeSwitchSeq) {
    return i18n.global.locale.value as SupportedLocale;
  }
  i18n.global.locale.value = validLang;
  componentsLocale.value = loadedComponentLocales[validLang] || elementZhCn;
  return validLang;
}

if (initialLocale !== "zh_CN") {
  void loadLocaleMessages(initialLocale).catch((): void => undefined);
}

export const languageList = computed(() => langList);
// tm/rt 用于读取语言包里的数组（如行业方案的适用场景列表）：
// t() 只处理单条消息，数组必须先 tm 取出再逐项 rt 转成字符串。
export const { t, tm, rt } = i18n.global;
export default i18n;