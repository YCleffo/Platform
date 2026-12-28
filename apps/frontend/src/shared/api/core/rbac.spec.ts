import { beforeEach, describe, expect, it, vi } from 'vitest';
import { coreRbacApi, isPermission, isRole } from './rbac';
import { coreAdminHttp } from './adminHttp';
import { ApiResponseError } from '../errors';

vi.mock('./adminHttp', () => ({ coreAdminHttp: { get: vi.fn(), put: vi.fn() } }));

describe('coreRbacApi', () => {
  beforeEach(() => {
    vi.resetAllMocks();
  });

  const role = {
    id: 'role-1',
    code: 'security_officer',
    name: 'Security Officer',
    description: null,
    isSystem: false,
    isProtected: false,
    createdAt: '2026-11-23T00:00:00Z',
    updatedAt: '2026-11-23T00:00:00Z',
  };
  const permission = {
    id: 'perm-1',
    code: 'core.rbac.manage',
    name: 'Manage roles',
    description: null,
    isSystem: true,
    moduleId: null,
    createdAt: role.createdAt,
    updatedAt: role.updatedAt,
  };

  it('accepts Core role and permission records and validates their distinct fields', () => {
    expect(isRole(role)).toBe(true);
    expect(isRole({ ...role, isSystem: 'not-bool' })).toBe(false);
    expect(isRole({ ...role, isProtected: undefined })).toBe(false);
    expect(isPermission(permission)).toBe(true);
    expect(isPermission({ ...permission, moduleId: 123 })).toBe(false);
    expect(isPermission(null)).toBe(false);
  });

  it('reads all pages for the role and permission matrix', async () => {
    const roles = Array.from({ length: 100 }, (_, index) => ({ ...role, id: `role-${index + 1}` }));
    const remaining = { ...role, id: 'role-101' };
    vi.mocked(coreAdminHttp.get)
      .mockResolvedValueOnce({ items: roles, pagination: { limit: 100, offset: 0, total: 101 } })
      .mockResolvedValueOnce({
        items: [remaining],
        pagination: { limit: 100, offset: 100, total: 101 },
      })
      .mockResolvedValueOnce({
        items: [permission],
        pagination: { limit: 100, offset: 0, total: 1 },
      });
    const { signal } = new AbortController();
    await expect(coreRbacApi.listRoles(signal)).resolves.toEqual([...roles, remaining]);
    await expect(coreRbacApi.listPermissions(signal)).resolves.toEqual([permission]);
    expect(coreAdminHttp.get).toHaveBeenNthCalledWith(1, '/core/roles?offset=0&limit=100', signal);
    expect(coreAdminHttp.get).toHaveBeenNthCalledWith(
      2,
      '/core/roles?offset=100&limit=100',
      signal,
    );
    expect(coreAdminHttp.get).toHaveBeenNthCalledWith(
      3,
      '/core/permissions?offset=0&limit=100',
      signal,
    );
  });

  it('rejects malformed records and stops when pagination cannot advance', async () => {
    vi.mocked(coreAdminHttp.get)
      .mockResolvedValueOnce({ items: [{ invalid: true }], pagination: { offset: 0, total: 1 } })
      .mockResolvedValueOnce({ items: [], pagination: { offset: 0, total: 1 } });
    await expect(coreRbacApi.listRoles()).rejects.toThrow(ApiResponseError);
    await expect(coreRbacApi.listPermissions()).rejects.toThrow(ApiResponseError);
    expect(coreAdminHttp.get).toHaveBeenCalledTimes(2);
  });

  it('reads and replaces permissions through the role-permissions endpoint', async () => {
    const { signal } = new AbortController();
    vi.mocked(coreAdminHttp.get).mockResolvedValueOnce({ permissions: [permission.code] });
    vi.mocked(coreAdminHttp.put)
      .mockResolvedValueOnce({ permissions: [] })
      .mockResolvedValueOnce({ permissions: [123] });
    await expect(coreRbacApi.getRolePermissions(role.id, signal)).resolves.toEqual([
      permission.code,
    ]);
    await expect(
      coreRbacApi.setRolePermissions(role.id, [], [permission.code], signal),
    ).resolves.toEqual([]);
    await expect(coreRbacApi.setRolePermissions(role.id, [permission.code], [])).rejects.toThrow(
      ApiResponseError,
    );
    expect(coreAdminHttp.get).toHaveBeenCalledWith('/core/roles/role-1/permissions', signal);
    expect(coreAdminHttp.put).toHaveBeenNthCalledWith(
      1,
      '/core/roles/role-1/permissions',
      { permissions: [], expectedPermissions: [permission.code] },
      signal,
    );
  });
});
