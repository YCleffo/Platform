import { i18n } from '@/shared/i18n';

/** For authorized directory views where the person ID is already available. */
export function directoryPersonLabel(
  person: {
    id?: unknown;
    displayName?: unknown;
    givenName?: unknown;
    familyName?: unknown;
  },
  withId = false,
): string {
  const part = (value: unknown) => (typeof value === 'string' ? value.trim() : '');
  const name =
    part(person.displayName) ||
    [part(person.givenName), part(person.familyName)].filter(Boolean).join(' ');
  const id = part(person.id);
  return name && withId && id ? `${name} · ${id}` : name || id;
}

/** Participant labels must not reveal a private sign-in identifier when a name is missing. */
export function personLabel(value: string | null | undefined): string {
  return value?.trim() || i18n.global.t('common.nameMissing');
}
