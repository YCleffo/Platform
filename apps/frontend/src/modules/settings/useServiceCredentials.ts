import { onScopeDispose, ref, watch, type ComputedRef } from 'vue';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import {
  coreServiceCredentialsApi,
  type IssuedServiceCredential,
  type ServiceCredentialSummary,
} from '@/shared/api/core/serviceCredentials';

export type IssueCredentialInput = {
  name: string;
  scopes: string[];
  expiresInDays?: number;
};

export function useServiceCredentials(accountId: ComputedRef<string>) {
  const credentials = ref<ServiceCredentialSummary[]>([]);
  const loading = ref(true);
  const error = ref('');
  const saving = ref(false);
  const newlyIssuedSecret = ref<IssuedServiceCredential | null>(null);

  let generation = 0;

  async function load(): Promise<void> {
    const account = accountId.value;
    if (!account) {
      loading.value = false;
      error.value = '';
      return;
    }
    const current = ++generation;
    loading.value = true;
    error.value = '';
    try {
      const items = await coreServiceCredentialsApi.list(account);
      if (current === generation) credentials.value = items;
    } catch (caught) {
      if (current === generation) {
        error.value = resolveErrorMessage(caught);
      }
    } finally {
      if (current === generation) loading.value = false;
    }
  }

  async function issue(input: IssueCredentialInput): Promise<IssuedServiceCredential> {
    saving.value = true;
    try {
      const created = await coreServiceCredentialsApi.issue(accountId.value, input);
      credentials.value.unshift(created);
      newlyIssuedSecret.value = created;
      return created;
    } finally {
      saving.value = false;
    }
  }

  async function rotate(
    credential: ServiceCredentialSummary,
    gracePeriodHours: number,
  ): Promise<IssuedServiceCredential> {
    saving.value = true;
    try {
      const rotated = await coreServiceCredentialsApi.rotate(accountId.value, credential.id, {
        gracePeriodHours,
      });
      const index = credentials.value.findIndex((item) => item.id === credential.id);
      if (index !== -1) credentials.value[index] = rotated;
      newlyIssuedSecret.value = rotated;
      return rotated;
    } finally {
      saving.value = false;
    }
  }

  async function revoke(credential: ServiceCredentialSummary): Promise<void> {
    saving.value = true;
    try {
      await coreServiceCredentialsApi.revoke(accountId.value, credential.id);
      const target = credentials.value.find((item) => item.id === credential.id);
      if (target) target.status = 'revoked';
    } finally {
      saving.value = false;
    }
  }

  function clearSecret(): void {
    newlyIssuedSecret.value = null;
  }

  watch(
    accountId,
    () => {
      credentials.value = [];
      newlyIssuedSecret.value = null;
      void load();
    },
    { immediate: true },
  );

  onScopeDispose(() => {
    generation++;
  });

  return {
    credentials,
    loading,
    error,
    saving,
    newlyIssuedSecret,
    load,
    issue,
    rotate,
    revoke,
    clearSecret,
  };
}
