import { coreAdminHttp } from './adminHttp';
import { ApiResponseError } from '../errors';
import { isRecord } from '../guards';
import { readPreferences } from '../workspacePreferences';

export const organizationSortKeys = ['name', 'code', 'createdAt'] as const;
export type OrganizationSortKey = (typeof organizationSortKeys)[number];

export function isOrganizationSortKey(key: string): key is OrganizationSortKey {
  return organizationSortKeys.some((entry) => entry === key);
}

interface OrganizationPageOptions {
  limit: number;
  offset: number;
  search?: string;
  sort?: { key: OrganizationSortKey; direction: 'asc' | 'desc' };
}

type OrganizationPageRequest =
  OrganizationPageOptions | { restorePreferences: true; search?: string };

export function organizationPagePath(path: string, options: OrganizationPageOptions): string {
  const search = new URLSearchParams({
    limit: String(options.limit),
    offset: String(options.offset),
  });
  if (options.search) search.set('q', options.search);
  if (options.sort) {
    search.set('sort', options.sort.key);
    search.set('direction', options.sort.direction);
  }
  return `${path}?${search}`;
}

export async function loadOrganizationPage(
  resource: string,
  options: OrganizationPageRequest,
  signal?: AbortSignal,
) {
  const restore = 'restorePreferences' in options;
  const restoredQuery = new URLSearchParams({ restorePreferences: '1' });
  if (restore && options.search) {
    restoredQuery.set('q', options.search);
    restoredQuery.set('offset', '0');
  }
  const path = restore ? `${resource}?${restoredQuery}` : organizationPagePath(resource, options);
  const value = await coreAdminHttp.get<unknown>(path, signal);
  if (
    !isRecord(value) ||
    !isRecord(value.pagination) ||
    !Array.isArray(value.items) ||
    !value.items.every(isRecord) ||
    typeof value.pagination.limit !== 'number' ||
    !Number.isSafeInteger(value.pagination.limit) ||
    value.pagination.limit < 1 ||
    value.pagination.limit > 100 ||
    value.items.length > value.pagination.limit ||
    typeof value.pagination.offset !== 'number' ||
    !Number.isSafeInteger(value.pagination.offset) ||
    value.pagination.offset < 0 ||
    (!restore &&
      (value.pagination.limit !== options.limit || value.pagination.offset !== options.offset)) ||
    typeof value.pagination.total !== 'number' ||
    !Number.isSafeInteger(value.pagination.total) ||
    value.pagination.total < value.items.length
  )
    throw new ApiResponseError(path);
  return {
    items: value.items,
    total: value.pagination.total,
    offset: value.pagination.offset,
    workspacePreferences: restore ? readPreferences(value.workspacePreferences, null) : undefined,
  };
}
