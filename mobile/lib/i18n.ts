import * as Localization from 'expo-localization';
import i18n from 'i18next';
import { initReactI18next } from 'react-i18next';

import zhCN from '@/lang/zh-CN.json';
import en from '@/lang/en.json';
import pl from '@/lang/pl.json';
import de from '@/lang/de.json';
import tr from '@/lang/tr.json';
import vi from '@/lang/vi.json';

export type AppLocale = 'zh-CN' | 'en' | 'pl' | 'de' | 'tr' | 'vi';

export const SUPPORTED_LOCALES: AppLocale[] = ['zh-CN', 'en', 'pl', 'de', 'tr', 'vi'];

export function detectDeviceLocale(): AppLocale {
  const locales = Localization.getLocales();
  const tag = locales[0]?.languageTag?.toLowerCase() ?? '';
  const code = locales[0]?.languageCode?.toLowerCase() ?? '';
  if (code === 'zh' || tag.startsWith('zh')) {
    return 'zh-CN';
  }
  return SUPPORTED_LOCALES.includes(code as AppLocale) ? (code as AppLocale) : 'zh-CN';
}

i18n
  .use(initReactI18next)
  .init({
    resources: {
      'zh-CN': { translation: zhCN },
      en: { translation: en },
      pl: { translation: pl },
      de: { translation: de },
      tr: { translation: tr },
      vi: { translation: vi },
    },
    lng: detectDeviceLocale(),
    fallbackLng: 'en',
    // Backend uses phrase-as-key (Laravel __()). Disable separators so keys
    // containing ':' or '.' aren't treated as nested paths.
    keySeparator: false,
    nsSeparator: false,
    interpolation: { escapeValue: false },
    returnNull: false,
  });

export default i18n;
