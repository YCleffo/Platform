import {
  createPreferenceStore,
  useAccountPreference,
} from '@/shared/composables/useWorkspacePreference';
import { operatorPreferencesApi } from './preferencesApi';
import { operatorEpoch, operatorIdentity } from './session';

const useOperatorPreferences = createPreferenceStore('operatorPreferences', operatorEpoch, {
  async read(_organization, signal) {
    return operatorPreferencesApi.read(signal);
  },
  save(_organization, key, value, signal) {
    return operatorPreferencesApi.save(key, value, signal);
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
