import { i18n } from '@/shared/i18n';

/** Participant labels must not reveal a private sign-in identifier when a name is missing. */
export function personLabel(value: string | null | undefined): string {
  return value?.trim() || i18n.global.t('common.nameMissing');
}
