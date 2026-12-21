import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { createMemoryHistory } from 'vue-router';
import { createAppRouter } from '@/app/router';
import { useAuthStore } from '@/core/auth/authStore';
import { beginSession, endSession } from '@/core/auth/session';
import { i18n } from '@/shared/i18n';
import AppLayout from './AppLayout.vue';
import AppWorkspaceShell from './AppWorkspaceShell.vue';
import { LayoutGrid } from '@/shared/ui/icons';

afterEach(() => {
  endSession();
  vi.unstubAllGlobals();
});

function touch(target: Element, type: string, x: number, y: number, id = 1): void {
  const point = { clientX: x, clientY: y, identifier: id };
  const event = new Event(type, { bubbles: true });
  Object.defineProperties(event, {
    touches: { value: type === 'touchend' || type === 'touchcancel' ? [] : [point] },
    changedTouches: { value: [point] },
  });
  target.dispatchEvent(event);
}

describe('primary navigation', () => {
  it('keeps the current page and its unsaved data when another tab pins a nested link', async () => {
    const pinia = createPinia();
    setActivePinia(pinia);
    beginSession('access-user');
    useAuthStore().status = 'authenticated';
    const router = createAppRouter(createMemoryHistory());
    await router.push('/settings/shortcuts');
    const page = (routeName: string) => ({ routeName, icon: LayoutGrid, label: routeName });
    const wrapper = mount(AppWorkspaceShell, {
      props: {
        items: [page('settings')],
        activeRoute: 'settings',
        groups: [{ key: 'extra', title: 'Extra', links: [page('settings-shortcuts')] }],
      },
      slots: { default: '<input id="unsaved" />' },
      global: { plugins: [pinia, router, i18n], stubs: { Teleport: true } },
    });
    try {
      const field = wrapper.get<HTMLInputElement>('#unsaved');
      await field.setValue('work in progress');
      window.dispatchEvent(new StorageEvent('storage', {
        key: 'platform.bottomNav.v1.site.guest',
        newValue: '["settings-shortcuts","settings"]',
      }));
      await flushPromises();
      expect(wrapper.get('.app-bottom-nav [aria-current]').attributes('href')).toBe('/settings/shortcuts');
      expect(wrapper.get('#unsaved').element).toBe(field.element);
      expect(field.element.value).toBe('work in progress');
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps exactly the current section active when leaving the root catalog', async () => {
    vi.stubGlobal('matchMedia', (query: string) => ({
      matches: query === '(min-width: 768px)',
      addEventListener() {},
      removeEventListener() {},
    }));
    const pinia = createPinia();
    setActivePinia(pinia);
    beginSession('access-user');
    useAuthStore().status = 'authenticated';
    const router = createAppRouter(createMemoryHistory());
    await router.push('/');
    const wrapper = mount(AppLayout, {
      global: { plugins: [pinia, router, i18n], stubs: { RouterView: true, Teleport: true } },
    });
    try {
      const sidebar = wrapper.get('.app-workspace-sidebar');
      const toggle = sidebar.get('.app-workspace-sidebar__toggle');
      await toggle.trigger('click');
      expect(toggle.attributes('aria-expanded')).toBe('false');
      for (const path of [
        '/',
        '/cabinet',
        '/settings',
        '/settings/security',
        '/accounts/018f0000-0000-7000-8000-000000000001/members',
        '/?from=security',
      ]) {
        await router.push(path);
        const expected = path.startsWith('/settings')
          ? '/settings'
          : path.startsWith('/accounts/')
            ? '/cabinet'
            : path.split('?')[0];
        for (const selector of [
          '.app-workspace-sidebar__nav a[aria-current="page"]',
          '.app-bottom-nav__link--active',
        ]) {
          const active = wrapper.findAll(selector);
          expect(active).toHaveLength(1);
          expect(active[0]?.attributes('href')).toBe(expected);
          expect(active[0]?.attributes('aria-current')).toBe('page');
        }
        expect(wrapper.find('.app-workspace-sidebar__nav .router-link-active').exists()).toBe(
          false,
        );
        expect(
          wrapper
            .find('header a[href="/cabinet"], header a[href="/settings"], header a[href="/plans"]')
            .exists(),
        ).toBe(false);
        expect(wrapper.find('.app-header nav').exists()).toBe(false);
        expect(wrapper.get('.app-workspace-sidebar').element).toBe(sidebar.element);
        expect(toggle.attributes('aria-expanded')).toBe('false');
      }
      await toggle.trigger('click');
      expect(toggle.attributes('aria-expanded')).toBe('true');
    } finally {
      wrapper.unmount();
    }
  });

  it('switches sections only for an intentional swipe on the mobile page surface', async () => {
    vi.stubGlobal('innerWidth', 393);
    vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
    const pinia = createPinia();
    setActivePinia(pinia);
    beginSession('access-user');
    useAuthStore().status = 'authenticated';
    const router = createAppRouter(createMemoryHistory());
    await router.push('/');
    const wrapper = mount(AppLayout, {
      attachTo: document.body,
      global: { plugins: [pinia, router, i18n], stubs: { RouterView: true } },
    });
    const main = wrapper.get('main').element;
    const scroll = document.createElement('div');
    scroll.style.overflowX = 'auto';
    Object.defineProperties(scroll, { scrollWidth: { value: 500 }, clientWidth: { value: 200 } });
    const dialog = document.createElement('div');
    dialog.setAttribute('role', 'dialog');
    const slider = document.createElement('input');
    slider.type = 'range';
    main.append(scroll, dialog, slider);
    try {
      for (const nested of [scroll, dialog, slider]) {
        touch(nested, 'touchstart', 220, 100);
        touch(nested, 'touchend', 120, 100);
      }
      touch(main, 'touchstart', 382, 100);
      touch(main, 'touchend', 220, 100);
      touch(main, 'touchstart', 220, 100);
      touch(main, 'touchmove', 218, 141);
      touch(main, 'touchend', 120, 141);
      touch(main, 'touchstart', 220, 100);
      touch(main, 'touchcancel', 120, 100);
      touch(main, 'touchend', 120, 100);
      await flushPromises();
      expect(router.currentRoute.value.path).toBe('/');

      // Query-only navigation preserves the mounted route, but must cancel a stale drag.
      touch(main, 'touchstart', 220, 100);
      touch(main, 'touchmove', 160, 108);
      await flushPromises();
      expect(wrapper.get('.app-layout__route').classes()).toContain('app-layout__route--scrubbing');
      await router.replace('/?page=2');
      await flushPromises();
      expect(wrapper.get('.app-layout__route').classes()).not.toContain('app-layout__route--scrubbing');
      expect(wrapper.get<HTMLElement>('.app-layout__page').element.style.getPropertyValue('--page-scrub-offset')).toBe('0px');
      touch(main, 'touchend', 120, 108);
      await flushPromises();
      expect(router.currentRoute.value.fullPath).toBe('/?page=2');

      touch(main, 'touchstart', 220, 100);
      touch(main, 'touchmove', 160, 108);
      await flushPromises();
      expect(router.currentRoute.value.path).toBe('/');
      expect(wrapper.get('.app-layout__route').classes()).toContain('app-layout__route--scrubbing');
      touch(main, 'touchend', 120, 108);
      await flushPromises();
      expect(router.currentRoute.value.path).toBe('/cabinet');
    } finally {
      wrapper.unmount();
    }
  });
});
