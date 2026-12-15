import { ApiResponseError } from '@/shared/api/errors';
import { isRecord } from '@/shared/api/guards';
import { operatorHttp } from './session';

const path = '/me/interface-preferences';

export const operatorPreferencesApi = {
  async read(signal?: AbortSignal) {
    const response = await operatorHttp.get<unknown>(path, { signal });
    if (!isRecord(response) || !isRecord(response.preferences)) throw new ApiResponseError(path);
    return Object.entries(response.preferences);
  },
  save(key: string, value: unknown, signal?: AbortSignal) {
    return operatorHttp.put(path, { key, value }, { signal });
  },
};
