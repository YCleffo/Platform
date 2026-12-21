<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import {
  corePrivacy,
  responseKind,
  type OwnPrivacyRequest,
  type PrivacyRepresentation,
  type PrivacyResponse,
} from '@/shared/api/core/privacy';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage, resolvePageErrorKind } from '@/shared/errors/humanize';
import { useAdminOperation } from '../useAdminOperation';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import PrivacyRequestStatus from '../privacy/PrivacyRequestStatus.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import PrivacyRequestResponse from '../privacy/PrivacyRequestResponse.vue';
import PrivacyRequestDetails from '../privacy/PrivacyRequestDetails.vue';
import { usePrivacyRequestLabel } from '../privacy/usePrivacyRequestLabel';
import './privacy.css';
const label = usePrivacyRequestLabel();
const { t } = useI18n();
const route = useRoute();
const auth = useAdminAuthStore();
const reads = useAdminOperation();
const actions = useAdminOperation();
const row = ref<OwnPrivacyRequest | null>(null);
const authority = ref<PrivacyRepresentation | null>(null);
const loading = ref(false);
const error = ref<unknown>(null);
const busy = ref(false);
const responseError = ref<unknown>(null);
const confirmOpen = ref(false);
const previewOpen = ref(false);
const response = ref<PrivacyResponse | null>(null);
let controller: AbortController | null = null;
const ownPerson = computed(() => auth.identity?.account.personId ?? null);
const self = computed(() => row.value?.subjectPersonId === ownPerson.value);
const neededScope = computed(() =>
  row.value?.requestType === 'access'
    ? 'privacy.data.access'
    : row.value?.requestType === 'export'
      ? 'privacy.data.export'
      : 'privacy.processing_information.response',
);
const permitted = computed(
  () => self.value || authority.value?.scopes.includes(neededScope.value) === true,
);
const canReceive = computed(
  () =>
    !!row.value &&
    row.value.status === 'in_progress' &&
    responseKind(row.value) !== null &&
    permitted.value &&
    error.value === null &&
    response.value === null,
);
const responseHint = computed(() => {
  if (response.value) return 'corePrivacy.receivedHint';
  if (loading.value) return 'common.loading';
  if (row.value?.status === 'completed') return 'corePrivacy.completedResponseHint';
  if (['partially_completed', 'rejected', 'cancelled'].includes(row.value?.status ?? ''))
    return 'corePrivacy.closedHint';
  if (canReceive.value) return 'corePrivacy.readyHint';
  if (row.value?.status === 'in_progress' && !permitted.value)
    return 'corePrivacy.deliveryScopeUnavailable';
  return 'corePrivacy.waitingHint';
});
const loadError = computed(() => {
  if (!error.value) return undefined;
  return error.value instanceof ApiError && error.value.status === 404
    ? t('corePrivacy.notVisible')
    : resolveErrorMessage(error.value);
});
function clearResponse(): void {
  controller?.abort();
  controller = null;
  response.value = null;
  previewOpen.value = false;
  confirmOpen.value = false;
}
async function load(preserveResponse = false): Promise<void> {
  const request = reads.begin();
  const id = String(route.params.id ?? '');
  if (!preserveResponse) {
    actions.begin();
    clearResponse();
    responseError.value = null;
    busy.value = false;
  }
  if (!preserveResponse) {
    row.value = null;
    authority.value = null;
  }
  error.value = null;
  loading.value = true;
  try {
    const result = await corePrivacy.get(id);
    if (!reads.current(request)) return;
    row.value = result;
    if (result.subjectPersonId !== ownPerson.value) {
      const representations = await corePrivacy.representations();
      if (!reads.current(request)) return;
      authority.value =
        representations.find(
          (item) =>
            item.id === result.representationId && item.subjectPersonId === result.subjectPersonId,
        ) ?? null;
    }
  } catch (caught) {
    if (reads.current(request)) {
      error.value = caught;
      if (caught instanceof ApiError && caught.status === 404 && response.value === null) {
        row.value = null;
        authority.value = null;
      }
    }
  } finally {
    if (reads.current(request)) loading.value = false;
  }
}
async function receive(): Promise<void> {
  if (busy.value || !canReceive.value || !row.value || !ownPerson.value) return;
  const currentRow = row.value;
  const request = actions.begin();
  controller = new AbortController();
  busy.value = true;
  responseError.value = null;
  try {
    const result = await corePrivacy.response(currentRow, ownPerson.value, controller.signal);
    if (!actions.current(request)) return;
    response.value = result;
    confirmOpen.value = false;
    previewOpen.value = true;
    await load(true);
  } catch (caught) {
    if (actions.current(request)) {
      responseError.value = caught;
      confirmOpen.value = false;
      await load(true);
    }
  } finally {
    if (actions.current(request)) {
      busy.value = false;
      controller = null;
    }
  }
}
watch(
  () => route.params.id,
  () => {
    void load();
  },
  { immediate: true },
);
watch(
  coreAdminSessionEpoch,
  () => {
    actions.begin();
    reads.begin();
    row.value = null;
    authority.value = null;
    error.value = null;
    responseError.value = null;
    clearResponse();
  },
  { flush: 'sync' },
);
onBeforeUnmount(clearResponse);
</script>
<template>
  <AppEntityPage
    class="core-privacy"
    :title="row ? label('type', row.requestType) : $t('corePrivacy.details')"
    :back-to="{ name: 'admin-profile-privacy' }"
    :back-label="$t('corePrivacy.back')"
    :heading-level="2"
    header-size="m"
    :loading="loading && !row"
    :error="!row ? (loadError ?? null) : null"
    :error-kind="!row ? resolvePageErrorKind(error) : undefined"
    @retry="load(response !== null)"
  >
    <template
      v-if="row"
      #status
    >
      <PrivacyRequestStatus :status="row.status" />
    </template>
    <template #actions>
      <AppButton
        icon="restart"
        :label="$t('corePrivacy.refresh')"
        variant="secondary"
        :loading="loading"
        :disabled="loading || busy"
        @click="load(response !== null)"
      />
    </template>
    <AppContentState
      v-if="row && loadError"
      :error="loadError"
      compact
    />
    <template v-if="row">
      <PrivacyRequestDetails
        :request="row"
        :heading-level="3"
      >
        <template #context>
          <p>
            {{ $t(self ? 'corePrivacy.forMyself' : 'corePrivacy.asRepresentative') }}
            <span v-if="!self && authority?.subjectName">· {{ authority.subjectName }}</span>
          </p>
        </template>
      </PrivacyRequestDetails>
      <PrivacyRequestResponse
        v-if="responseKind(row)"
        v-model="previewOpen"
        v-slot="{ download, handedToBrowser }"
        :title="$t('corePrivacy.responseTitle')"
        :response="response"
        :filename="`platform-privacy-${row.requestType.replace(/[^a-z0-9_-]/gi, '')}-${row.id}.json`"
      >
        <AppPageSection
          :title="$t('corePrivacy.responseTitle')"
          :heading-level="3"
        >
          <p>
            {{ $t(responseHint) }}
          </p>
          <p
            v-if="responseError"
            role="alert"
          >
            {{
              responseError instanceof ApiError && responseError.status === 404
                ? $t('corePrivacy.responseUnavailable')
                : responseError instanceof ApiError && responseError.status === 413
                  ? $t('corePrivacy.tooLarge')
                  : $t('corePrivacy.responseFailed')
            }}
          </p>
          <div class="core-privacy__actions">
            <AppButton
              v-if="canReceive"
              :disabled="busy || loading"
              :loading="busy"
              @click="
                confirmOpen = true;
                responseError = null;
              "
            >
              {{ $t('corePrivacy.receive') }}
            </AppButton>
            <AppButton
              leading-icon="download"
              v-if="response"
              @click="download"
            >
              {{ $t('corePrivacy.download') }}
            </AppButton>
            <AppButton
              icon="eye"
              :label="$t('corePrivacy.preview')"
              v-if="response"
              variant="secondary"
              @click="previewOpen = true"
            />
          </div>
          <p
            v-if="handedToBrowser"
            role="status"
          >
            {{ $t('corePrivacy.downloadStarted') }}
          </p>
        </AppPageSection>
      </PrivacyRequestResponse>
      <AppPageSection v-else>
        <p>{{ $t('corePrivacy.noAutomaticResponse') }}</p>
      </AppPageSection>
    </template>
    <template #overlays>
      <AppConfirmDialog
        v-if="row"
        v-model="confirmOpen"
        :title="$t('corePrivacy.receive')"
        :description="$t('corePrivacy.oneTimeWarning')"
        :confirm-label="$t('corePrivacy.receive')"
        :busy="busy"
        @confirm="receive"
      />
    </template>
  </AppEntityPage>
</template>
