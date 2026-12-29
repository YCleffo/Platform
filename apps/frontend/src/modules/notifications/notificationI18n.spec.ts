import { expect, it } from 'vitest';
import { i18n } from '@/shared/i18n';
import { formatMoney } from '@/shared/formatting/money';
import { formatDate } from '@/shared/formatting/date';
import {
  notificationBody,
  notificationTitle,
  pushBrowser,
  pushDeviceLabel,
} from './notificationI18n';

it.each([
  ['ru', 'Получено достижение', 'Получено новое достижение. Посмотрите условия и результат.'],
  ['en', 'Achievement unlocked', 'You unlocked an achievement. View its conditions and result.'],
] as const)('renders achievements without loading Education (%s)', (locale, title, body) => {
  const previous = i18n.global.locale.value;
  i18n.global.locale.value = locale;
  try {
    expect(i18n.global.getLocaleMessage(locale)).not.toHaveProperty('education');
    const item = { id: 'notice', kind: 'achievement_unlocked', title: '', createdAt: '' };
    expect(notificationTitle(item)).toBe(title);
    expect(notificationBody(item)).toBe(body);
    expect(notificationBody({ ...item, parentStudentId: 'student' })).toBe('');
  } finally {
    i18n.global.locale.value = previous;
  }
});

it.each([
  ['ru', 'Платёж получен', 'Мобильный браузер', 'Браузер на компьютере'],
  ['en', 'Payment received', 'Mobile browser', 'Desktop browser'],
] as const)(
  'uses the active language for billing and generated device labels (%s)',
  (locale, title, mobile, desktop) => {
    const previous = i18n.global.locale.value;
    i18n.global.locale.value = locale;
    try {
      expect(pushDeviceLabel(pushBrowser.mobile)).toBe(mobile);
      expect(pushDeviceLabel(pushBrowser.desktop)).toBe(desktop);
      expect(pushDeviceLabel('Office 2')).toBe('Office 2');
      const item = {
        id: 'notice',
        kind: 'billing.payment.succeeded',
        title: 'stored title',
        body: 'stored text',
        payload: { amount_minor: 12505, currency: 'RUB' },
        createdAt: '',
      };
      expect(notificationTitle(item)).toBe(title);
      expect(notificationBody(item)).toContain(formatMoney(12505, 'RUB', locale));
      for (const payload of [
        [],
        {},
        { ...item.payload, amount_minor: -1 },
        { ...item.payload, currency: 'bad' },
      ]) {
        expect(notificationBody({ ...item, payload })).toBe('');
      }
      const grace = '2027-01-01T01:00:00+05:00';
      expect(
        notificationBody({
          ...item,
          kind: 'billing.subscription.grace_started',
          payload: { grace_until: grace, current_period_end: '2027-03-08' },
        }),
      ).toContain(formatDate(grace, locale, 'UTC'));
      expect(notificationBody({ ...item, parentStudentId: 'student' })).toBe('');
      expect(notificationBody({ ...item, kind: 'message' })).toBe('stored text');
    } finally {
      i18n.global.locale.value = previous;
    }
  },
);
