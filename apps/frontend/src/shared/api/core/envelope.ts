import { ApiResponseError } from '@/shared/api/errors';

/** Core answers with `{ status: 'success', data }`; an empty response has no envelope. */
export function coreData<T>(payload: unknown, path: string): T {
  if (payload === undefined) return undefined as T;
  if (
    typeof payload !== 'object' ||
    payload === null ||
    (payload as { status?: unknown }).status !== 'success'
  )
    throw new ApiResponseError(path);
  return (payload as { data?: unknown }).data as T;
}
