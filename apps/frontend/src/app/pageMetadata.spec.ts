import { afterEach, expect, it } from 'vitest';
import { nextTick } from 'vue';
import { createMemoryHistory, createRouter } from 'vue-router';
import { applyPlatformBranding } from '@/shared/branding';
import { i18n } from '@/shared/i18n';
import { initPageMetadata, setPlanMetadata } from './pageMetadata';

afterEach(() => {
  setPlanMetadata();
  applyPlatformBranding({ name: 'Platform', favicon: null });
});

it('updates canonical URLs, translated metadata and indexing after navigation', async () => {
  const component = { template: '<main />' };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', name: 'catalog', component },
      { path: '/plans', name: 'plans', component },
      { path: '/plans/:code', name: 'plan-detail', component },
      { path: '/settings', name: 'settings', component },
    ],
  });
  const robots = () => document.querySelector('meta[name=robots]')?.getAttribute('content');
  const canonical = () => document.querySelector<HTMLLinkElement>('link[rel=canonical]')?.href;
  const previousLocale = i18n.global.locale.value;
  i18n.global.locale.value = 'en';
  await router.push('/');
  const stop = initPageMetadata(router.currentRoute);
  try {
    expect(canonical()).toBe(location.origin + '/');
    expect(robots()).toBe('index, follow');

    await router.push('/plans/?first=business#fragment');
    expect(canonical()).toBe(location.origin + '/plans');
    expect(document.title).toBe('Compare plans · Platform');

    await router.push('/plans/business');
    setPlanMetadata({ code: 'business', name: 'Business' });
    await nextTick();
    expect(document.title).toBe('Business · Platform');
    expect(canonical()).toBe(location.origin + '/plans/business');
    expect(document.querySelector('meta[name=description]')?.getAttribute('content')).toContain(
      'Business',
    );
    i18n.global.locale.value = 'ru';
    await nextTick();
    expect(document.querySelector('meta[property="og:locale"]')?.getAttribute('content')).toBe(
      'ru_RU',
    );

    await router.push('/plans/missing');
    setPlanMetadata({ code: 'missing' });
    await nextTick();
    expect(robots()).toBe('noindex, nofollow');
    expect(canonical()).toBeUndefined();

    await router.push('/settings');
    expect(robots()).toBe('noindex, nofollow');
    expect(canonical()).toBeUndefined();
  } finally {
    stop();
    i18n.global.locale.value = previousLocale;
  }
});
