import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { createPinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import { i18n } from '@/shared/i18n';
import { useCoreAccountSettings } from '@/core/admin/accountSettingsStore';
import { coreAdminSession } from '@/core/admin/session';
import { workspaceApi } from '@/shared/api/workspaceApi';
import { useAppearance } from '@/app/appearance';
import AppWorkspaceShell from './AppWorkspaceShell.vue';

const auth = vi.hoisted(() => ({
  isAuthenticated: true,
  displayName: 'Fixture Person',
  profile: { avatarBase64: 'YWJj' },
}));
vi.mock('@/core/admin/adminAuthStore', () => ({ useAdminAuthStore: () => auth }));

async function render(desktop: boolean) {
  vi.stubGlobal('matchMedia', (query: string) => ({
    matches: desktop && query === '(min-width: 768px)',
    addEventListener() {},
    removeEventListener() {},
  }));
  const component = { template: '<div />' };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', name: 'catalog', component },
      { path: '/admin/profile', name: 'admin-profile', component },
      { path: '/admin/security', name: 'admin-security', component },
      { path: '/settings/appearance', name: 'settings-appearance', component },
      { path: '/login', name: 'login', component },
      { path: '/admin/profile/preferences', name: 'admin-profile-preferences', component },
      { path: '/admin/login', name: 'admin-login', component },
    ],
  });
  await router.push('/');
  return mount(AppWorkspaceShell, {
    attachTo: document.body,
    global: { plugins: [createPinia(), router, i18n], stubs: { SiteContextMenu: true } },
    props: { items: [], activeRoute: 'catalog', sessionAction: { kind: 'signOut' } },
  });
}

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('AppWorkspaceShell account controls', () => {
  it('restores the Core sidebar from account preferences and saves its toggle', async () => {
    const token = vi.spyOn(coreAdminSession, 'accessToken').mockReturnValue('fixture');
    const wrapper = await render(true);
    const loadAccountSettings = vi
      .spyOn(useCoreAccountSettings(), 'load')
      .mockRejectedValue(new Error('Unavailable'));
    const key = 'shell.admin.sidebar.collapsed';
    const saved = {
      preferences: {},
      items: [{ key, value: true, organizationId: null, updatedAt: '2026-12-14' }],
    };
    const read = vi.spyOn(workspaceApi, 'getPreferences').mockResolvedValue(saved);
    const write = vi
      .spyOn(workspaceApi, 'updatePreferences')
      .mockResolvedValue({ preferences: {}, items: [] });
    try {
      await wrapper.setProps({
        showCoreProfile: true,
        sidebar: { id: 'admin', label: 'Admin', home: '/', groups: [] },
      });
      await flushPromises();
      const button = wrapper.get('.app-workspace-sidebar__toggle');
      expect(button.attributes('aria-expanded')).toBe('false');
      await button.trigger('click');
      await flushPromises();
      expect(button.attributes('aria-expanded')).toBe('true');
      expect(write).toHaveBeenCalledExactlyOnceWith(
        { key, value: false, scope: 'global' },
        null,
        expect.any(AbortSignal),
      );
    } finally {
      wrapper.unmount();
      token.mockRestore();
      loadAccountSettings.mockRestore();
      read.mockRestore();
      write.mockRestore();
    }
  });

  it('uses the account avatar, device preferences, and the caller’s session action on desktop', async () => {
    const wrapper = await render(true);
    vi.spyOn(useCoreAccountSettings(), 'load').mockRejectedValue(new Error('Unavailable'));
    try {
      await wrapper.setProps({ showCoreProfile: true });
      const profile = wrapper.get('header [data-shell-profile]');
      expect(profile.attributes('aria-label')).toContain('Fixture Person');
      expect(profile.get('img').attributes('src')).toBe('data:image/jpeg;base64,YWJj');
      expect(wrapper.find('header a[href="/settings/appearance"]').exists()).toBe(false);
      await profile.trigger('click');
      await flushPromises();
      expect(profile.attributes('aria-expanded')).toBe('true');
      const card = document.querySelector('[role="menu"]')!;
      expect(card.querySelector('a[href="/admin/profile"]')).toBeTruthy();
      expect(card.querySelector('a[href="/admin/security"]')?.textContent).toContain('Security');
      expect(card.querySelector('a[href="/settings/appearance"]')).toBeTruthy();
      const add = card.querySelector('a[href="/admin/login"]')!;
      expect(add.getAttribute('target')).toBe('_blank');
      expect(add.getAttribute('rel')).toContain('noopener');
      for (const action of ['locale', 'theme', 'switch-account']) {
        expect(card.querySelector(`[data-menu-id="${action}"]`)).toBeTruthy();
      }
      card.querySelector<HTMLElement>('[data-menu-id="logout"]')!.click();
      await flushPromises();
      expect(wrapper.emitted('signOut')).toHaveLength(1);
      await wrapper.setProps({
        showCoreProfile: false,
        sessionAction: { kind: 'signIn', to: { name: 'login' } },
      });
      expect(wrapper.find('[data-testid="logout"]').exists()).toBe(false);
      expect(wrapper.find('header a[href="/login"]').exists()).toBe(true);
    } finally {
      wrapper.unmount();
    }
  });

  it('closes the mobile menu when requesting its workspace’s sign-out', async () => {
    const wrapper = await render(false);
    try {
      await wrapper.setProps({ sessionAction: { kind: 'signOut', label: 'Workspace sign-out' } });
      const toggle = wrapper.get('[aria-haspopup="dialog"]');
      expect(wrapper.find('[data-testid="logout"]').exists()).toBe(false);
      await toggle.trigger('click');
      expect(toggle.attributes('aria-expanded')).toBe('true');
      const menu = wrapper.get('[role="dialog"]');
      expect(menu.get('a[href="/settings/appearance"]').text()).toBe(
        i18n.global.t('nav.interfaceSettings'),
      );
      const signOut = menu
        .findAll('button')
        .find((button) => button.text() === 'Workspace sign-out');
      expect(signOut).toBeDefined();
      await signOut!.trigger('click');
      await flushPromises();
      expect(wrapper.emitted('signOut')).toHaveLength(1);
      expect(toggle.attributes('aria-expanded')).toBe('false');
    } finally {
      wrapper.unmount();
    }
  });

  it('uses the Core account’s motion policy only in a Core account workspace', async () => {
    const wrapper = await render(true);
    const settings = useCoreAccountSettings();
    const load = vi
      .spyOn(settings, 'load')
      .mockResolvedValue({} as Awaited<ReturnType<typeof settings.load>>);
    try {
      expect(load).not.toHaveBeenCalled();
      await wrapper.setProps({ showCoreProfile: true });
      expect(load).toHaveBeenCalledTimes(1);
      settings.value = {
        settings: { interface: { animations: false, transparency: false } },
      } as NonNullable<typeof settings.value>;
      const { reducedMotion, transparencyRestricted } = useAppearance();
      expect(reducedMotion.value).toBe(true);
      expect(transparencyRestricted.value).toBe(true);
      await wrapper.setProps({ showCoreProfile: false });
      expect(reducedMotion.value).toBe(false);
      expect(transparencyRestricted.value).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });
});
