import { afterEach, expect, it } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { defineComponent, h, nextTick, shallowRef } from 'vue';
import {
  createMemoryHistory,
  createRouter,
  RouterView,
  type RouteLocationNormalizedLoaded,
} from 'vue-router';
import { applyPlatformBranding } from '@/shared/branding';
import { i18n } from '@/shared/i18n';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppLayout from './layouts/AppLayout.vue';
import EducationPortalLayout from '@/modules/education/EducationPortalLayout.vue';
import SettingsLayout from '@/modules/settings/SettingsLayout.vue';
import DriveHeader from '@/modules/storage/DriveHeader.vue';
import { initPageMetadata, setPlanMetadata } from './pageMetadata';

afterEach(() => {
  setPlanMetadata();
  applyPlatformBranding({ name: 'Platform', favicon: null });
});

it('publishes primary headings from workspace, settings and portal route layouts', async () => {
  const retained = shallowRef<RouteLocationNormalizedLoaded>();
  const blank = defineComponent({ render: () => h('section') });
  const heading = (title: string, headingLevel: 1 | 2 = 1) =>
    defineComponent({ render: () => h(AppPageHeader, { title, headingLevel }) });
  const portal = defineComponent({
    render: () =>
      h(
        EducationPortalLayout,
        {
          mainId: 'portal-main',
          sidebarId: 'student',
          home: '/school/documents',
          items: [],
          groups: [],
          activeRoute: 'portal',
          label: 'Education',
          contextReady: true,
        },
        {
          default: () => [
            h(RouterView, { key: 'current' }),
            ...(retained.value ? [h(RouterView, { key: 'outgoing', route: retained.value })] : []),
          ],
        },
      ),
  });
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      {
        path: '/',
        component: AppLayout,
        children: [
          { path: '', name: 'catalog', component: heading('Catalog heading') },
          {
            path: 'drive',
            name: 'drive',
            component: defineComponent({
              render: () => h(DriveHeader, { viewMode: 'list', fileCount: 0, sizeText: '0 B' }),
            }),
          },
          {
            path: 'settings',
            component: SettingsLayout,
            children: [
              { path: '', name: 'settings', component: blank },
              { path: 'shortcuts', name: 'settings-shortcuts', component: blank },
              { path: 'appearance', name: 'settings-appearance', component: blank },
              { path: 'navigation', name: 'settings-navigation', component: blank },
            ],
          },
          {
            path: '/school',
            component: portal,
            meta: { interfaceScope: 'student' },
            children: [
              {
                path: 'documents',
                name: 'student-documents',
                component: heading('Student documents'),
              },
              {
                path: 'activity',
                name: 'student-activity',
                component: heading('Recent activity', 2),
              },
            ],
          },
        ],
      },
    ],
  });
  await router.push('/drive');
  const stop = initPageMetadata(router.currentRoute);
  const wrapper = mount(RouterView, {
    global: {
      plugins: [createPinia(), router, i18n],
      stubs: { RouterLink: true, AppNavLink: true, Teleport: true },
    },
  });
  try {
    await flushPromises();
    const driveTitle = i18n.global.t('drive.title');
    expect(wrapper.get('h1').text()).toBe(driveTitle);
    expect(wrapper.findAll('main h1')).toHaveLength(1);
    expect(wrapper.get('.app-layout__section-title').text()).toBe(driveTitle);
    expect(wrapper.get('h1').classes()).toContain('visually-hidden');
    expect(wrapper.get('h1').attributes('aria-hidden')).toBeUndefined();
    expect(wrapper.findAll('[data-testid="drive-storage-summary"]')).toHaveLength(1);
    expect(document.title).toBe(`${driveTitle} · Platform`);

    await router.push('/settings/shortcuts');
    await flushPromises();
    const shortcutTitle = i18n.global.t('shortcuts.title');
    expect(wrapper.get('h1').classes()).toContain('visually-hidden');
    expect(wrapper.get('.app-layout__section-title').text()).toBe(shortcutTitle);
    expect(wrapper.find('[data-testid="drive-storage-summary"]').exists()).toBe(false);
    expect(document.title).toBe(`${shortcutTitle} · Platform`);
    await router.push('/settings/appearance');
    await flushPromises();
    expect(document.title).toBe(`${i18n.global.t('appearance.appearance')} · Platform`);

    await router.push('/school/documents');
    await flushPromises();
    expect(document.title).toBe('Student documents · Platform');
    retained.value = router.currentRoute.value;
    await flushPromises();
    await router.push('/school/activity');
    await flushPromises();
    expect(wrapper.get('h1').text()).toBe('Student documents');
    expect(wrapper.get('.app-header').text()).not.toContain('Student documents');
    expect(wrapper.findAll('h2').map((heading) => heading.text())).toContain('Recent activity');
    expect(document.title).toBe('Platform');

    await router.push('/');
    await flushPromises();
    expect(wrapper.get('h1').text()).toBe('Catalog heading');
    expect(document.title).toBe('Platform');
  } finally {
    wrapper.unmount();
    stop();
  }
});

it('updates canonical URLs, translated metadata and indexing after navigation', async () => {
  const component = { template: '<main />' };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', name: 'catalog', component },
      { path: '/platform', name: 'platform', component },
      { path: '/plans', name: 'plans', component },
      { path: '/plans/:code', name: 'plan-detail', component },
      { path: '/settings', name: 'settings', component },
      { path: '/search', name: 'search', component },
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

    await router.push('/platform?source=example#tour');
    expect(canonical()).toBe(location.origin + '/platform');
    expect(robots()).toBe('index, follow');
    expect(document.title).toBe('Shared workspace · Platform');
    expect(document.querySelector('meta[property="og:description"]')?.getAttribute('content')).toBe(
      i18n.global.t('platform.description'),
    );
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

    await router.push('/search?q=fixture');
    expect(document.title).toBe(`${i18n.global.t('workspace.searchTitle')} · Platform`);
    expect(robots()).toBe('noindex, nofollow');
    expect(canonical()).toBeUndefined();
  } finally {
    stop();
    i18n.global.locale.value = previousLocale;
  }
});
