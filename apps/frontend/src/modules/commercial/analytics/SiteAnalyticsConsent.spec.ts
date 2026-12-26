import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, onTestFinished, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import SiteAnalyticsConsent from './SiteAnalyticsConsent.vue';

const publicAnalytics = vi.hoisted(() => ({
  counters: vi.fn(),
  grant: vi.fn(),
  withdraw: vi.fn(),
}));
vi.mock('@/core/api', () => ({ publicAnalytics }));
const counter = {
  provider: 'yandex_metrica',
  counter_id: '1234567',
  revision: 1,
  publication_id: '019c0000-0000-7000-8000-000000000001',
  website: window.location.origin,
};
const choices = 'platform.site-analytics.consent.v1';
const t = i18n.global.t;

async function setup() {
  const wrapper = mount(SiteAnalyticsConsent, {
    props: { page: '/' },
    global: { plugins: [createPinia(), i18n], stubs: { Teleport: true, RouterLink: true } },
  });
  onTestFinished(() => wrapper.unmount());
  await flushPromises();
  async function click(key: string) {
    const item = wrapper
      .findAll('button')
      .find((button) => button.text() === t(`analytics.site.${key}`));
    expect(item).toBeDefined();
    await item!.trigger('click');
    await flushPromises();
  }
  return { wrapper, click };
}

describe('Public statistics consent', () => {
  beforeEach(() => {
    localStorage.removeItem(choices);
    publicAnalytics.counters.mockResolvedValue({ items: [counter] });
    publicAnalytics.grant.mockResolvedValue({
      expires_at: new Date(Date.now() + 86400000).toISOString(),
    });
    publicAnalytics.withdraw.mockResolvedValue(undefined);
  });
  afterEach(() => vi.clearAllMocks());

  it('does not load any counter before permission or after declining', async () => {
    const { wrapper, click } = await setup();
    expect(wrapper.find('iframe').exists()).toBe(false);
    await click('decline');
    expect(wrapper.find('iframe').exists()).toBe(false);
    expect(publicAnalytics.grant).not.toHaveBeenCalled();
    expect(wrapper.text()).not.toContain(t('analytics.site.notice'));
  });

  it('sends only an eligible page to the consented counter, then removes the frame and revokes consent', async () => {
    publicAnalytics.counters.mockResolvedValue({
      items: [counter, { ...counter, provider: 'google_analytics', counter_id: 'G-1234567' }],
    });
    const { wrapper, click } = await setup();
    await click('settings');
    await wrapper.get('#consent-yandex_metrica').setValue(true);
    await click('confirm');
    expect(publicAnalytics.grant).toHaveBeenCalledOnce();
    expect(wrapper.findAll('iframe')).toHaveLength(1);
    const frame = wrapper.get<HTMLIFrameElement>('iframe');
    expect(frame.attributes('sandbox')).toBe('allow-scripts');
    expect(frame.attributes('referrerpolicy')).toBe('no-referrer');
    const post = vi.fn();
    Object.defineProperty(frame.element, 'contentWindow', { value: { postMessage: post } });
    await frame.trigger('load');
    await wrapper.setProps({ page: '/plans' });
    await flushPromises();
    expect(post).toHaveBeenLastCalledWith(
      { provider: 'yandex_metrica', counter: '1234567', page: '/plans' },
      '*',
    );
    const id = publicAnalytics.grant.mock.calls[0]?.[1];
    await click('settings');
    await click('decline');
    expect(wrapper.find('iframe').exists()).toBe(false);
    expect(publicAnalytics.withdraw).toHaveBeenCalledWith(id);
  });

  it('stops both counters before a failed withdrawal and retries the same consent on the next action', async () => {
    publicAnalytics.counters.mockResolvedValue({
      items: [counter, { ...counter, provider: 'google_analytics', counter_id: 'G-1234567' }],
    });
    const { wrapper, click } = await setup();
    await click('settings');
    await wrapper.get('#consent-yandex_metrica').setValue(true);
    await wrapper.get('#consent-google_analytics').setValue(true);
    await click('confirm');
    expect(wrapper.findAll('iframe')).toHaveLength(2);
    const ids = publicAnalytics.grant.mock.calls.map((call) => call[1]);
    publicAnalytics.withdraw.mockRejectedValueOnce(new Error('offline'));
    await click('settings');
    await click('decline');
    expect(wrapper.find('iframe').exists()).toBe(false);
    expect(wrapper.text()).toContain(t('analytics.site.saveFailed'));
    expect(publicAnalytics.withdraw).toHaveBeenCalledWith(ids[0]);
    await click('decline');
    expect(publicAnalytics.withdraw.mock.calls.map((call) => call[0])).toEqual([ids[0], ...ids]);
    expect(wrapper.find('iframe').exists()).toBe(false);
    expect(wrapper.text()).not.toContain(t('analytics.site.saveFailed'));
  });

  it('checks the current revision before sending a new public page and ignores an older response', async () => {
    const { wrapper, click } = await setup();
    await click('settings');
    await wrapper.get('#consent-yandex_metrica').setValue(true);
    await click('confirm');
    const frame = wrapper.get<HTMLIFrameElement>('iframe');
    const post = vi.fn();
    Object.defineProperty(frame.element, 'contentWindow', { value: { postMessage: post } });
    let finish!: (value: { items: (typeof counter)[] }) => void;
    publicAnalytics.counters.mockReturnValueOnce(new Promise((resolve) => (finish = resolve)));
    await wrapper.setProps({ page: '/plans' });
    publicAnalytics.counters.mockResolvedValueOnce({ items: [{ ...counter, revision: 2 }] });
    await wrapper.setProps({ page: '/plans/new' });
    await flushPromises();
    finish({ items: [counter] });
    await flushPromises();
    expect(post).not.toHaveBeenCalled();
    expect(wrapper.find('iframe').exists()).toBe(false);
    expect(wrapper.text()).toContain(t('analytics.site.notice'));
    publicAnalytics.counters.mockResolvedValueOnce({ items: [] });
    await wrapper.setProps({ page: '/' });
    await flushPromises();
    expect(wrapper.text()).toBe('');
  });

  it('ignores malformed choices, expired permission and changed legal versions', async () => {
    const accepted = {
      id: counter.publication_id,
      publication: counter.publication_id,
      revision: 1,
      expires: Date.now() + 60000,
    };
    for (const result of [
      '{',
      JSON.stringify({ yandex_metrica: { ...accepted, expires: 0 } }),
      JSON.stringify({ yandex_metrica: { ...accepted, revision: 2 } }),
    ]) {
      localStorage.setItem(choices, result);
      const { wrapper } = await setup();
      expect(wrapper.find('iframe').exists()).toBe(false);
      expect(wrapper.text()).toContain(t('analytics.site.notice'));
    }
  });

  it('ignores another site and an unavailable public API', async () => {
    publicAnalytics.counters.mockResolvedValueOnce({
      items: [{ ...counter, website: 'https://elsewhere.test' }],
    });
    expect((await setup()).wrapper.text()).toBe('');
    publicAnalytics.counters.mockRejectedValueOnce(new Error('network'));
    expect((await setup()).wrapper.text()).toBe('');
  });
});
