<script setup lang="ts">
import { computed, inject, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import {
  coreCredentials,
  type CoreExternalIdentity,
  type CoreLinkProvider,
} from '@/shared/api/core/credentials';
import type { CoreExternalProvider } from '@/shared/api/core/adminAuth';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { formatDateTime } from '@/shared/formatting/date';
import { linkExternalIdentity } from './auth/externalLink';
import { useAdminOperation } from './useAdminOperation';
import { requestSecurityConfirmation } from './securityConfirmation';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppMetadataList, { type AppMetadataItem } from '@/shared/ui/surfaces/AppMetadataList.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import '@/shared/ui/settings/credentials.css';
const { t, locale } = useI18n();
const confirmAgain = inject(requestSecurityConfirmation);
const reads = useAdminOperation();
const actions = useAdminOperation();
const identities = ref<CoreExternalIdentity[] | null>(null);
const providers = ref<CoreLinkProvider[] | null>(null);
const loading = ref(false);
const busy = ref(false);
const pendingProvider = ref<CoreExternalProvider | null>(null);
const readError = ref<unknown>(null);
const error = ref<unknown>(null);
const success = ref('');
const withdrawal = ref<CoreExternalProvider | null>(null);
let controller: AbortController | null = null;
const codes: CoreExternalProvider[] = ['google', 'telegram'];
const providerName = (code: CoreExternalProvider) => (code === 'google' ? 'Google' : 'Telegram');
const identity = (code: CoreExternalProvider) =>
  identities.value?.find((item) => item.provider === code);
const available = (code: CoreExternalProvider) =>
  providers.value?.some((item) => item.code === code) === true;
const providerCards = computed(() =>
  codes.map((code) => ({
    code,
    name: providerName(code),
    linked: identity(code),
    available: available(code),
  })),
);
const recent = computed(
  () => error.value instanceof ApiError && error.value.code === 'auth.recent_required',
);
const message = computed(() => (error.value === null ? '' : resolveErrorMessage(error.value)));
const loadMessage = computed(() => (readError.value ? resolveErrorMessage(readError.value) : ''));
const confirmOpen = computed({
  get: () => withdrawal.value !== null,
  set: (value) => {
    if (!value) withdrawal.value = null;
  },
});
function identityDates(linked: CoreExternalIdentity): AppMetadataItem[] {
  return [
    { label: t('coreCredentials.linkedAt'), value: formatDateTime(linked.linkedAt, locale.value) },
    {
      label: t('coreCredentials.lastUsed'),
      value: linked.lastLoginAt
        ? formatDateTime(linked.lastLoginAt, locale.value)
        : t('coreCredentials.neverUsed'),
    },
  ];
}
async function load(): Promise<void> {
  const request = reads.begin();
  loading.value = true;
  readError.value = null;
  const [own, discovery] = await Promise.allSettled([
    coreCredentials.identities(),
    coreCredentials.providers(),
  ]);
  if (!reads.current(request)) return;
  if (own.status === 'fulfilled') identities.value = own.value;
  else readError.value = own.reason;
  if (discovery.status === 'fulfilled') providers.value = discovery.value;
  else {
    providers.value = null;
    readError.value = discovery.reason;
  }
  loading.value = false;
}
function cancel(): void {
  actions.begin();
  controller?.abort();
  controller = null;
  pendingProvider.value = null;
  busy.value = false;
}
async function link(code: CoreExternalProvider): Promise<void> {
  if (busy.value || !available(code) || identity(code)) return;
  const request = actions.begin();
  controller = new AbortController();
  const signal = controller.signal;
  busy.value = true;
  pendingProvider.value = code;
  error.value = null;
  success.value = '';
  try {
    await linkExternalIdentity(code, signal, t('coreCredentials.openingProvider'));
    if (!actions.current(request)) return;
    success.value = 'coreCredentials.linked';
    await load();
  } catch (caught) {
    if (actions.current(request)) {
      error.value = caught;
      if (caught instanceof ApiError && caught.code === 'auth.identity.conflict') await load();
    }
  } finally {
    if (actions.current(request)) {
      busy.value = false;
      pendingProvider.value = null;
      controller = null;
    }
  }
}
async function unlink(): Promise<void> {
  if (busy.value || !withdrawal.value) return;
  const request = actions.begin();
  busy.value = true;
  error.value = null;
  success.value = '';
  try {
    await coreCredentials.unlink(withdrawal.value);
    if (!actions.current(request)) return;
    withdrawal.value = null;
    success.value = 'coreCredentials.unlinked';
    await load();
  } catch (caught) {
    if (actions.current(request)) {
      error.value = caught;
      if (recent.value || (caught instanceof ApiError && caught.status === 404)) {
        withdrawal.value = null;
        if (!recent.value) await load();
      }
    }
  } finally {
    if (actions.current(request)) busy.value = false;
  }
}
function confirmIdentityAgain(): void {
  cancel();
  withdrawal.value = null;
  void confirmAgain?.();
}
watch(coreAdminSessionEpoch, cancel, { flush: 'sync' });
onBeforeUnmount(() => controller?.abort());
onMounted(load);
</script>
<template>
  <section class="core-credentials">
    <AppPageHeader
      :title="$t('coreCredentials.identitiesTitle')"
      :heading-level="2"
      title-visually-hidden
      size="m"
    >
      <template #actions>
        <AppButton
          icon="restart"
          :label="$t('coreCredentials.refresh')"
          variant="secondary"
          :loading="loading"
          :disabled="busy || loading"
          @click="load"
        />
      </template>
    </AppPageHeader>
    <p
      v-if="success"
      role="status"
    >
      {{ $t(success) }}
    </p>
    <p
      v-if="identities && loadMessage"
      role="alert"
    >
      {{ loadMessage }}
    </p>
    <p
      v-if="message && !withdrawal"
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
    <div
      v-if="pendingProvider"
      class="core-credentials__actions"
    >
      <p role="status">
        {{ $t('coreCredentials.waitingProvider', { provider: providerName(pendingProvider) }) }}
      </p>
      <AppButton
        variant="secondary"
        @click="cancel"
      >
        {{ $t('common.cancel') }}
      </AppButton>
    </div>
    <AppContentState
      :loading="identities === null && loading"
      :loading-lines="4"
      :error="identities === null ? loadMessage : undefined"
      retry
      @retry="load"
    >
      <div
        v-if="identities"
        class="core-credentials__grid"
      >
        <AppSettingsSection
          v-for="provider in providerCards"
          :key="provider.code"
          :title="provider.name"
          :heading-level="3"
        >
          <div class="core-credentials__card">
            <AppBadge :variant="provider.linked ? 'success' : 'neutral'">
              {{
                $t(provider.linked ? 'coreCredentials.connected' : 'coreCredentials.notConnected')
              }}
            </AppBadge>
            <template v-if="provider.linked">
              <p v-if="provider.linked.displayName">{{ provider.linked.displayName }}</p>
              <p v-if="provider.linked.email">{{ provider.linked.email }}</p>
              <AppBadge v-if="provider.linked.emailVerified">
                {{ $t('coreCredentials.emailVerified') }}
              </AppBadge>
              <AppMetadataList
                :items="identityDates(provider.linked)"
                :columns="1"
              />
              <AppButton
                variant="danger"
                :disabled="busy"
                :aria-label="$t('coreCredentials.unlinkNamed', { provider: provider.name })"
                @click="
                  withdrawal = provider.code;
                  error = null;
                  success = '';
                "
              >
                {{ $t('coreCredentials.unlink') }}
              </AppButton>
            </template>
            <template v-else>
              <p>
                {{
                  $t(
                    provider.available
                      ? 'coreCredentials.connectHint'
                      : 'coreCredentials.providerUnavailable',
                  )
                }}
              </p>
              <AppButton
                :disabled="busy || !provider.available"
                :aria-label="$t('coreCredentials.connectNamed', { provider: provider.name })"
                @click="link(provider.code)"
              >
                {{ $t('coreCredentials.connect') }}
              </AppButton>
            </template>
          </div>
        </AppSettingsSection>
      </div>
    </AppContentState>
    <AppConfirmDialog
      v-model="confirmOpen"
      :title="$t('coreCredentials.unlink')"
      :description="
        $t('coreCredentials.unlinkHint', { provider: withdrawal ? providerName(withdrawal) : '' })
      "
      :confirm-label="$t('coreCredentials.unlink')"
      :busy="busy"
      danger
      @confirm="unlink"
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
