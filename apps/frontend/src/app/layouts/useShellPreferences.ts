import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useTheme } from '@/app/theme';
import { setLocale } from '@/shared/i18n';

export function useShellPreferences() {
  const { locale } = useI18n();
  const { isDark, toggleTheme } = useTheme();
  const localeLabel = computed(() => (locale.value === 'ru' ? 'RU' : 'EN'));

  function toggleLocale(): void {
    setLocale(locale.value === 'ru' ? 'en' : 'ru');
  }

  return { isDark, toggleTheme, localeLabel, toggleLocale };
}
