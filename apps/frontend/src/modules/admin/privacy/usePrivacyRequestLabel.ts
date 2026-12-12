import { useI18n } from 'vue-i18n';

export function usePrivacyRequestLabel() {
  const { t, te } = useI18n();
  return (group: 'type' | 'status' | 'deadline', value: string): string => {
    const key = `corePrivacy.${group}_${value}`;
    return te(key) ? t(key) : t(`corePrivacy.${group}_unknown`);
  };
}
