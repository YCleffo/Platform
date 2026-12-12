import { expect, it } from 'vitest';
import { formatNumber, formatPercent, formatUnit } from './number';

it('uses the application locale for counts, percentages and numeric units', () => {
  expect(formatNumber(1250.5, 'ru')).toBe('1\u00a0250,5');
  expect(formatNumber(1250.5, 'en')).toBe('1,250.5');
  expect(formatPercent(92.5, 'ru')).toBe('92,5\u00a0%');
  expect(formatPercent(92.5, 'en')).toBe('92.5%');
  expect(formatPercent('92.5', 'en')).toBe('92.5%');
  expect(formatUnit(1.5, 'second', 'ru')).toBe('1,5 с');
  expect(formatUnit(1.5, 'second', 'en')).toBe('1.5 sec');
});

it('shows absent values without a unit and preserves zero', () => {
  expect(formatNumber(NaN, 'en')).toBe('—');
  expect(formatPercent(null, 'en')).toBe('—');
  expect(formatPercent(' ', 'en')).toBe('—');
  expect(formatPercent(0, 'en')).toBe('0%');
});
