import { describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import { Building2, LayoutGrid } from '@/shared/ui/icons';
import AppBottomNav, { type BottomNavItem } from './AppBottomNav.vue';
import { i18n } from '@/shared/i18n';

describe('AppBottomNav', () => {
  it('marks the active route and exposes a navigation landmark', async () => {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/', name: 'catalog', component: { template: '<div />' } },
        { path: '/cabinet', name: 'cabinet', component: { template: '<div />' } },
      ],
    });
    await router.push('/');
    await router.isReady();

    const wrapper = mount(AppBottomNav, {
      props: {
        items: [
          { label: 'Plans', icon: LayoutGrid, routeName: 'catalog' },
          { label: 'Cabinet', icon: Building2, routeName: 'cabinet', badge: 120 },
        ],
      },
      global: { plugins: [router, i18n] },
    });

    expect(wrapper.get('nav').attributes('aria-label')).toBe('Primary navigation');
    const links = wrapper.findAll('a');
    expect(links).toHaveLength(2);
    expect(links[0]?.attributes('aria-current')).toBe('page');
    expect(links[1]?.attributes('aria-current')).toBeUndefined();
    expect(links[1]?.attributes('aria-label')).toBe('Cabinet 99');
    expect(links[1]?.text().replace(/\s+/g, '')).toBe('Cabinet99');
    wrapper.unmount();
  });

  it('uses the route section for a nested page and respects history and item changes', async () => {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/', name: 'catalog', component: { template: '<div />' } },
        { path: '/cabinet', name: 'cabinet', component: { template: '<div />' } },
        {
          path: '/cabinet/detail',
          name: 'detail',
          meta: { primaryNavigation: 'cabinet' },
          component: { template: '<div />' },
        },
      ],
    });
    await router.push('/');
    const items = [
      { label: 'Plans', icon: LayoutGrid, routeName: 'catalog' },
      { label: 'Cabinet', icon: Building2, routeName: 'cabinet' },
    ];
    const wrapper = mount(AppBottomNav, { props: { items }, global: { plugins: [router, i18n] } });
    try {
      await router.push('/cabinet/detail');
      expect(wrapper.get('[aria-current="page"]').attributes('href')).toBe('/cabinet');
      await wrapper.setProps({ items: [{ ...items[0]!, label: 'Тарифы' }, items[1]!] });
      expect(wrapper.get('[aria-current="page"]').attributes('href')).toBe('/cabinet');
      router.back();
      await flushPromises();
      expect(wrapper.get('[aria-current="page"]').text()).toBe('Тарифы');
      router.forward();
      await flushPromises();
      expect(wrapper.get('[aria-current="page"]').attributes('href')).toBe('/cabinet');
    } finally {
      wrapper.unmount();
    }
  });

  it('measures a drag once and does not suppress a new deliberate click', async () => {
    const items = ['catalog', 'cabinet', 'settings'].map((routeName) => ({
      label: routeName,
      icon: LayoutGrid,
      routeName,
    }));
    const router = createRouter({
      history: createMemoryHistory(),
      routes: items.map(({ routeName }) => ({
        path: routeName === 'catalog' ? '/' : `/${routeName}`,
        name: routeName,
        component: { template: '<div />' },
      })),
    });
    await router.push('/cabinet');
    const wrapper = mount(AppBottomNav, {
      props: {
        items,
        onScrubEnd: async (destination: BottomNavItem | null, done: () => void) => {
          if (destination) await router.push({ name: destination.routeName });
          done();
        },
      },
      global: { plugins: [router, i18n] },
    });
    const nav = wrapper.get('nav');
    const list = wrapper.get('.app-bottom-nav__list').element;
    vi.spyOn(list, 'clientWidth', 'get').mockReturnValue(300);
    Object.defineProperty(nav.element, 'setPointerCapture', { value: vi.fn() });
    window.dispatchEvent(new Event('resize'));
    const drag = async (x: number) => {
      const pointer = { button: 0, pointerId: 1, isPrimary: true, clientY: 30 };
      await wrapper
        .get('[aria-current="page"]')
        .trigger('pointerdown', { ...pointer, clientX: 150 });
      await nav.trigger('pointermove', { ...pointer, clientX: x });
      expect(wrapper.emitted('scrub')?.at(-1)?.[0]).toMatchObject({ progress: expect.any(Number) });
      expect(router.currentRoute.value.name).toBe('cabinet');
      await nav.trigger('pointerup', { ...pointer, clientX: x });
      await flushPromises();
    };
    try {
      const pointer = { button: 0, pointerId: 1, isPrimary: true, clientY: 30 };
      await wrapper
        .get('[aria-current="page"]')
        .trigger('pointerdown', { ...pointer, clientX: 150 });
      await nav.trigger('pointermove', { ...pointer, clientX: 212 });
      await wrapper.setProps({ items: [items[1]!] });
      await nav.trigger('pointermove', { ...pointer, clientX: 250 });
      await nav.trigger('pointerup', { ...pointer, clientX: 250 });
      expect(wrapper.emitted('scrub-end')?.at(-1)?.[0]).toBeNull();
      expect(router.currentRoute.value.name).toBe('cabinet');
      await wrapper.setProps({ items });
      await drag(180);
      expect(router.currentRoute.value.name).toBe('cabinet');
      await drag(207);
      expect(router.currentRoute.value.name).toBe('settings');
      const catalog = wrapper.get('a[href="/"]');
      await catalog.trigger('click', { detail: 1 });
      await flushPromises();
      expect(router.currentRoute.value.name).toBe('settings');
      await catalog.trigger('pointerdown', {
        button: 0,
        pointerId: 2,
        isPrimary: true,
        clientX: 40,
      });
      await catalog.trigger('click', { detail: 1 });
      await flushPromises();
      expect(router.currentRoute.value.name).toBe('catalog');
    } finally {
      wrapper.unmount();
      vi.restoreAllMocks();
    }
  });
});
