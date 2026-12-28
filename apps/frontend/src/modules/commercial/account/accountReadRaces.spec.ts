import { nextTick, reactive } from 'vue';
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia } from 'pinia';
import { i18n } from '@/shared/i18n';
import { endSession } from '@/core/auth/session';
import { formatMoney } from '@/shared/formatting/money';
import type {
  AccountAnalytics,
  AuditEvent,
  AuditEventPage,
  EffectiveEntitlements,
} from '@/shared/types';
import Analytics from '../analytics/AccountAnalyticsView.vue';
import Audit from '../audit/AccountAuditView.vue';
import Usage from '../usage/AccountUsageView.vue';

const api = vi.hoisted(() => ({
  get: vi.fn(),
  events: vi.fn(),
  entitlements: vi.fn(),
  usage: vi.fn(),
}));
vi.mock('@/core/api', () => ({
  commercialAnalytics: { get: api.get },
  commercialAudit: { events: api.events },
  commercialUsage: { entitlements: api.entitlements, usage: api.usage },
}));
const route = reactive({ params: { accountId: 'a' } });
vi.mock('vue-router', () => ({ useRoute: () => route }));
function deferred<T>() {
  let resolve!: (value: T) => void;
  let reject!: (reason: Error) => void;
  const promise = new Promise<T>((done, fail) => {
    resolve = done;
    reject = fail;
  });
  return { promise, resolve, reject };
}
function analytics(days: number, total: number): AccountAnalytics {
  return {
    account_id: 'a',
    days,
    generated_at: '2026-11-03T00:00:00Z',
    members: { total, by_role: {}, pending_invitations: 0 },
    billing: {
      subscription_status: null,
      billing_status: null,
      current_period_start: null,
      current_period_end: null,
      currency: null,
      mrr_minor: 0,
      paid_minor: 0,
      payments_count: 0,
      outstanding_minor: 0,
      invoices_count: 0,
      by_currency: [],
    },
    audit: { events: 0, by_outcome: {}, by_day: [], by_action: [] },
    usage: { counters: {} } as AccountAnalytics['usage'],
  };
}
const event = (id: string): AuditEvent => ({
  id,
  occurred_at: '2026-11-03T00:00:00Z',
  actor_type: 'system',
  actor_id: null,
  action: id,
  resource_type: 'account',
  resource_id: 'a',
  correlation_id: null,
  outcome: 'success',
  metadata: {},
});
const options = { global: { plugins: [i18n] } };
beforeEach(() => {
  vi.resetAllMocks();
  route.params.accountId = 'a';
  i18n.global.locale.value = 'en';
});

it('keeps Commercial usage loading when an earlier account response finishes', async () => {
  const old = deferred<EffectiveEntitlements>();
  const latest = deferred<EffectiveEntitlements>();
  api.entitlements.mockReturnValueOnce(old.promise).mockReturnValueOnce(latest.promise);
  api.usage.mockImplementation(async (id: string) => ({
    commercial_account_id: id,
    subscription: null,
    period: null,
    counters: {},
  }));
  const wrapper = mount(Usage, { global: { plugins: [i18n, createPinia()] } });
  try {
    await flushPromises();
    const firstSignal = api.entitlements.mock.calls[0]?.[1] as AbortSignal;
    route.params.accountId = 'b';
    await flushPromises();
    expect(firstSignal.aborted).toBe(true);
    old.resolve({
      commercial_account_id: 'a',
      subscription: null,
      features: { 'old-feature': true },
    });
    await flushPromises();
    expect(wrapper.findComponent({ name: 'AppSkeleton' }).exists()).toBe(true);
    expect(wrapper.text()).not.toContain('old-feature');
    latest.resolve({
      commercial_account_id: 'b',
      subscription: null,
      features: { 'new-feature': true },
    });
    await flushPromises();
    expect(wrapper.get('dl dt').text()).toBe('Other plan feature (new-feature)');
    expect(wrapper.text()).not.toContain('old-feature');
    i18n.global.locale.value = 'ru';
    await nextTick();
    expect(wrapper.get('dl dt').text()).toBe('Другой параметр тарифа (new-feature)');
    expect(api.entitlements).toHaveBeenCalledTimes(2);
    expect(api.usage).toHaveBeenCalledTimes(2);
  } finally {
    i18n.global.locale.value = 'en';
    wrapper.unmount();
  }
});

describe('account analytics request scope', () => {
  it('renders each amount in its own currency without using legacy scalars', async () => {
    const summary = analytics(30, 25);
    summary.billing.currency = 'USD';
    summary.billing.paid_minor = 5555;
    summary.billing.by_currency = [
      { currency: 'EUR', mrr_minor: 0, paid_minor: 0, outstanding_minor: 4222 },
      { currency: 'RUB', mrr_minor: 0, paid_minor: 3333, outstanding_minor: 0 },
      { currency: 'USD', mrr_minor: 167, paid_minor: 2222, outstanding_minor: 0 },
    ];
    api.get.mockResolvedValueOnce(summary);
    const wrapper = mount(Analytics, options);
    try {
      await flushPromises();
      const paid = wrapper
        .findAll('.app-metric-card__label')
        .find((label) => label.text() === 'Paid in period')?.element.parentElement;
      const values = [...(paid?.querySelectorAll('.app-metric-card__value') ?? [])];
      expect(values.map((value) => value.textContent?.trim())).toEqual([
        formatMoney(0, 'EUR', 'en'),
        formatMoney(3333, 'RUB', 'en'),
        formatMoney(2222, 'USD', 'en'),
      ]);
      expect(paid?.textContent).not.toContain(formatMoney(5555, 'USD', 'en'));
    } finally {
      wrapper.unmount();
    }
  });

  it('relocalizes analytics status and outcome codes without another API request', async () => {
    const summary = analytics(30, 5);
    summary.billing.subscription_status = 'active';
    summary.billing.billing_status = 'past_due';
    summary.audit.by_outcome = { denied: 1 };
    api.get.mockResolvedValueOnce(summary);
    const wrapper = mount(Analytics, options);
    try {
      await flushPromises();
      for (const language of ['en', 'ru'] as const) {
        i18n.global.locale.value = language;
        await flushPromises();
        for (const key of ['billing.status.active', 'billing.status.past_due', 'audit.denied']) {
          expect(wrapper.text()).toContain(i18n.global.t(key));
        }
      }
      expect(api.get).toHaveBeenCalledTimes(1);
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps the latest period when responses arrive backwards', async () => {
    const old = deferred<AccountAnalytics>();
    const latest = deferred<AccountAnalytics>();
    api.get.mockReturnValueOnce(old.promise).mockReturnValueOnce(latest.promise);
    const wrapper = mount(Analytics, options);
    await flushPromises();
    wrapper.findComponent({ name: 'AppDropdown' }).vm.$emit('update:modelValue', '7');
    await flushPromises();
    latest.resolve(analytics(7, 777));
    await flushPromises();
    old.resolve(analytics(30, 333));
    await flushPromises();
    expect(wrapper.find('.app-metric-card__value').text()).toBe('777');
    wrapper.unmount();
  });
  it('does not let an old failure dismiss the new loading state', async () => {
    const old = deferred<AccountAnalytics>();
    const latest = deferred<AccountAnalytics>();
    api.get.mockReturnValueOnce(old.promise).mockReturnValueOnce(latest.promise);
    const wrapper = mount(Analytics, options);
    await flushPromises();
    wrapper.findComponent({ name: 'AppDropdown' }).vm.$emit('update:modelValue', '90');
    await flushPromises();
    old.reject(new Error('old error'));
    await flushPromises();
    expect(wrapper.findComponent({ name: 'AppSkeleton' }).exists()).toBe(true);
    expect(wrapper.text()).not.toContain('old error');
    latest.resolve(analytics(90, 999));
    await flushPromises();
    wrapper.unmount();
  });
  it('rejects an earlier A result after A → B → A in one tick and after unmount', async () => {
    const old = deferred<AccountAnalytics>();
    const latest = deferred<AccountAnalytics>();
    api.get.mockReturnValueOnce(old.promise).mockReturnValueOnce(latest.promise);
    const wrapper = mount(Analytics, options);
    await flushPromises();
    route.params.accountId = 'b';
    route.params.accountId = 'a';
    await flushPromises();
    old.resolve(analytics(30, 123));
    await flushPromises();
    expect(wrapper.findComponent({ name: 'AppSkeleton' }).exists()).toBe(true);
    wrapper.unmount();
    latest.resolve(analytics(30, 456));
    await flushPromises();
  });
});

describe('account audit cursor and filter scope', () => {
  it('renders only the public status, amount, date and explicit rejection reason in both languages', async () => {
    const refund = {
      ...event('publication'),
      action: 'refund.rejected',
      resource_type: 'refund',
      resource_id: 'technical-refund-id',
      actor_id: 'operator-id',
      correlation_id: 'correlation-id',
      metadata: {
        amount_minor: 12550,
        currency: 'RUB',
        customer_rejection_reason: 'Already adjusted',
        failure_code: 'internal_error',
        note: 'Operator note',
      },
    };
    api.events.mockResolvedValueOnce({
      items: [
        refund,
        { ...refund, id: 'request', action: 'refund.requested' },
        { ...refund, id: 'unknown', action: 'refund.future_action' },
      ],
      next_cursor: null,
    });
    const wrapper = mount(Audit, options);
    try {
      await flushPromises();
      for (const language of ['en', 'ru'] as const) {
        i18n.global.locale.value = language;
        await flushPromises();
        expect(wrapper.text()).toContain(i18n.global.t('billing.status.rejected'));
        expect(wrapper.text()).toContain(i18n.global.t('billing.status.requested'));
        expect(wrapper.text()).toContain(i18n.global.t('billing.refundTotal'));
        expect(wrapper.text()).toContain(i18n.global.t('billing.refundRejectionReason'));
        expect(wrapper.text()).not.toContain(i18n.global.t('audit.actor'));
        expect(wrapper.element.textContent).toContain(formatMoney(12550, 'RUB', language));
        expect(wrapper.text()).toContain('2026');
        expect(wrapper.text().match(/Already adjusted/g)).toHaveLength(1);
        expect(wrapper.html()).not.toMatch(
          /refund\.|technical-refund-id|operator-id|correlation-id|internal_error|Operator note/,
        );
        expect(
          wrapper.find(`button[aria-label="${i18n.global.t('audit.metadata')}"]`).exists(),
        ).toBe(false);
      }
      expect(api.events).toHaveBeenCalledTimes(1);
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps ordinary actor details in mixed feeds but omits incompatible refund records', async () => {
    api.events.mockResolvedValueOnce({
      items: [
        { ...event('commercial_account.created'), actor_id: 'customer' },
        { ...event('refund.approved'), resource_type: 'refund', actor_id: 'reviewer' },
        { ...event('refund.requested'), resource_type: '', actor_id: 'incompatible' },
      ],
      next_cursor: null,
    });
    const wrapper = mount(Audit, options);
    try {
      await flushPromises();
      expect(wrapper.text()).toContain('customer');
      expect(wrapper.text()).toContain(i18n.global.t('billing.status.approved'));
      expect(wrapper.html()).not.toMatch(/reviewer|incompatible/);
    } finally {
      wrapper.unmount();
    }
  });

  it('localizes refund counts and hides unsupported refund actions in analytics', async () => {
    const summary = analytics(30, 2);
    summary.audit.by_action = [
      { action: 'refund.approved', count: 2 },
      { action: 'refund.succeeded', count: 1 },
      { action: 'refund.canceled', count: 1 },
      { action: 'refund.future_action', count: 999 },
    ];
    api.get.mockResolvedValueOnce(summary);
    const wrapper = mount(Analytics, options);
    try {
      await flushPromises();
      for (const language of ['en', 'ru'] as const) {
        i18n.global.locale.value = language;
        await flushPromises();
        for (const status of ['approved', 'succeeded', 'canceled']) {
          expect(wrapper.text()).toContain(i18n.global.t(`billing.status.${status}`));
        }
        expect(wrapper.html()).not.toMatch(/refund\.|999/);
      }
      expect(api.get).toHaveBeenCalledTimes(1);
    } finally {
      wrapper.unmount();
    }
  });

  it('translates known actions and keeps literal codes available for filtering', async () => {
    api.events.mockResolvedValueOnce({
      items: [
        event('commercial_account.created'),
        event('extension.custom_action'),
        { ...event('diagnostic'), action: 'Internal server diagnostic' },
      ],
      next_cursor: null,
    });
    const wrapper = mount(Audit, options);
    try {
      await flushPromises();
      for (const locale of ['en', 'ru'] as const) {
        i18n.global.locale.value = locale;
        await flushPromises();
        expect(wrapper.text()).toContain(i18n.global.t('audit.actions.commercial_account.created'));
        expect(wrapper.text()).toContain('commercial_account.created');
        expect(wrapper.text()).toContain('extension.custom_action');
        expect(wrapper.text()).toContain(i18n.global.t('audit.otherAction'));
        expect(wrapper.text()).not.toContain('Internal server diagnostic');
      }
      expect(wrapper.get('#audit-action').attributes('maxlength')).toBe('160');
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps filters on a zero result and clears them when moving to an empty account', async () => {
    api.events
      .mockResolvedValueOnce({ items: [event('first')], next_cursor: null })
      .mockResolvedValueOnce({ items: [], next_cursor: null })
      .mockResolvedValueOnce({ items: [], next_cursor: null });
    const wrapper = mount(Audit, options);
    try {
      await flushPromises();
      await wrapper.get('#audit-action').setValue('missing');
      await wrapper
        .get(`button[aria-label="${i18n.global.t('dataTable.moreControls')}"]`)
        .trigger('click');
      await wrapper.get('input[value="denied"]').setValue(true);
      await wrapper.get('form').trigger('submit');
      await flushPromises();
      expect(api.events).toHaveBeenLastCalledWith(
        'a',
        expect.objectContaining({ action: 'missing', outcome: 'denied' }),
        expect.any(AbortSignal),
      );
      expect(wrapper.text()).toContain(i18n.global.t('audit.noMatches'));
      expect(wrapper.find('#audit-action').exists()).toBe(true);
      route.params.accountId = 'b';
      await flushPromises();
      expect(api.events).toHaveBeenLastCalledWith(
        'b',
        expect.objectContaining({ action: '', outcome: '' }),
        expect.any(AbortSignal),
      );
      expect(wrapper.find('#audit-action').exists()).toBe(false);
      expect(wrapper.text()).toContain(i18n.global.t('audit.emptyTitle'));
      expect(wrapper.text()).toContain(i18n.global.t('common.refresh'));
    } finally {
      wrapper.unmount();
    }
  });
  it('discards an old page after applying new filters and keeps loading until the new result', async () => {
    api.events.mockResolvedValueOnce({ items: [event('old-first')], next_cursor: 'old-cursor' });
    const wrapper = mount(Audit, options);
    await flushPromises();
    const more = deferred<AuditEventPage>();
    const filtered = deferred<AuditEventPage>();
    api.events.mockReturnValueOnce(more.promise).mockReturnValueOnce(filtered.promise);
    await wrapper.get('.app-pagination button').trigger('click');
    await flushPromises();
    await wrapper.find('#audit-action').setValue('filtered');
    await wrapper
      .get(`button[aria-label="${i18n.global.t('dataTable.moreControls')}"]`)
      .trigger('click');
    const apply = wrapper
      .findAll('button')
      .find((button) => button.text() === i18n.global.t('audit.apply'));
    expect(apply).toBeDefined();
    expect(apply!.attributes('type')).toBe('submit');
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(api.events.mock.calls[1]?.[2]?.aborted).toBe(true);
    more.resolve({ items: [event('old-tail')], next_cursor: null });
    await flushPromises();
    expect(wrapper.findComponent({ name: 'AppSkeleton' }).exists()).toBe(true);
    filtered.resolve({ items: [event('filtered-first')], next_cursor: null });
    await flushPromises();
    expect(
      wrapper.findAll('[data-row-key]').map((node) => node.attributes('data-row-key')),
    ).toEqual(['filtered-first']);
    wrapper.unmount();
  });
  it('paginates applied filters, deduplicates overlapping events and preserves rows on failure', async () => {
    api.events.mockResolvedValueOnce({ items: [event('first')], next_cursor: 'cursor' });
    const wrapper = mount(Audit, options);
    await flushPromises();
    await wrapper.find('#audit-action').setValue('not-applied');
    api.events.mockRejectedValueOnce(new Error('more unavailable'));
    await wrapper.get('.app-pagination button').trigger('click');
    await flushPromises();
    expect(api.events).toHaveBeenLastCalledWith(
      'a',
      expect.objectContaining({ cursor: 'cursor', action: '' }),
      expect.any(AbortSignal),
    );
    expect(wrapper.get('[data-row-key="first"]').text()).toContain('first');
    expect(wrapper.find('.app-pagination [role=alert]').exists()).toBe(true);
    api.events.mockResolvedValueOnce({
      items: [event('first'), event('second')],
      next_cursor: null,
    });
    await wrapper.get('.app-pagination button').trigger('click');
    await flushPromises();
    expect(
      wrapper.findAll('[data-row-key]').map((node) => node.attributes('data-row-key')),
    ).toEqual(['first', 'second']);
    wrapper.unmount();
  });
  it('clears former identity rows before a new session response settles', async () => {
    api.events.mockResolvedValueOnce({ items: [event('private-A')], next_cursor: null });
    const wrapper = mount(Audit, options);
    await flushPromises();
    const newer = deferred<AuditEventPage>();
    api.events.mockReturnValueOnce(newer.promise);
    endSession();
    await nextTick();
    expect(wrapper.text()).not.toContain('private-A');
    await flushPromises();
    newer.resolve({ items: [event('new-session')], next_cursor: null });
    await flushPromises();
    wrapper.unmount();
  });
});
