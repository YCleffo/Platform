import { afterEach, expect, it } from 'vitest';
import { i18n } from '@/shared/i18n';
import { achievementText } from './i18n';

const locale = i18n.global.locale.value;
afterEach(() => {
  i18n.global.locale.value = locale;
});

it('translates the original built-in award text only and keeps author edits', () => {
  const award = {
    code: 'first-logic',
    name: 'Logic explorer',
    description: 'Finish a Logic game.',
    ruleVersion: 1,
  };
  i18n.global.locale.value = 'ru';
  expect(achievementText(award)).toBe('Знакомство с логикой');
  expect(achievementText(award, 'description')).toBe('Завершите игру на логику.');
  expect(achievementText({ ...award, name: 'Авторское название' })).toBe('Авторское название');
  expect(achievementText({ ...award, ruleVersion: 2 })).toBe(award.name);
  expect(achievementText({ ...award, code: 'custom' })).toBe(award.name);
  i18n.global.locale.value = 'en';
  expect(achievementText(award)).toBe(award.name);
});
