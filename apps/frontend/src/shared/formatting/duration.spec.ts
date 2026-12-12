import { expect, it } from 'vitest';
import { formatClockDuration, formatRemainingDuration, formatUpcomingDuration } from './duration';

it('formats elapsed media and attempt time as elapsed minutes and seconds', () => {
  expect(formatClockDuration(65.9)).toBe('1:05');
  expect(formatClockDuration(3600)).toBe('60:00');
  expect(formatClockDuration(-1)).toBe('0:00');
});

it('localizes a positive expiry duration and preserves the unit boundaries', () => {
  expect(formatRemainingDuration(1, 'en')).toBe('1 min');
  expect(formatRemainingDuration(3_720_000, 'en')).toBe('1 hr 2 min');
  expect(formatRemainingDuration(90_000_000, 'en')).toBe('1 day 1 hr');
  expect(formatUpcomingDuration(120, 'en')).toBe('in 2 hr.');
});
