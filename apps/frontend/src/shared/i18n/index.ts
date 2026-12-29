import { computed, ref } from 'vue';
import { createI18n } from 'vue-i18n';
import en from './messages/en';
import ru from './messages/ru';
import { LOCALE_TAGS, type SupportedLocale } from './locales';

export type { SupportedLocale } from './locales';

const storageKey = 'platform.locale';
const fallbackLocale = 'en';
type LocalePreference = SupportedLocale | 'system';

function supportedLocale(value: string | null | undefined): SupportedLocale | undefined {
  if (!value) return;
  try {
    const language = new Intl.Locale(value).language;
    if (language === 'en' || language === 'ru') return language;
  } catch {
    // Unsupported or invalid locale tags fall through to the next source.
  }
}

function storedLocale(): LocalePreference | undefined {
  try {
    const stored = localStorage.getItem(storageKey);
    if (stored === 'en' || stored === 'ru' || stored === 'system') return stored;
  } catch {
    // The language selector still works for the current page without storage.
  }
}

function readDeviceLocale(): SupportedLocale {
  const navigator = globalThis.navigator;
  return (
    [navigator?.language, ...(navigator?.languages ?? [])]
      .map(supportedLocale)
      .find((locale) => locale !== undefined) ?? fallbackLocale
  );
}

const explicitLocale = ref(storedLocale());
const deviceLocale = ref(readDeviceLocale());
let accountLocale: SupportedLocale | undefined;
let contextLocale: SupportedLocale | undefined;

// An explicit device setting follows the OS instead of account/workspace defaults.
// With no browser preference, those defaults remain scoped to the Core session.
function effectiveLocale(): SupportedLocale {
  if (explicitLocale.value === 'system') return deviceLocale.value;
  return explicitLocale.value ?? accountLocale ?? contextLocale ?? deviceLocale.value;
}

export const i18n = createI18n({
  legacy: false,
  locale: effectiveLocale(),
  fallbackLocale,
  messages: { en, ru },
});

// Read on every request. Browser tabs and the device can change languages during a session.
export function languageHeaders(): Record<'Accept-Language', string> {
  return { 'Accept-Language': LOCALE_TAGS[i18n.global.locale.value] };
}

export function coreLocaleHeaders(): Record<string, string> {
  const headers = languageHeaders();
  // Only an explicit browser choice (including "system") takes precedence over accounts.locale.
  if (explicitLocale.value === undefined) return headers;
  return { ...headers, 'X-Client-Locale': headers['Accept-Language'] };
}

function updateLocale(): void {
  const locale = effectiveLocale();
  i18n.global.locale.value = locale;
  if (globalThis.document) document.documentElement.lang = locale;
}

function syncStoredLocale(event: StorageEvent): void {
  if (event.key !== storageKey && event.key !== null) return;
  try {
    if (event.storageArea !== localStorage) return;
    explicitLocale.value = storedLocale();
  } catch {
    return;
  }
  updateLocale();
}

function syncDeviceLocale(): void {
  deviceLocale.value = readDeviceLocale();
  updateLocale();
}

export function initLocale(): void {
  syncDeviceLocale();
  window.addEventListener('storage', syncStoredLocale);
  window.addEventListener('languagechange', syncDeviceLocale);
}

function setLocalePreference(preference: LocalePreference): void {
  explicitLocale.value = preference;
  try {
    localStorage.setItem(storageKey, preference);
  } catch {
    /* Keep the choice in memory. */
  }
  updateLocale();
}

export function setLocale(locale: SupportedLocale): void {
  setLocalePreference(locale === deviceLocale.value ? 'system' : locale);
}

export function resetLocale(): void {
  setLocalePreference('system');
}

const isDeviceLocale = computed(
  () =>
    explicitLocale.value === 'system' ||
    (explicitLocale.value === undefined && i18n.global.locale.value === deviceLocale.value),
);

export function useLocalePreference() {
  return { isDeviceLocale };
}

export function applyAccountLocale(locale: string | null): void {
  accountLocale = supportedLocale(locale);
  updateLocale();
}

export function applyContextLocale(locale: string): void {
  contextLocale = supportedLocale(locale);
  updateLocale();
}

export function resetSessionLocales(): void {
  accountLocale = undefined;
  contextLocale = undefined;
  updateLocale();
}
