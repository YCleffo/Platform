import { expect, it } from 'vitest';
import { i18n } from '@/shared/i18n';
import { personLabel } from './person';

it('keeps supplied names and localizes the absence of a public name', () => {
  const language = i18n.global.locale.value;
  try {
    i18n.global.locale.value = 'ru';
    expect(personLabel('')).toBe('Имя не указано');
    expect(personLabel(' Alex ')).toBe('Alex');
    i18n.global.locale.value = 'en';
    expect(personLabel('  ')).toBe('Name not provided');
    expect(personLabel(null)).toBe('Name not provided');
    expect(personLabel(undefined)).toBe('Name not provided');
  } finally {
    i18n.global.locale.value = language;
  }
});
