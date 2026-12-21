import { inject, type InjectionKey } from 'vue';
import type { CommercialAuthApi } from '@/shared/api/commercial/auth';
import {
  useWorkspacePreference,
  createPreferenceStore,
  useAccountPreference,
} from '@/shared/composables/useWorkspacePreference';
import { operatorPreferencesApi } from './preferencesApi';
import { operatorEpoch, operatorIdentity } from './session';

export const workspaceAccountKey: InjectionKey<CommercialAuthApi> = Symbol(
  'operatorWorkspaceAccount',
);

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
  if (inject(workspaceAccountKey, null)) return useWorkspacePreference(key, decode);
  return useAccountPreference(useOperatorPreferences(), operatorEpoch, key, decode, () =>
    operatorIdentity.value ? null : undefined,
  );
}
