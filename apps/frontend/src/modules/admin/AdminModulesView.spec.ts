import { createPinia } from 'pinia';
import { DOMWrapper, flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/shared/api/errors';
import { coreConfiguration, type CoreModule } from '@/shared/api/core/configuration';
import { i18n } from '@/shared/i18n';
import AdminModulesView from './AdminModulesView.vue';

const permissions = vi.hoisted(() => new Set<string>());
vi.mock('@/core/admin/adminAuthStore', () => ({
  useAdminAuthStore: () => ({ can: (permission: string) => permissions.has(permission) }),
}));
vi.mock('@/shared/api/core/configuration', () => ({
  coreConfiguration: { modules: vi.fn(), module: vi.fn(), setModule: vi.fn() },
}));

const education: CoreModule = {
  id: 'education',
  code: 'education',
  name: 'Education',
  description: 'Classroom tools',
  version: '1.0.0',
  settingsSchemaVersion: 1,
  enabled: false,
  installedAt: '2026-12-01T00:00:00Z',
  enabledAt: null,
  disabledAt: null,
};
const storage = { ...education, id: 'storage', code: 'storage', name: 'Storage', enabled: true };

function open() {
  return mount(AdminModulesView, {
    attachTo: document.body,
    global: { plugins: [createPinia(), i18n], stubs: { ConfigSettingsPanel: true } },
  });
}

beforeEach(() => {
  vi.resetAllMocks();
  permissions.clear();
  permissions.add('core.modules.read');
  vi.mocked(coreConfiguration.modules).mockResolvedValue([education, storage]);
  vi.mocked(coreConfiguration.module).mockResolvedValue(education);
});

describe('admin modules directory', () => {
  it('uses the common table, filter and row actions for the module detail', async () => {
    const wrapper = open();
    try {
      await flushPromises();
      expect(wrapper.findAll('table tbody [data-row-key]')).toHaveLength(2);
      const search = wrapper.get('#config-module-search');
      await search.setValue('  EDUCATION  ');
      expect(wrapper.find('[data-row-key="storage"]').exists()).toBe(false);
      await wrapper.get('[data-row-key="education"] [data-context-trigger]').trigger('click');
      await new DOMWrapper(document.body)
        .get('[role="menuitem"][data-menu-id="open"]')
        .trigger('click');
      await flushPromises();
      expect(coreConfiguration.module).toHaveBeenCalledExactlyOnceWith('education');
      expect(wrapper.get('h1').text()).toBe('Education');
      expect(wrapper.text()).toContain('Classroom tools');
      expect(wrapper.findAll('button').some((button) => button.text() === 'Enable module')).toBe(
        false,
      );
      expect(wrapper.get('[data-page-back]').text()).toBe('All modules');
      await wrapper.get('[data-page-back]').trigger('click');
      expect(wrapper.get<HTMLInputElement>('#config-module-search').element.value).toBe(
        '  EDUCATION  ',
      );
    } finally {
      wrapper.unmount();
    }
  });

  it('requires acknowledgement before changing the lifecycle', async () => {
    permissions.add('core.modules.manage');
    vi.mocked(coreConfiguration.setModule).mockResolvedValue({ ...education, enabled: true });
    const wrapper = open();
    const body = new DOMWrapper(document.body);
    try {
      await flushPromises();
      await wrapper.get('[data-row-key="education"] [data-context-trigger]').trigger('click');
      await body.get('[role="menuitem"][data-menu-id="open"]').trigger('click');
      await flushPromises();
      await wrapper
        .findAll('button')
        .find((button) => button.text() === 'Enable module')!
        .trigger('click');
      const dialog = body.get('[role="dialog"]');
      const confirm = () =>
        dialog.findAll<HTMLButtonElement>('button').find((button) => button.text() === 'Confirm')!;
      expect(confirm().element.disabled).toBe(true);
      expect(coreConfiguration.setModule).not.toHaveBeenCalled();
      const acknowledgement = dialog.get<HTMLInputElement>('#config-module-ack');
      expect(acknowledgement.element.disabled).toBe(false);
      await acknowledgement.setValue(true);
      await flushPromises();
      expect(acknowledgement.element.checked).toBe(true);
      expect(confirm().element.disabled).toBe(false);
      await confirm().trigger('click');
      await flushPromises();
      expect(coreConfiguration.setModule).toHaveBeenCalledExactlyOnceWith('education', true);
      expect(body.find('[role="dialog"]').exists()).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });

  it('blocks an unauthorized read and displays a server denial instead of a directory', async () => {
    permissions.clear();
    const unauthorized = open();
    await flushPromises();
    expect(coreConfiguration.modules).not.toHaveBeenCalled();
    expect(unauthorized.find('table, #config-module-search').exists()).toBe(false);
    unauthorized.unmount();

    permissions.add('core.modules.read');
    vi.mocked(coreConfiguration.modules).mockRejectedValueOnce(
      new ApiError(403, 'forbidden', 'Forbidden'),
    );
    const denied = open();
    try {
      await flushPromises();
      expect(denied.get('[role="alert"]').text()).toContain('Access denied');
      expect(denied.find('table, #config-module-search').exists()).toBe(false);
    } finally {
      denied.unmount();
    }
  });
});
