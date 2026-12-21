<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import type { Passkey, PasskeyApi } from '@/shared/webauthn';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { createPasskey, passkeyAvailability } from '@/shared/webauthn';
import { formatDateTime } from '@/shared/formatting/date';
import { useSessionOperation } from '@/shared/composables/useSessionOperation';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppMetadataList, { type AppMetadataItem } from '@/shared/ui/surfaces/AppMetadataList.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppFormDialog from '@/shared/ui/overlays/AppFormDialog.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
const { t, locale } = useI18n();
const props = defineProps<{ api: PasskeyApi; epoch: number; showTitle?: boolean }>();
const emit = defineEmits<{ confirmIdentity: [] }>();
const reads = useSessionOperation(() => props.epoch);
const actions = useSessionOperation(() => props.epoch);
const items = ref<Passkey[] | null>(null);
const loading = ref(false);
const busy = ref(false);
const saving = ref(false);
const readError = ref<unknown>(null);
const error = ref<unknown>(null);
const success = ref('');
const edit = ref<'create' | 'rename' | null>(null);
const selected = ref<Passkey | null>(null);
const revoke = ref<Passkey | null>(null);
const label = ref('');
let controller: AbortController | null = null;
const support = passkeyAvailability();
const message = computed(() => (error.value === null ? '' : resolveErrorMessage(error.value)));
const loadMessage = computed(() => (readError.value ? resolveErrorMessage(readError.value) : ''));
const recent = computed(
  () =>
    error.value instanceof ApiError &&
    ['auth.recent_required', 'recent_authentication_required', 'recent_mfa_required'].includes(
      error.value.code,
    ),
);
const editOpen = computed({
  get: () => edit.value !== null,
  set: (value) => {
    if (!value) cancel();
  },
});
const revokeOpen = computed({
  get: () => revoke.value !== null,
  set: (value) => {
    if (!value) revoke.value = null;
  },
});
function name(key: Passkey): string {
  return key.label || t('coreCredentials.unnamed');
}
function passkeyDates(key: Passkey): AppMetadataItem[] {
  return [
    { label: t('coreCredentials.createdAt'), value: formatDateTime(key.createdAt, locale.value) },
    {
      label: t('coreCredentials.lastUsed'),
      value: key.lastUsedAt
        ? formatDateTime(key.lastUsedAt, locale.value)
        : t('coreCredentials.neverUsed'),
    },
  ];
}
async function load(): Promise<void> {
  const request = reads.begin();
  loading.value = true;
  readError.value = null;
  try {
    const result = await props.api.passkeys();
    if (reads.current(request)) items.value = result;
  } catch (caught) {
    if (reads.current(request)) readError.value = caught;
  } finally {
    if (reads.current(request)) loading.value = false;
  }
}
function cancel(): void {
  actions.begin();
  controller?.abort();
  controller = null;
  busy.value = false;
  saving.value = false;
  edit.value = null;
  label.value = '';
  selected.value = null;
}
function open(mode: 'create' | 'rename', key: Passkey | null = null): void {
  cancel();
  error.value = null;
  success.value = '';
  edit.value = mode;
  selected.value = key;
  label.value = key?.label ?? '';
}
function outcomeUnknown(caught: unknown): boolean {
  return !(caught instanceof ApiError) || caught.status >= 500;
}
async function save(): Promise<void> {
  if (busy.value || edit.value === null) return;
  const mode = edit.value;
  const key = selected.value;
  const title = label.value.trim() || null;
  const request = actions.begin();
  controller = new AbortController();
  const signal = controller.signal;
  busy.value = true;
  error.value = null;
  success.value = '';
  try {
    if (mode === 'create') {
      const options = await props.api.registrationOptions();
      if (!actions.current(request) || signal.aborted) return;
      const credential = await createPasskey(options, signal);
      if (!actions.current(request) || signal.aborted) return;
      saving.value = true;
      await props.api.registerPasskey(credential, title);
    } else if (key) {
      saving.value = true;
      await props.api.renamePasskey(key.id, title);
    }
    if (!actions.current(request)) return;
    edit.value = null;
    selected.value = null;
    label.value = '';
    success.value = mode === 'create' ? 'coreCredentials.created' : 'coreCredentials.renamed';
    await load();
  } catch (caught) {
    if (actions.current(request)) {
      error.value = caught;
      if (saving.value && outcomeUnknown(caught)) {
        // The request may have committed. Read the authoritative list before offering another write.
        edit.value = null;
        selected.value = null;
        label.value = '';
        items.value = null;
        await load();
      } else if (recent.value) edit.value = null;
    }
  } finally {
    if (actions.current(request)) {
      busy.value = false;
      saving.value = false;
      controller = null;
    }
  }
}
async function remove(): Promise<void> {
  if (busy.value || !revoke.value) return;
  const request = actions.begin();
  busy.value = true;
  error.value = null;
  success.value = '';
  try {
    await props.api.revokePasskey(revoke.value.id);
    if (!actions.current(request)) return;
    revoke.value = null;
    success.value = 'coreCredentials.revoked';
    await load();
  } catch (caught) {
    if (actions.current(request)) {
      error.value = caught;
      if (
        recent.value ||
        outcomeUnknown(caught) ||
        (caught instanceof ApiError && caught.status === 404)
      ) {
        revoke.value = null;
        if (!recent.value) {
          items.value = null;
          await load();
        }
      }
    }
  } finally {
    if (actions.current(request)) busy.value = false;
  }
}
function confirmIdentityAgain(): void {
  cancel();
  revoke.value = null;
  emit('confirmIdentity');
}
watch(
  () => props.epoch,
  () => {
    cancel();
    items.value = null;
    revoke.value = null;
    error.value = readError.value = null;
    loading.value = false;
    success.value = '';
  },
  { flush: 'sync' },
);
onBeforeUnmount(() => controller?.abort());
onMounted(load);
</script>
<template>
  <AppSettingsSection
    class="core-credentials"
    :title="$t('coreCredentials.passkeysTitle')"
    :title-visually-hidden="!showTitle"
    :surface="false"
    :loading="items === null && loading"
    :loading-lines="4"
    :error="items === null ? loadMessage : undefined"
    :empty="items?.length === 0 ? t('coreCredentials.emptyTitle') : undefined"
    :empty-description="t('coreCredentials.emptyHint')"
    retry
    @retry="load"
  >
    <template #description>{{ $t('coreCredentials.passkeysHint') }}</template>
    <template #actions>
      <AppButton
        leading-icon="plus"
        :disabled="busy || items === null || support !== 'available'"
        @click="open('create')"
      >
        {{ $t('coreCredentials.add') }}
      </AppButton>
      <AppButton
        icon="restart"
        :label="$t('coreCredentials.refresh')"
        variant="secondary"
        :loading="loading"
        :disabled="busy || loading"
        @click="load"
      />
    </template>
    <template #feedback>
      <p
        v-if="support !== 'available'"
        role="status"
      >
        {{ $t(`coreCredentials.${support}`) }}
      </p>
      <p
        v-if="success"
        role="status"
      >
        {{ $t(success) }}
      </p>
      <p
        v-if="items && loadMessage"
        role="alert"
      >
        {{ loadMessage }}
      </p>
      <p
        v-if="message && !edit && !revoke"
        role="alert"
      >
        {{ message }}
      </p>
      <AppButton
        v-if="recent"
        variant="secondary"
        @click="confirmIdentityAgain"
      >
        {{ $t('coreSecurity.confirmIdentityTitle') }}
      </AppButton>
    </template>
    <div
      v-if="items"
      class="app-card-grid"
    >
      <AppCard
        v-for="key in items"
        :key="key.id"
        :heading="name(key)"
      >
        <template #status>
          <AppBadge>
            {{ $t(key.backupState ? 'coreCredentials.synced' : 'coreCredentials.device') }}
          </AppBadge>
        </template>
        <AppMetadataList
          :items="passkeyDates(key)"
          :columns="1"
        />
        <template #actions>
          <AppButton
            icon="pencil"
            :label="$t('coreCredentials.renameNamed', { name: name(key) })"
            variant="secondary"
            :disabled="busy"
            @click="open('rename', key)"
          />
          <AppButton
            icon="trash"
            :label="$t('coreCredentials.revokeNamed', { name: name(key) })"
            variant="danger"
            :disabled="busy"
            @click="
              revoke = key;
              error = null;
              success = '';
            "
          />
        </template>
      </AppCard>
    </div>
  </AppSettingsSection>
  <AppFormDialog
    v-model="editOpen"
    :title="$t(edit === 'create' ? 'coreCredentials.add' : 'coreCredentials.rename')"
    :persistent="busy"
    :submitting="busy"
    :action-error="message"
    @submit="save"
  >
    <AppInput
      id="core-passkey-label"
      v-model="label"
      :label="$t('coreCredentials.label')"
      :hint="$t('coreCredentials.labelHint')"
      :maxlength="160"
      :disabled="busy"
      autocomplete="off"
    />
    <p
      v-if="busy && !saving && edit === 'create'"
      role="status"
    >
      {{ $t('coreCredentials.browserPrompt') }}
    </p>
    <template #actions="{ formId }">
      <AppButton
        leading-icon="check"
        type="submit"
        :form="formId"
        :loading="busy"
        :disabled="busy"
      >
        {{ $t(edit === 'create' ? 'coreCredentials.continue' : 'common.save') }}
      </AppButton>
      <AppButton
        variant="secondary"
        :disabled="saving"
        @click="cancel"
      >
        {{ $t('common.cancel') }}
      </AppButton>
    </template>
  </AppFormDialog>
  <AppConfirmDialog
    v-model="revokeOpen"
    :title="$t('coreCredentials.revoke')"
    :description="$t('coreCredentials.revokeHint', { name: revoke ? name(revoke) : '' })"
    :confirm-label="$t('coreCredentials.revoke')"
    :busy="busy"
    danger
    @confirm="remove"
  >
    <p
      v-if="message"
      role="alert"
    >
      {{ message }}
    </p>
  </AppConfirmDialog>
</template>
