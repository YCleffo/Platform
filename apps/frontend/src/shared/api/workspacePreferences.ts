import { ApiResponseError } from '@/shared/api/errors';
import { isRecord } from '@/shared/api/guards';

export interface WorkspacePreferences {
  preferences: Record<string, unknown>;
  items: { key: string; value: unknown; organizationId: string | null; updatedAt: string }[];
}

export function readPreferences(data: unknown, organizationId: string | null): WorkspacePreferences {
  if (
    !isRecord(data) ||
    (!isRecord(data.preferences) && !Array.isArray(data.preferences)) ||
    !Array.isArray(data.items) ||
    !data.items.every(
      (item) =>
        isRecord(item) &&
        typeof item.key === 'string' &&
        'value' in item &&
        (item.organizationId === null || item.organizationId === organizationId) &&
        typeof item.updatedAt === 'string',
    )
  )
    throw new ApiResponseError('/workspace/preferences');
  // PHP serializes an empty map or consecutive numeric keys as a JSON array.
  return { preferences: { ...data.preferences }, items: data.items };
}
