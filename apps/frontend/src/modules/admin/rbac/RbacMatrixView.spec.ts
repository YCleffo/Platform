import { mockContentWidth } from '@/test/contentWidth';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { ApiError, NetworkError } from '@/shared/api/errors';
import { i18n } from '@/shared/i18n';
import RbacMatrixView from './RbacMatrixView.vue';
import { coreRbacApi, type CoreRole, type CorePermission } from '@/shared/api/core/rbac';
import OperationDialog from '../workbench/OperationDialog.vue';

const auth = vi.hoisted(() => ({ can: vi.fn((_permission: string) => true) }));
vi.mock('@/core/admin/adminAuthStore', () => ({ useAdminAuthStore: () => auth }));

vi.mock('@/shared/api/core/rbac', () => ({
  coreRbacApi: {
    listRoles: vi.fn(),
    listPermissions: vi.fn(),
    getRolePermissions: vi.fn(),
    setRolePermissions: vi.fn(),
  },
}));

vi.mock('@/shared/composables/useToast', () => ({
  useToast: () => ({
    success: vi.fn(),
    error: vi.fn(),
    info: vi.fn(),
  }),
}));

describe('RbacMatrixView', () => {
  const roles: CoreRole[] = [
    {
      id: 'role-superadmin',
      code: 'superadmin',
      name: 'Super Administrator',
      description: 'System superadmin role',
      isSystem: true,
      isProtected: true,
      createdAt: '2026-11-20T00:00:00Z',
      updatedAt: '2026-11-20T00:00:00Z',
    },
    {
      id: 'role-developer',
      code: 'developer',
      name: 'Platform Developer',
      description: 'Platform developer role',
      isSystem: false,
      isProtected: false,
      createdAt: '2026-11-21T00:00:00Z',
      updatedAt: '2026-11-21T00:00:00Z',
    },
  ];

  const permissions: CorePermission[] = [
    {
      id: 'perm-1',
      code: 'core.organizations.manage',
      name: 'Manage Organizations',
      moduleId: 'module-core',
      description: 'Create and modify organizations',
      isSystem: true,
      createdAt: '2026-11-20T00:00:00Z',
      updatedAt: '2026-11-20T00:00:00Z',
    },
    {
      id: 'perm-2',
      code: 'platform.files.manage',
      name: 'Manage Cloud Drive Files',
      moduleId: null,
      description: 'Upload and delete drive files',
      isSystem: true,
      createdAt: '2026-11-20T00:00:00Z',
      updatedAt: '2026-11-20T00:00:00Z',
    },
  ];

  beforeEach(() => {
    vi.clearAllMocks();
    auth.can.mockReset();
    vi.mocked(coreRbacApi.listRoles).mockResolvedValue(structuredClone(roles));
    vi.mocked(coreRbacApi.listPermissions).mockResolvedValue(structuredClone(permissions));
    vi.mocked(coreRbacApi.getRolePermissions).mockImplementation(async (roleId) =>
      roleId === 'role-superadmin'
        ? ['core.organizations.manage', 'platform.files.manage']
        : ['platform.files.manage'],
    );
  });

  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('uses one role at a time on phones, with permissions searchable and editable at the same API', async () => {
    mockContentWidth('.rbac-matrix', 390);
    vi.stubGlobal('matchMedia', (media: string) => ({
      media,
      matches: true,
      addEventListener() {},
      removeEventListener() {},
    }));
    vi.mocked(coreRbacApi.setRolePermissions).mockResolvedValue([
      'platform.files.manage',
      'core.organizations.manage',
    ]);
    const wrapper = mount(RbacMatrixView, {
      attachTo: document.body,
      global: { plugins: [i18n] },
    });
    try {
      await flushPromises();
      expect(wrapper.find('table').exists()).toBe(false);
      expect(wrapper.findAll<HTMLInputElement>('input[type="checkbox"]')).toHaveLength(2);
      expect(
        wrapper
          .findAll<HTMLInputElement>('input[type="checkbox"]')
          .every((checkbox) => checkbox.element.disabled),
      ).toBe(true);

      await wrapper.get('#rbac-mobile-role').trigger('click');
      await flushPromises();
      const developer = [
        ...document.body.querySelectorAll<HTMLElement>('[role="menuitem"], [role="menuitemradio"]'),
      ].find((item) => item.textContent?.includes('Platform Developer'));
      expect(developer).toBeDefined();
      developer?.click();
      await flushPromises();
      await wrapper.get('#rbac-permission-search').setValue('Organizations');
      await flushPromises();
      const controls = wrapper.findAll<HTMLInputElement>('input[type="checkbox"]');
      expect(controls).toHaveLength(1);
      expect(controls[0]?.element.disabled).toBe(false);
      await controls[0]?.setValue(true);
      await flushPromises();
      expect(coreRbacApi.setRolePermissions).toHaveBeenCalledExactlyOnceWith(
        'role-developer',
        ['platform.files.manage', 'core.organizations.manage'],
        ['platform.files.manage'],
        expect.any(AbortSignal),
      );
      expect(coreRbacApi.listPermissions).toHaveBeenCalledTimes(1);
    } finally {
      wrapper.unmount();
    }
  });

  it('offers creation or refresh without filters and keeps a failed search editable', async () => {
    vi.mocked(coreRbacApi.listRoles).mockResolvedValueOnce([]);
    const wrapper = mount(RbacMatrixView, { global: { plugins: [i18n] } });
    try {
      await flushPromises();
      expect(wrapper.find('#rbac-permission-search, table').exists()).toBe(false);
      const actions = wrapper.get('.app-empty__action');
      expect(actions.text()).toContain(i18n.global.t('admin.createRole'));
      await actions.get(`[aria-label="${i18n.global.t('common.refresh')}"]`).trigger('click');
      await flushPromises();
      expect(coreRbacApi.listRoles).toHaveBeenCalledTimes(2);
      await wrapper.get('#rbac-permission-search').setValue('missing permission');
      expect(wrapper.find('#rbac-permission-search').exists()).toBe(true);
      expect(wrapper.get('.app-empty__title').text()).toBe(i18n.global.t('workbench.noMatches'));
      await wrapper.get('.app-empty__action button').trigger('click');
      expect(wrapper.get('table').text()).toContain('Manage Organizations');
    } finally {
      wrapper.unmount();
    }
  });

  it('renders matrix with roles and permission categories', async () => {
    const wrapper = mount(RbacMatrixView, {
      global: { plugins: [i18n] },
    });
    await flushPromises();

    expect(wrapper.text()).toContain('Super Administrator');
    expect(wrapper.text()).toContain('Platform Developer');
    expect(wrapper.text()).toContain('Manage Organizations');
    expect(wrapper.text()).toContain('Manage Cloud Drive Files');
  });

  it('retries a failed read and restores the keyboard-scrollable matrix', async () => {
    vi.mocked(coreRbacApi.listRoles).mockRejectedValueOnce(new Error('Temporary read failure'));
    const wrapper = mount(RbacMatrixView, {
      global: { plugins: [i18n] },
    });
    await flushPromises();

    const error = wrapper.get('.app-error');
    expect(error.attributes('role')).toBe('alert');
    await error.get('button').trigger('click');
    await flushPromises();

    expect(coreRbacApi.listRoles).toHaveBeenCalledTimes(2);
    expect(coreRbacApi.listPermissions).toHaveBeenCalledTimes(2);
    expect(wrapper.find('.app-error').exists()).toBe(false);
    const region = wrapper.get('[role="region"][tabindex="0"]');
    expect(region.attributes('aria-label')).toBe(i18n.global.t('admin.rbacMatrixTitle'));
    expect(region.get('table').text()).toContain('Platform Developer');
    wrapper.unmount();
  });

  it('disables checkbox for system roles', async () => {
    const wrapper = mount(RbacMatrixView, {
      global: { plugins: [i18n] },
    });
    await flushPromises();

    const checkboxes = wrapper.findAll<HTMLInputElement>('input[type="checkbox"]');
    // First role is superadmin (system), so its checkboxes must be disabled
    expect(checkboxes.length).toBe(4);
    expect(checkboxes[0]?.attributes('disabled')).toBeDefined();
  });

  it('toggles permission for custom role and calls setRolePermissions', async () => {
    vi.mocked(coreRbacApi.setRolePermissions).mockResolvedValueOnce(['platform.files.manage']);

    const wrapper = mount(RbacMatrixView, {
      global: { plugins: [i18n] },
    });
    await flushPromises();

    const checkboxes = wrapper.findAll<HTMLInputElement>('input[type="checkbox"]');
    // Checkbox for custom developer role on perm-1 (currently false)
    const devPerm1Checkbox = checkboxes[1];
    expect(devPerm1Checkbox?.attributes('disabled')).toBeUndefined();

    await devPerm1Checkbox?.setValue(true);
    await flushPromises();

    expect(coreRbacApi.setRolePermissions).toHaveBeenCalledWith(
      'role-developer',
      expect.arrayContaining(['platform.files.manage', 'core.organizations.manage']),
      ['platform.files.manage'],
      expect.any(AbortSignal),
    );
    expect(devPerm1Checkbox?.element.checked).toBe(false);
  });

  it('disambiguates role names and reloads a conflicting edit without reapplying stale permissions', async () => {
    vi.mocked(coreRbacApi.listRoles).mockResolvedValueOnce(
      roles.map((role) => ({ ...role, name: 'Editor' })),
    );
    vi.mocked(coreRbacApi.setRolePermissions).mockRejectedValueOnce(
      new ApiError(409, 'rbac_conflict', 'conflict'),
    );
    const wrapper = mount(RbacMatrixView, { global: { plugins: [i18n] } });
    try {
      await flushPromises();
      expect(wrapper.text()).toContain('Editor (developer)');
      expect(wrapper.text()).toContain('Editor (superadmin)');
      vi.mocked(coreRbacApi.getRolePermissions).mockResolvedValue([]);
      await wrapper.findAll<HTMLInputElement>('input[type="checkbox"]')[1]!.setValue(true);
      await flushPromises();
      expect(coreRbacApi.setRolePermissions).toHaveBeenCalledTimes(1);
      expect(coreRbacApi.listRoles).toHaveBeenCalledTimes(1);
      expect(coreRbacApi.getRolePermissions).toHaveBeenCalledTimes(3);
      expect(coreRbacApi.getRolePermissions).toHaveBeenLastCalledWith(
        'role-developer',
        expect.any(AbortSignal),
      );
      const boxes = wrapper.findAll<HTMLInputElement>('input[type="checkbox"]');
      expect(boxes.map((box) => box.element.checked)).toEqual([true, false, true, false]);
    } finally {
      wrapper.unmount();
    }
  });

  it.each([
    new NetworkError(),
    new ApiError(408, 'timed_out', ''),
    new ApiError(503, 'unavailable', ''),
  ])('reads the affected role before allowing another write after %s', async (failure) => {
    vi.mocked(coreRbacApi.setRolePermissions).mockRejectedValueOnce(failure);
    const wrapper = mount(RbacMatrixView, { global: { plugins: [i18n] } });
    try {
      await flushPromises();
      vi.mocked(coreRbacApi.getRolePermissions).mockResolvedValueOnce([
        'core.organizations.manage',
      ]);
      const boxes = wrapper.findAll<HTMLInputElement>('input[type="checkbox"]');
      await boxes[1]!.setValue(true);
      await flushPromises();
      expect(coreRbacApi.setRolePermissions).toHaveBeenCalledTimes(1);
      expect(coreRbacApi.getRolePermissions).toHaveBeenLastCalledWith(
        'role-developer',
        expect.any(AbortSignal),
      );
      expect(boxes.map((box) => box.element.checked)).toEqual([true, true, true, false]);
      vi.mocked(coreRbacApi.setRolePermissions).mockResolvedValueOnce([]);
      await boxes[1]!.setValue(false);
      await flushPromises();
      expect(coreRbacApi.setRolePermissions).toHaveBeenLastCalledWith(
        'role-developer',
        [],
        ['core.organizations.manage'],
        expect.any(AbortSignal),
      );
    } finally {
      wrapper.unmount();
    }
  });

  it('blocks further writes when both saving and reading the affected role fail', async () => {
    vi.mocked(coreRbacApi.setRolePermissions).mockRejectedValueOnce(new NetworkError());
    const wrapper = mount(RbacMatrixView, { global: { plugins: [i18n] } });
    try {
      await flushPromises();
      vi.mocked(coreRbacApi.getRolePermissions).mockRejectedValueOnce(new NetworkError());
      await wrapper.findAll<HTMLInputElement>('input[type="checkbox"]')[1]!.setValue(true);
      await flushPromises();
      expect(wrapper.find('[role="alert"]').exists()).toBe(true);
      expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false);
      expect(coreRbacApi.setRolePermissions).toHaveBeenCalledTimes(1);
    } finally {
      wrapper.unmount();
    }
  });

  it('does not load or edit role permissions without the server management permission', async () => {
    auth.can.mockImplementation((permission) => permission === 'core.rbac.read');
    const wrapper = mount(RbacMatrixView, { global: { plugins: [i18n] } });
    try {
      await flushPromises();
      expect(wrapper.get('[role="alert"]').text()).toContain(i18n.global.t('workbench.noAccess'));
      expect(wrapper.find('table').exists()).toBe(false);
      expect(wrapper.findComponent(OperationDialog).exists()).toBe(false);
      expect(coreRbacApi.listRoles).not.toHaveBeenCalled();
      expect(coreRbacApi.getRolePermissions).not.toHaveBeenCalled();
    } finally {
      wrapper.unmount();
    }
  });

  it('opens the shared role creation operation and reloads after success', async () => {
    const wrapper = mount(RbacMatrixView, { global: { plugins: [i18n] } });
    try {
      await flushPromises();
      await wrapper
        .get(`button[aria-label="${i18n.global.t('admin.createRole')}"]`)
        .trigger('click');
      const dialog = wrapper.getComponent(OperationDialog);
      expect(dialog.props('modelValue')).toBe(true);
      expect(dialog.props('operation')).toMatchObject({ key: 'role.create', path: '/core/roles' });
      dialog.vm.$emit('done');
      await flushPromises();
      expect(coreRbacApi.listRoles).toHaveBeenCalledTimes(2);
    } finally {
      wrapper.unmount();
    }
  });
});
