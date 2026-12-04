import { applyDocumentLang, DEFAULT_LOCALE, isSupportedLocale, writeStoredLocale } from '@turaidc/shared/locale';
import type { GlobalConfigProvider } from 'tdesign-vue-next';
import { computed } from 'vue';

import type { SupportedLocale } from '@/locales/index';
import { componentsLocale, i18n, localeConfigKey, setLocale } from '@/locales/index';
import { useNotificationStore } from '@/store/modules/notification';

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
        // 与首屏读取共用 shared/locale 的存储封装，隐私模式下统一静默失败
        writeStoredLocale(localeConfigKey, validLang);
        applyDocumentLang(validLang);
        // 刷新持久化的翻译数据
        useNotificationStore().refreshMsgData();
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
