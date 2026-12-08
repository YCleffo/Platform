<script setup lang="ts">
import { ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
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
  { code: 'read:storage', label: 'Cloud Drive Read', desc: 'Read files and folder listings' },
  {
    code: 'manage:billing',
    label: 'Billing Operations',
    desc: 'Manage subscriptions, plans and invoices',
  },
  {
    code: 'education:read',
    label: 'Education Reader',
    desc: 'Read course catalog, enrollments and progress',
  },
  {
    code: 'entitlements.read',
    label: 'Entitlements Read',
    desc: 'Check customer license entitlements',
  },
  {
    code: 'usage.write',
    label: 'Usage Metering',
    desc: 'Push real-time usage consumption metrics',
  },
];

const form = ref({
  name: '',
  scopes: ['read:storage'] as string[],
  expiresInDays: 90,
});

function reset(): void {
  form.value = { name: '', scopes: ['read:storage'], expiresInDays: 90 };
}

function submit(): void {
  if (!form.value.name.trim()) return;
  emit('submit', {
    name: form.value.name.trim(),
    scopes: [...form.value.scopes],
    expiresInDays: Number(form.value.expiresInDays) || undefined,
  });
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
  >
    <form
      class="dev-settings__dialog-form"
      @submit.prevent="submit"
    >
      <AppInput
        id="dev-issue-key-name"
        v-model="form.name"
        :label="t('developer.keyName')"
        :placeholder="t('developer.keyNameExample')"
        required
      />

      <div class="dev-settings__scope-selector">
        <label class="dev-settings__field-label">{{ t('developer.scopes') }}</label>
        <div class="dev-settings__scope-list">
          <label
            v-for="scope in availableScopes"
            :key="scope.code"
            class="dev-settings__scope-checkbox"
          >
            <input
              v-model="form.scopes"
              type="checkbox"
              :value="scope.code"
            />
            <div class="dev-settings__scope-meta">
              <span class="dev-settings__scope-title">
                {{ scope.label }} (
                <code>{{ scope.code }}</code>
                )
              </span>
              <span class="dev-settings__scope-desc">{{ scope.desc }}</span>
            </div>
          </label>
        </div>
      </div>

      <div class="dev-settings__form-actions">
        <AppButton
          variant="secondary"
          @click="open = false"
        >
          {{ t('common.cancel') }}
        </AppButton>
        <AppButton
          leading-icon="plus"
          variant="primary"
          type="submit"
          :loading="busy"
          :disabled="!form.name.trim() || form.scopes.length === 0"
        >
          {{ t('admin.create') }}
        </AppButton>
      </div>
    </form>
  </AppDialog>
</template>

<style scoped>
.dev-settings__dialog-form {
  display: grid;
  gap: var(--space-16);
  padding: var(--space-16) 0;
}

.dev-settings__field-label {
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-emphasis-weight);
  color: var(--text-1);
}

.dev-settings__scope-selector {
  display: grid;
  gap: var(--space-8);
}

.dev-settings__scope-list {
  display: grid;
  gap: var(--space-8);
}

.dev-settings__scope-checkbox {
  display: flex;
  gap: var(--space-12);
  align-items: flex-start;
  padding: var(--space-8);
  border: 1px solid var(--border);
  border-radius: var(--radius-control-s);
  cursor: pointer;
}

.dev-settings__scope-checkbox input {
  margin-top: var(--space-4);
}

.dev-settings__scope-meta {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.dev-settings__scope-title {
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
}

.dev-settings__scope-desc {
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  color: var(--text-2);
}

.dev-settings__form-actions {
  display: flex;
  justify-content: flex-end;
  gap: var(--space-12);
  margin-top: var(--space-8);
}
</style>
