import {
  DEFAULT_LOCALE,
  applyDocumentLang,
  isSupportedLocale,
  writeStoredLocale,
} from "@turaidc/shared/locale";
import { computed } from "vue";

import type { SupportedLocale } from "@/locales/index";
import { componentsLocale, i18n, localeConfigKey, setLocale } from "@/locales/index";

export function useLocale() {
  const locale = computed({
    get: () => i18n.global.locale.value,
    set: (val: string) => {
      void setLocale(val).catch((): void => undefined);
    },
  });

  const changeLocale = async (lang: string) => {
    const valid: SupportedLocale = isSupportedLocale(lang) ? lang : DEFAULT_LOCALE;
    try {
      const applied = await setLocale(valid);
      if (applied === valid) {
        // 存储与 <html lang> 都收敛到 shared/locale，另两端是同一套实现
        writeStoredLocale(localeConfigKey, valid);
        applyDocumentLang(valid);
      }
    } catch {
      // 语言包动态加载失败时保留原状态，不写入存储也不修改 html lang
    }
  };

  // 供 Element Plus 的 config-provider 使用
  const getComponentsLocale = computed(() => componentsLocale.value);

  applyDocumentLang(locale.value as SupportedLocale);

  return { changeLocale, getComponentsLocale, locale };
}
