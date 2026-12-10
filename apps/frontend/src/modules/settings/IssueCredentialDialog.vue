<script setup lang="ts">
import { ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import type { IssueCredentialInput } from './useServiceCredentials';

const open = defineModel<boolean>({ required: true });

const props = withDefaults(
  defineProps<{
    busy?: boolean;
    resetToken?: number;
  }>(),
  { busy: false, resetToken: 0 },
);

const emit = defineEmits<{
  submit: [input: IssueCredentialInput];
}>();

const { t } = useI18n();

const availableScopes = [
  { code: 'read:storage', key: 'storage' },
  { code: 'manage:billing', key: 'billing' },
  { code: 'education:read', key: 'education' },
  { code: 'entitlements.read', key: 'entitlements' },
  { code: 'usage.write', key: 'usage' },
] as const;

const form = ref({
  name: '',
  scopes: ['read:storage'] as string[],
  expiresInDays: 90,
});

function reset(): void {
  form.value = { name: '', scopes: ['read:storage'], expiresInDays: 90 };
}

function submit(): void {
  if (props.busy || !form.value.name.trim() || !form.value.scopes.length) return;
  emit('submit', {
    name: form.value.name.trim(),
    scopes: [...form.value.scopes],
    expiresInDays: Number(form.value.expiresInDays) || undefined,
  });
}

function setScope(code: string, selected: boolean): void {
  const scopes = new Set(form.value.scopes);
  if (selected) scopes.add(code);
  else scopes.delete(code);
  form.value.scopes = [...scopes];
}

watch(
  () => props.resetToken,
  () => reset(),
);
</script>

<template>
  <AppDialog
    v-model="open"
    :title="t('developer.createKey')"
    :persistent="busy"
    :confirm-close="
      Boolean(form.name || form.scopes.length !== 1 || form.scopes[0] !== 'read:storage')
    "
  >
    <template #default="{ requestClose }">
      <AppFormPage
        width="full"
        :submitting="busy"
        :submit-disabled="!form.name.trim() || form.scopes.length === 0"
        :submit-label="t('admin.create')"
        @submit="submit"
        @cancel="requestClose"
      >
        <AppInput
          id="dev-issue-key-name"
          v-model="form.name"
          :label="t('developer.keyName')"
          :placeholder="t('developer.keyNameExample')"
          :disabled="busy"
          required
        />

        <fieldset class="dev-settings__scope-list">
          <legend>{{ t('developer.scopes') }}</legend>
          <AppCheckbox
            v-for="scope in availableScopes"
            :id="`dev-issue-scope-${scope.key}`"
            :key="scope.code"
            :label="`${t(`developer.scopeOptions.${scope.key}Title`)} (${scope.code})`"
            :description="t(`developer.scopeOptions.${scope.key}Description`)"
            :model-value="form.scopes.includes(scope.code)"
            :disabled="busy"
            @update:model-value="setScope(scope.code, $event)"
          />
        </fieldset>
      </AppFormPage>
    </template>
  </AppDialog>
</template>

<style scoped>
.dev-settings__scope-list {
  display: grid;
  gap: var(--space-8);
  min-width: 0;
  padding: 0;
  margin: 0;
  border: 0;
}

.dev-settings__scope-list legend {
  color: var(--text-1);
  margin-block-end: var(--space-8);
}
</style>
