import type { SupportedLocale } from '@turaidc/shared/locale';
import {
  applyDocumentLang,
  DEFAULT_LOCALE,
  isSupportedLocale,
  localeStorageKey,
  resolveInitialLocale,
  SUPPORTED_LOCALES,
} from '@turaidc/shared/locale';
import type { DropdownOption, GlobalConfigProvider } from 'tdesign-vue-next';
import zh_CN from 'tdesign-vue-next/es/locale/zh_CN';
import { computed, shallowRef } from 'vue';
import type { I18nOptions } from 'vue-i18n';
import { createI18n } from 'vue-i18n';

import zhCnMessages from './lang/zh_CN.json';

// 存储 key 与管理端按应用区分：两者同域部署（子路径）时共用 key 会互相覆盖语言偏好。
export const localeConfigKey = localeStorageKey('console');

// 支持的语言列表，添加新语言时只需在此处添加
export const supportedLocales = SUPPORTED_LOCALES;
export type { SupportedLocale };

// 多语言标题类型，用于路由 meta.title 等场景
export type LocalizedTitle = Partial<Record<SupportedLocale, string>>;

const LOCALE_LABELS: Record<SupportedLocale, string> = {
  zh_CN: '简体中文',
  zh_TW: '繁體中文（台灣）',
  zh_HK: '繁體中文（香港）',
  en_US: 'English',
};

// TDesign 没有独立的香港语言包（只有 zh_TW），香港版复用它。
// 默认仅静态引入 zh_CN，其余语言包按需动态 import。
const tdesignLocaleMap: Record<SupportedLocale, () => Promise<GlobalConfigProvider>> = {
  zh_CN: async () => zh_CN as unknown as GlobalConfigProvider,
  zh_TW: () => import('tdesign-vue-next/es/locale/zh_TW').then((m) => m.default as unknown as GlobalConfigProvider),
  zh_HK: () => import('tdesign-vue-next/es/locale/zh_TW').then((m) => m.default as unknown as GlobalConfigProvider),
  en_US: () => import('tdesign-vue-next/es/locale/en_US').then((m) => m.default as unknown as GlobalConfigProvider),
};

const langModules = import.meta.glob<{ default: Record<string, unknown> }>('./lang/*.json');

const langCode: SupportedLocale[] = [];
const langList: DropdownOption[] = [];

Object.keys(langModules).forEach((path) => {
  const code = path.match(/\.\/lang\/([^.]+)\.json$/)?.[1] as SupportedLocale | undefined;
  if (!code || !supportedLocales.includes(code)) return;
  langCode.push(code);
  langList.push({ content: LOCALE_LABELS[code] || code, value: code });
});

export { langCode };

const loadedLocales = new Set<SupportedLocale>(['zh_CN']);
const loadingPromises = new Map<SupportedLocale, Promise<void>>();
const loadedComponentLocales: Partial<Record<SupportedLocale, GlobalConfigProvider>> = {
  zh_CN: zh_CN as unknown as GlobalConfigProvider,
};

export const componentsLocale = shallowRef<GlobalConfigProvider>(zh_CN as unknown as GlobalConfigProvider);

const messages: I18nOptions['messages'] = {
  zh_CN: { ...(zhCnMessages as Record<string, unknown>), componentsLocale: zh_CN as unknown as GlobalConfigProvider },
};

// 首屏语言：显式选择 > 浏览器偏好 > 默认简体中文。
// 原来的实现是 navigator.languages[0].replace(/-/g,'_') 后精确比对，
// en-GB、zh-Hant-HK 这类常见标签全部落空，等于没有生效；
// 且只看第一项，偏好列表里前面是不支持语言时不会往后找。
// 归一化规则收敛在 shared/locale，与后端 SetLocale 中间件同一套语义。
export const initialLocale = resolveInitialLocale({ storageKey: localeConfigKey });

// index.html 写死 zh-CN，切换语言后不更新会让无障碍与 SEO 仍按中文理解页面
applyDocumentLang(initialLocale);

export const i18n = createI18n({
  legacy: false,
  locale: initialLocale,
  fallbackLocale: 'zh_CN',
  messages,
  globalInjection: true,
});

export async function loadLocaleMessages(target: SupportedLocale): Promise<void> {
  if (loadedLocales.has(target)) return;
  const inFlight = loadingPromises.get(target);
  if (inFlight) return inFlight;

  const loader = langModules[`./lang/${target}.json`];
  const uiLoader = tdesignLocaleMap[target];
  if (!loader || !uiLoader) return;

  const task = Promise.all([loader(), uiLoader()])
    .then(([msgModule, uiLocale]) => {
      loadedComponentLocales[target] = uiLocale;
      i18n.global.setLocaleMessage(target, {
        ...msgModule.default,
        componentsLocale: uiLocale,
      });
      loadedLocales.add(target);
      if (i18n.global.locale.value === target) componentsLocale.value = uiLocale;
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
  if (seq !== localeSwitchSeq) return i18n.global.locale.value as SupportedLocale;
  i18n.global.locale.value = validLang;
  componentsLocale.value = loadedComponentLocales[validLang] || (zh_CN as unknown as GlobalConfigProvider);
  applyDocumentLang(validLang);
  return validLang;
}

if (initialLocale !== 'zh_CN') void loadLocaleMessages(initialLocale).catch((): void => undefined);

export const languageList = computed(() => langList);
export const { t } = i18n.global;
export default i18n;
