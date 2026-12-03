import { applyDocumentLang, DEFAULT_LOCALE, isSupportedLocale, writeStoredLocale } from '@turaidc/shared/locale';
import type { GlobalConfigProvider } from 'tdesign-vue-next';
import { computed } from 'vue';

import type { SupportedLocale } from '@/locales/index';
import { componentsLocale, i18n, localeConfigKey, setLocale } from '@/locales/index';

export function useLocale() {
  const locale = computed({
    get: () => i18n.global.locale.value,
    set: (val: string) => {
      void setLocale(val).catch((): void => undefined);
    },
  });
  const changeLocale = async (lang: string) => {
    const validLang: SupportedLocale = isSupportedLocale(lang) ? lang : DEFAULT_LOCALE;
    try {
      const applied = await setLocale(validLang);
      if (applied === validLang) {
        // 持久化走 shared/locale 的存储封装，与首屏读取同一套实现：
        // 之前这里用 vueuse 的 useLocalStorage，与官网的裸 localStorage 写法不一致，
        // 隐私模式下也不会统一地静默失败。
        writeStoredLocale(localeConfigKey, validLang);
        applyDocumentLang(validLang);
      }
    } catch {
      // 语言包动态加载失败时保留原状态，不写入存储也不修改 html lang
    }
  };

  const getComponentsLocale = computed<GlobalConfigProvider>(() => componentsLocale.value);

  return {
    changeLocale,
    getComponentsLocale,
    locale,
  };
}
