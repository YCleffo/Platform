<script setup lang="ts">
import { computed, inject, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { coreCredentials, type CorePasskey } from '@/shared/api/core/credentials';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { createPasskey, passkeyAvailability } from '@/shared/webauthn';
import { formatDateTime } from '@/shared/formatting/date';
import { useAdminOperation } from './useAdminOperation';
import { requestSecurityConfirmation } from './securityConfirmation';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppMetadataList, { type AppMetadataItem } from '@/shared/ui/surfaces/AppMetadataList.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import './credentials.css';
const { t, locale } = useI18n();
const confirmAgain = inject(requestSecurityConfirmation);
const reads = useAdminOperation();
const actions = useAdminOperation();
const items = ref<CorePasskey[] | null>(null);
const loading = ref(false);
const busy = ref(false);
const readError = ref<unknown>(null);
const error = ref<unknown>(null);
const success = ref('');
const edit = ref<'create' | 'rename' | null>(null);
const selected = ref<CorePasskey | null>(null);
const revoke = ref<CorePasskey | null>(null);
const label = ref('');
let controller: AbortController | null = null;
const support = passkeyAvailability();
const message = computed(() => (error.value === null ? '' : resolveErrorMessage(error.value)));
const loadMessage = computed(() => (readError.value ? resolveErrorMessage(readError.value) : ''));
const recent = computed(
  () => error.value instanceof ApiError && error.value.code === 'auth.recent_required',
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
function name(key: CorePasskey): string {
  return key.label || t('coreCredentials.unnamed');
}
function passkeyDates(key: CorePasskey): AppMetadataItem[] {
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
    const result = await coreCredentials.passkeys();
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
  edit.value = null;
  label.value = '';
  selected.value = null;
}
function open(mode: 'create' | 'rename', key: CorePasskey | null = null): void {
  cancel();
  error.value = null;
  success.value = '';
  edit.value = mode;
  selected.value = key;
  label.value = key?.label ?? '';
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
      const options = await coreCredentials.registrationOptions();
      if (!actions.current(request) || signal.aborted) return;
      const credential = await createPasskey(options, signal);
      if (!actions.current(request) || signal.aborted) return;
      await coreCredentials.register(credential, title);
    } else if (key) await coreCredentials.rename(key.id, title);
    if (!actions.current(request)) return;
    edit.value = null;
    selected.value = null;
    label.value = '';
    success.value = mode === 'create' ? 'coreCredentials.created' : 'coreCredentials.renamed';
    await load();
  } catch (caught) {
    if (actions.current(request)) {
      error.value = caught;
      if (recent.value) edit.value = null;
    }
  } finally {
    if (actions.current(request)) {
      busy.value = false;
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
    await coreCredentials.revoke(revoke.value.id);
    if (!actions.current(request)) return;
    revoke.value = null;
    success.value = 'coreCredentials.revoked';
    await load();
  } catch (caught) {
    if (actions.current(request)) {
      error.value = caught;
      if (recent.value || (caught instanceof ApiError && caught.status === 404)) {
        revoke.value = null;
        if (!recent.value) await load();
      }
    }
  } finally {
    if (actions.current(request)) busy.value = false;
  }
}
function confirmIdentityAgain(): void {
  cancel();
  revoke.value = null;
  void confirmAgain?.();
}
watch(coreAdminSessionEpoch, cancel, { flush: 'sync' });
onBeforeUnmount(() => controller?.abort());
onMounted(load);
</script>
<template>
  <section class="core-credentials">
    <AppPageHeader
      :title="$t('coreCredentials.passkeysTitle')"
      :heading-level="2"
      title-visually-hidden
      size="m"
    >
      <template #actions>
        <div class="core-credentials__actions">
          <AppButton
            leading-icon="plus"
            :disabled="busy || support !== 'available'"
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
        </div>
      </template>
    </AppPageHeader>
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
    <AppContentState
      :loading="items === null && loading"
      :loading-lines="4"
      :error="items === null ? loadMessage : undefined"
      :empty="items?.length === 0 ? t('coreCredentials.emptyTitle') : undefined"
      :empty-description="t('coreCredentials.emptyHint')"
      retry
      @retry="load"
    >
      <div
        v-if="items"
        class="core-credentials__grid"
      >
        <AppSettingsSection
          v-for="key in items"
          :key="key.id"
          :title="name(key)"
          :heading-level="3"
        >
          <div class="core-credentials__card">
            <AppBadge>
              {{ $t(key.backupState ? 'coreCredentials.synced' : 'coreCredentials.device') }}
            </AppBadge>
            <AppMetadataList
              :items="passkeyDates(key)"
              :columns="1"
            />
            <div class="core-credentials__actions">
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
            </div>
          </div>
        </AppSettingsSection>
      </div>
    </AppContentState>
    <AppDialog
      v-model="editOpen"
      :title="$t(edit === 'create' ? 'coreCredentials.add' : 'coreCredentials.rename')"
      :persistent="busy"
    >
      <form
        class="core-credentials"
        @submit.prevent="save"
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
          v-if="busy && edit === 'create'"
          role="status"
        >
          {{ $t('coreCredentials.browserPrompt') }}
        </p>
        <p
          v-if="message"
          role="alert"
        >
          {{ message }}
        </p>
        <div class="core-credentials__actions">
          <AppButton
            leading-icon="check"
            type="submit"
            :loading="busy"
            :disabled="busy"
          >
            {{ $t(edit === 'create' ? 'coreCredentials.continue' : 'common.save') }}
          </AppButton>
          <AppButton
            variant="secondary"
            :disabled="busy && edit !== 'create'"
            @click="cancel"
          >
            {{ $t('common.cancel') }}
          </AppButton>
        </div>
      </form>
    </AppDialog>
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
  </section>
</template>
