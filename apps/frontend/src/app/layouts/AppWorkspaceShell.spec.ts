import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { createPinia } from 'pinia';
import { h, ref } from 'vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import DriveHeader from '@/modules/storage/DriveHeader.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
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

async function render(desktop: boolean, content?: () => ReturnType<typeof h>) {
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
      { path: '/trash', name: 'trash', component },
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
    slots: content ? { default: content } : {},
    global: { plugins: [createPinia(), router, i18n] },
    props: { items: [], activeRoute: 'catalog', sessionAction: { kind: 'signOut' } },
  });
}

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('AppWorkspaceShell page identity', () => {
  it('leaves the current page marker to navigation when the logo links to this page', async () => {
    const wrapper = await render(false);
    try {
      const brand = wrapper.get('.app-brand-link');
      expect(brand.attributes('href')).toBe('/');
      expect(brand.attributes('aria-current')).toBe('false');
    } finally {
      wrapper.unmount();
    }
  });

  it.each([true, false])('keeps one live heading, summary and action (desktop %s)', async (desktop) => {
    const title = ref('Inbox');
    const count = ref(2);
    const wrapper = await render(desktop, () =>
      h(AppCollectionPage, { title: title.value }, {
        summary: () => h('span', { 'data-summary': '' }, String(count.value)),
        'header-actions': () => h('button', { 'data-action': '' }, 'Read'),
        default: () => h(AppPageHeader, { headingLevel: 2, title: 'Details' }),
      }),
    );
    try {
      await wrapper.setProps({ pageLabel: 'Section' });
      await flushPromises();
      expect(wrapper.get('.app-layout__section-title').text()).toBe('Inbox');
      expect(wrapper.findAll('h1')).toHaveLength(1);
      expect(wrapper.get('main h1').classes()).toContain('visually-hidden');
      expect(wrapper.get('main h2').classes()).not.toContain('visually-hidden');
      expect(wrapper.get('main [data-action]').text()).toBe('Read');
      expect(wrapper.findAll('[data-summary]')).toHaveLength(1);
      const host = desktop ? '.app-header' : 'main';
      expect(wrapper.get(host + ' [data-summary]').text()).toBe('2');
      title.value = 'Received';
      count.value = 3;
      await flushPromises();
      expect(wrapper.get('.app-layout__section-title').text()).toBe('Received');
      expect(wrapper.get('main h1').text()).toBe('Received');
      expect(wrapper.get(host + ' [data-summary]').text()).toBe('3');
    } finally {
      wrapper.unmount();
    }
  });

  it('publishes the Drive summary when the first server response arrives after mount', async () => {
    const size = ref<string | null>(null);
    const wrapper = await render(true, () =>
      h(DriveHeader, { fileCount: 0, sizeText: size.value, viewMode: 'grid', empty: true }),
    );
    try {
      await flushPromises();
      const summary = '.app-header [data-testid="drive-storage-summary"]';
      expect(wrapper.find(summary).exists()).toBe(false);
      size.value = '0 B';
      await flushPromises();
      expect(wrapper.get(summary).text()).toContain('0 B');
      size.value = null;
      await flushPromises();
      expect(wrapper.find(summary).exists()).toBe(false);
      size.value = '6 MB';
      await flushPromises();
      expect(wrapper.get(summary).text()).toContain('6 MB');
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps private conversation titles in the page', async () => {
    const wrapper = await render(true, () =>
      h(AppPageHeader, { title: 'Private room', keepTitleInPage: true }),
    );
    try {
      await wrapper.setProps({ pageLabel: 'Chats' });
      expect(wrapper.get('.app-layout__section-title').text()).toBe('Chats');
      expect(wrapper.get('main h1').classes()).not.toContain('visually-hidden');
    } finally {
      wrapper.unmount();
    }
  });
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
