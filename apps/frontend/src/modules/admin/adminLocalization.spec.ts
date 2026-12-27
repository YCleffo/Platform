import { createPinia } from 'pinia';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { createMemoryHistory, createRouter } from 'vue-router';
import en from '@/shared/i18n/messages/en';
import ru from '@/shared/i18n/messages/ru';
import AdminRbacView from './AdminRbacView.vue';
import ConfigFlagsPanel from './configuration/ConfigFlagsPanel.vue';
import AdminSettingsView from './AdminSettingsView.vue';
import AdminPrivacyView from './AdminPrivacyView.vue';
import AdminResourcePageView from './AdminResourcePageView.vue';

const auth = vi.hoisted(() => ({ can: vi.fn((_permission: string) => true) }));
vi.mock('./adminCache', () => ({
  peekAdminCache: () => undefined,
  cachedAdminGet: vi.fn(async () => ({ items: [], total: 0 })),
}));
vi.mock('@/shared/api/core/adminHttp', () => ({
  coreAdminHttp: {
    get: vi.fn(async () => ({
      items: [
        { id: '01900000-0000-7000-8000-000000000001', label: 'Fixture account', status: 'active' },
      ],
      total: 1,
    })),
  },
}));
vi.mock('@/core/admin/adminAuthStore', () => ({ useAdminAuthStore: () => auth }));
vi.mock('@/shared/api/core/configuration', async (original) => ({
  ...(await original<typeof import('@/shared/api/core/configuration')>()),
  coreConfiguration: {
    settings: vi.fn(async () => []),
    flags: vi.fn(async () => ({
      items: [
        { code: 'external.code', enabled: true, config: {}, rolloutPercent: 100, moduleCode: null },
        { code: 'chat.calls', enabled: true, config: {}, rolloutPercent: 100, moduleCode: null },
      ],
      knownCodes: ['chat.calls'],
    })),
    modules: vi.fn(async () => []),
  },
}));

const wrappers: VueWrapper[] = [];
const translations = () => createI18n({ legacy: false, locale: 'en', messages: { en, ru } });
afterEach(() => {
  for (const wrapper of wrappers.splice(0)) wrapper.unmount();
  auth.can.mockReset();
});

describe('admin locale changes without remounting', () => {
  it('updates RBAC tabs and toolbar actions in both directions', async () => {
    const i18n = translations();
    const wrapper = mount(AdminRbacView, {
      attachTo: document.body,
      global: { plugins: [createPinia(), i18n] },
    });
    wrappers.push(wrapper);
    const more = wrapper.get(
      `.admin-resource__controls [aria-label="${en.dataTable.moreControls}"]`,
    );
    expect(wrapper.find('.admin-resource .app-page-header__actions').exists()).toBe(false);
    expect(more.attributes('aria-haspopup')).toBe('menu');
    await more.trigger('click');
    await flushPromises();
    const command = (id: string) => document.body.querySelector(`[data-menu-id="${id}"]`);
    const assign = command('role.assign');
    expect(wrapper.get('[role="tablist"]').text()).toContain(en.admin.permissions);
    expect(assign?.textContent?.trim()).toBe(en.admin.assignRole);

    i18n.global.locale.value = 'ru';
    await nextTick();
    expect(wrapper.get('[role="tablist"]').text()).toContain(ru.admin.permissions);
    expect(more.attributes('aria-label')).toBe(ru.dataTable.moreControls);
    expect(assign?.textContent?.trim()).toBe(ru.admin.assignRole);
    expect(command('role.assign')).toBe(assign);

    i18n.global.locale.value = 'en';
    await nextTick();
    expect(command('role.revoke')?.textContent?.trim()).toBe(en.admin.revokeRole);
    (assign as HTMLElement).click();
    await flushPromises();
    expect(document.body.querySelector('[role="dialog"]')?.textContent).toContain(
      en.admin.assignRole,
    );
    expect(document.body.querySelector('#wb-ack')).toBeInstanceOf(HTMLInputElement);
  });

  it('keeps the RBAC collection and row details accessible without management permission', async () => {
    auth.can.mockImplementation((permission) => permission === 'core.rbac.read');
    const wrapper = mount(AdminRbacView, {
      attachTo: document.body,
      global: { plugins: [createPinia(), translations()] },
    });
    wrappers.push(wrapper);
    await flushPromises();
    expect(wrapper.find(`[aria-label="${en.dataTable.moreControls}"]`).exists()).toBe(false);
    expect(wrapper.find(`[aria-label="${en.admin.create}"]`).exists()).toBe(false);
    expect(wrapper.find(`[aria-label="${en.configuration.refresh}"]`).exists()).toBe(true);
    await wrapper.get('tbody [aria-haspopup="menu"]').trigger('click');
    expect(document.body.querySelector('[role="menu"]')?.textContent).toContain(
      en.admin.viewRecord,
    );
    expect(document.body.querySelector('[data-menu-id="role.update"]')).toBeNull();
  });

  it('warns about unrecognized saved and draft codes while allowing an external flag', async () => {
    const i18n = translations();
    const wrapper = mount(ConfigFlagsPanel, {
      attachTo: document.body,
      global: { plugins: [createPinia(), i18n] },
    });
    wrappers.push(wrapper);
    await flushPromises();
    expect(wrapper.text()).toContain('external.code');
    expect(wrapper.text().split(en.configuration.unknownFlag).length).toBe(2);
    await wrapper.get(`button[aria-label="${en.configuration.addFlag}"]`).trigger('click');
    await flushPromises();
    const code = document.querySelector<HTMLInputElement>('#config-flag-code')!;
    const change = async (value: string) => {
      code.value = value;
      code.dispatchEvent(new Event('input', { bubbles: true }));
      await nextTick();
    };
    await change('third.party');
    expect(code.getAttribute('aria-describedby')).toContain('config-flag-code-hint');
    expect(document.querySelector('#config-flag-code-hint')?.textContent).toContain(
      en.configuration.unknownFlag,
    );
    expect(code.getAttribute('aria-invalid')).not.toBe('true');
    i18n.global.locale.value = 'ru';
    await nextTick();
    expect(document.querySelector('#config-flag-code-hint')?.textContent).toContain(
      ru.configuration.unknownFlag,
    );
    await change('chat.calls');
    expect(document.querySelector('#config-flag-code-hint')).toBeNull();
  });

  it('updates settings tab titles and actions', async () => {
    const i18n = translations();
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/settings', component: AdminSettingsView }],
    });
    await router.push('/settings');
    const wrapper = mount(AdminSettingsView, {
      global: { plugins: [createPinia(), i18n, router] },
    });
    wrappers.push(wrapper);
    const add = wrapper.get(`button[aria-label="${en.configuration.addSetting}"]`);
    expect(add.text()).toBe('');
    i18n.global.locale.value = 'ru';
    await nextTick();
    expect(add.attributes('aria-label')).toBe(ru.configuration.addSetting);
    expect(wrapper.get('[role="tablist"]').text()).toContain(ru.admin.featureFlags);
  });

  it('updates privacy tabs and advanced operation labels', async () => {
    const i18n = translations();
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/privacy', component: AdminPrivacyView }],
    });
    await router.push('/privacy');
    const wrapper = mount(AdminPrivacyView, {
      global: { plugins: [createPinia(), i18n, router], stubs: { PrivacyOperatorRequests: true } },
    });
    wrappers.push(wrapper);
    await wrapper.get('[role="tablist"]').findAll('button')[2]!.trigger('click');
    await flushPromises();
    expect(router.currentRoute.value.query.tab).toBe('advanced');
    expect(wrapper.text()).toContain(en.admin.getErasureCase);
    i18n.global.locale.value = 'ru';
    await nextTick();
    expect(wrapper.text()).toContain(ru.admin.getErasureCase);
    expect(wrapper.text()).not.toContain(en.admin.getErasureCase);
    expect(wrapper.get('[role="tablist"]').text()).toContain(ru.admin.advancedPrivacy);
  });

  it('updates action labels on a resource selected from route metadata', async () => {
    const i18n = translations();
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        {
          path: '/accounts',
          component: AdminResourcePageView,
          meta: { adminResource: 'accounts' },
        },
      ],
    });
    await router.push('/accounts');
    const wrapper = mount(AdminResourcePageView, {
      attachTo: document.body,
      global: { plugins: [createPinia(), i18n, router] },
    });
    wrappers.push(wrapper);
    await flushPromises();
    expect(wrapper.find('.app-page-header__actions').exists()).toBe(false);
    await wrapper.get('tbody button[aria-haspopup="menu"]').trigger('click');
    await flushPromises();
    const menuText = () => document.body.querySelector('[role="menu"]')?.textContent;
    expect(menuText()).toContain(en.admin.accountRoles);
    i18n.global.locale.value = 'ru';
    await nextTick();
    expect(menuText()).toContain(ru.admin.accountRoles);
    expect(menuText()).toContain(ru.admin.assignRole);
  });
});
