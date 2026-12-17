import { createI18n } from 'vue-i18n';
import bn from './locales/bn.json';
import en from './locales/en.json';

export const i18n = createI18n({
    legacy: false,
    locale: 'bn',
    fallbackLocale: 'en',
    messages: { en, bn },
});

export function setI18nLocale(locale: string) {
    i18n.global.locale.value = locale as 'en' | 'bn';
    document.documentElement.lang = locale;
}
