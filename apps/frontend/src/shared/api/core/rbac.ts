import { ApiResponseError } from '../errors';
import { isNullableString, isRecord } from '../guards';
import { coreAdminHttp } from './adminHttp';

interface CoreRbacEntry {
  id: string;
  code: string;
  name: string;
  description: string | null;
  isSystem: boolean;
  createdAt: string;
  updatedAt: string;
}

export interface CorePermission extends CoreRbacEntry {
  moduleId: string | null;
}

export interface CoreRole extends CoreRbacEntry {
  isProtected: boolean;
}

type Guard<T> = (value: unknown) => value is T;
type RolePermissions = { permissions: string[] };

function hasRbacFields(value: unknown): value is CoreRbacEntry & Record<string, unknown> {
  return (
    isRecord(value) &&
    [value.id, value.code, value.name, value.createdAt, value.updatedAt].every(
      (field) => typeof field === 'string' && field !== '',
    ) &&
    isNullableString(value.description) &&
    typeof value.isSystem === 'boolean'
  );
}

export function isPermission(value: unknown): value is CorePermission {
  return hasRbacFields(value) && isNullableString(value.moduleId);
}

export function isRole(value: unknown): value is CoreRole {
  return hasRbacFields(value) && typeof value.isProtected === 'boolean';
}

export function isRolePermissions(value: unknown): value is RolePermissions {
  return (
    isRecord(value) &&
    Array.isArray(value.permissions) &&
    value.permissions.every((code) => typeof code === 'string' && code !== '')
  );
}

async function listAll<T>(path: string, isItem: Guard<T>, signal?: AbortSignal): Promise<T[]> {
  const items: T[] = [];
  let total = 0;
  do {
    const offset = items.length;
    const query = `${path}?offset=${offset}&limit=100`;
    const page = await coreAdminHttp.get<unknown>(query, signal);
    if (
      !isRecord(page) ||
      !Array.isArray(page.items) ||
      !page.items.every(isItem) ||
      !isRecord(page.pagination) ||
      page.pagination.offset !== offset ||
      typeof page.pagination.total !== 'number' ||
      !Number.isSafeInteger(page.pagination.total) ||
      page.pagination.total < 0 ||
      (page.pagination.total > offset && page.items.length === 0)
    ) {
      throw new ApiResponseError(query);
    }
    total = page.pagination.total;
    items.push(...page.items);
  } while (items.length < total);
  return items;
}

const rolePermissionsPath = (roleId: string) =>
  `/core/roles/${encodeURIComponent(roleId)}/permissions`;

export const coreRbacApi = {
  listPermissions(signal?: AbortSignal): Promise<CorePermission[]> {
    return listAll('/core/permissions', isPermission, signal);
  },
  listRoles(signal?: AbortSignal): Promise<CoreRole[]> {
    return listAll('/core/roles', isRole, signal);
  },
  async getRolePermissions(roleId: string, signal?: AbortSignal): Promise<string[]> {
    const path = rolePermissionsPath(roleId);
    const result = await coreAdminHttp.get<unknown>(path, signal);
    if (!isRolePermissions(result)) throw new ApiResponseError(path);
    return result.permissions;
  },
  async setRolePermissions(
    roleId: string,
    permissions: string[],
    expectedPermissions: string[],
    signal?: AbortSignal,
  ): Promise<string[]> {
    const path = rolePermissionsPath(roleId);
    const result = await coreAdminHttp.put<unknown>(
      path,
      { permissions, expectedPermissions },
      signal,
    );
    if (!isRolePermissions(result)) throw new ApiResponseError(path);
    return result.permissions;
  },
};
