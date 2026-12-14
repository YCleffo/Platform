import { ApiResponseError } from '@/shared/api/errors';
import { isRecord } from '@/shared/api/guards';
import {
  createPreferenceStore,
  useAccountPreference,
} from '@/shared/composables/useWorkspacePreference';
import { operatorEpoch, operatorHttp, operatorIdentity } from './session';

const path = '/me/interface-preferences';
const useOperatorPreferences = createPreferenceStore('operatorPreferences', operatorEpoch, {
  async read(_organization, signal) {
    const response = await operatorHttp.get<unknown>(path, { signal });
    if (!isRecord(response) || !isRecord(response.preferences)) throw new ApiResponseError(path);
    return Object.entries(response.preferences);
  },
  save(_organization, key, value, signal) {
    return operatorHttp.put(path, { key, value }, { signal });
  },
});

export function useOperatorPreference<T>(
  key: () => string | undefined,
  decode: (value: unknown) => T,
) {
  return useAccountPreference(useOperatorPreferences(), operatorEpoch, key, decode, () =>
    operatorIdentity.value ? null : undefined,
  );
}
