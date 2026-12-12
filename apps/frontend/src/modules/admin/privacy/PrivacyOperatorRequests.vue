<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import {
  privacyOperator,
  requestStatuses,
  type IntakeInput,
  type PrivacyFilters,
  type RequestPage,
} from '@/shared/api/core/privacyOperator';
import { privacyTypes } from '@/shared/api/core/privacy';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { ApiError } from '@/shared/api/errors';
import { useAdminOperation } from '../useAdminOperation';
import PrivacyPersonPicker from './PrivacyPersonPicker.vue';
import PrivacyRequestCard from './PrivacyRequestCard.vue';
import { usePrivacyRequestLabel } from './usePrivacyRequestLabel';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import '../profile/privacy.css';
const { t } = useI18n();
const label = usePrivacyRequestLabel();
const router = useRouter();
const auth = useAdminAuthStore();
const reads = useAdminOperation();
const actions = useAdminOperation();
const page = ref<RequestPage | null>(null);
const loading = ref(false);
const error = ref<unknown>(null);
const filters = ref<PrivacyFilters>({});
const applied = ref<PrivacyFilters>({});
let retryOffset = 0;
let retryFilters: PrivacyFilters = {};
const status = ref('all');
const type = ref('all');
const overdue = ref('all');
const statuses = computed(() => [
  { value: 'all', label: t('privacyOperator.allStatuses') },
  ...requestStatuses.map((value) => ({ value, label: label('status', value) })),
]);
const types = computed(() => privacyTypes.map((value) => ({ value, label: label('type', value) })));
const filterTypes = computed(() => [
  { value: 'all', label: t('privacyOperator.allTypes') },
  ...types.value,
]);
const overdueOptions = computed(() => [
  { value: 'all', label: t('privacyOperator.allDeadlines') },
  { value: 'true', label: t('privacyOperator.overdueOnly') },
  { value: 'false', label: t('privacyOperator.withoutOverdue') },
]);
async function load(nextFilters = applied.value, offset = page.value?.pagination.offset ?? 0) {
  if (!auth.can('core.privacy.requests.read')) return;
  const version = reads.begin();
  retryOffset = offset;
  retryFilters = { ...nextFilters };
  loading.value = true;
  error.value = null;
  try {
    const result = await privacyOperator.list({ ...nextFilters }, offset);
    if (!reads.current(version)) return;
    page.value = result;
    applied.value = { ...nextFilters };
  } catch (caught) {
    if (reads.current(version)) {
      error.value = caught;
      if (caught instanceof ApiError && [403, 404].includes(caught.status)) page.value = null;
    }
  } finally {
    if (reads.current(version)) loading.value = false;
  }
}
function apply() {
  filters.value = {
    status: status.value === 'all' ? '' : status.value,
    requestType: type.value === 'all' ? '' : type.value,
    overdue: overdue.value === 'all' ? '' : overdue.value,
  };
  void load(filters.value, 0);
}
const createOpen = ref(false);
const saving = ref(false);
const actionError = ref<unknown>(null);
const uncertain = ref(false);
const acknowledged = ref(false);
const input = ref<IntakeInput>({
  subjectPersonId: '',
  requestType: 'access',
  receivedAt: '',
  identityVerificationCode: '',
  identityEvidenceReference: '',
  sourceChannel: 'paper',
});
const receivedLocal = ref('');
const receivedError = ref(false);
watch(receivedLocal, () => {
  receivedError.value = false;
});
const verification = computed(() =>
  ['document_checked', 'signed_document_checked', 'identity_confirmed'].map((value) => ({
    value,
    label: t('privacyOperator.verification_' + value),
  })),
);
const channels = computed(() =>
  ['paper', 'email', 'signed_electronic_document'].map((value) => ({
    value,
    label: t('privacyOperator.channel_' + value),
  })),
);
function open() {
  if (!uncertain.value) {
    const now = new Date();
    receivedLocal.value = new Date(now.getTime() - now.getTimezoneOffset() * 60000)
      .toISOString()
      .slice(0, 16);
    input.value = {
      subjectPersonId: '',
      requestType: 'access',
      receivedAt: '',
      identityVerificationCode: '',
      identityEvidenceReference: '',
      sourceChannel: 'paper',
    };
    acknowledged.value = false;
    actionError.value = null;
  }
  createOpen.value = true;
}
async function check() {
  await load(applied.value, 0);
  if (!error.value) {
    uncertain.value = false;
    createOpen.value = false;
  }
}
async function submit() {
  if (
    saving.value ||
    uncertain.value ||
    !acknowledged.value ||
    !input.value.subjectPersonId ||
    !auth.can('core.privacy.requests.manage')
  )
    return;
  const received = new Date(receivedLocal.value);
  if (!Number.isFinite(received.getTime()) || received.getTime() > Date.now()) {
    receivedError.value = true;
    return;
  }
  const version = actions.begin();
  saving.value = true;
  actionError.value = null;
  try {
    const id = await privacyOperator.intake({
      ...input.value,
      receivedAt: received.toISOString(),
      ...(input.value.representativeVerificationReference?.trim()
        ? {
            representativeVerificationReference:
              input.value.representativeVerificationReference.trim(),
          }
        : { representativeVerificationReference: undefined }),
    });
    if (!actions.current(version)) return;
    createOpen.value = false;
    await router.push({ name: 'admin-privacy-request', params: { id } });
  } catch (caught) {
    if (actions.current(version)) {
      actionError.value = caught;
      uncertain.value = !(
        caught instanceof ApiError &&
        caught.status >= 400 &&
        caught.status < 500
      );
    }
  } finally {
    if (actions.current(version)) saving.value = false;
  }
}
watch(
  coreAdminSessionEpoch,
  () => {
    reads.begin();
    actions.begin();
    page.value = null;
    createOpen.value = false;
    actionError.value = null;
    error.value = null;
    input.value.subjectPersonId = '';
  },
  { flush: 'sync' },
);
onMounted(() => {
  void load({}, 0);
});
</script>
<template>
  <section class="core-privacy">
    <AppPageHeader
      :title="$t('admin.privacyRequests')"
      :heading-level="2"
      size="m"
    >
      <template #actions>
        <div class="core-privacy__actions">
          <AppButton
            v-if="auth.can('core.privacy.requests.manage')"
            :disabled="!auth.can('core.persons.read') || saving"
            @click="open"
          >
            {{ $t('privacyOperator.intake') }}
          </AppButton>
          <AppButton
            icon="restart"
            :label="$t('corePrivacy.refresh')"
            variant="secondary"
            :loading="loading"
            :disabled="loading"
            @click="load()"
          />
        </div>
      </template>
    </AppPageHeader>
    <p
      v-if="!auth.can('core.privacy.requests.read')"
      role="alert"
    >
      {{ $t('errors.accessDenied') }}
    </p>
    <template v-else>
      <form
        class="privacy-operator__filters"
        @submit.prevent="apply"
      >
        <AppDropdown
          show-label
          id="op-status"
          v-model="status"
          :label="$t('privacyOperator.status')"
          :options="statuses"
        />
        <AppDropdown
          show-label
          id="op-type"
          v-model="type"
          :label="$t('corePrivacy.requestType')"
          :options="filterTypes"
        />
        <AppDropdown
          show-label
          id="op-overdue"
          v-model="overdue"
          :label="$t('corePrivacy.deadlines')"
          :options="overdueOptions"
        />
        <AppButton
          leading-icon="check"
          type="submit"
          :disabled="loading"
        >
          {{ $t('privacyOperator.apply') }}
        </AppButton>
      </form>
      <AppErrorState
        v-if="error"
        :message="resolveErrorMessage(error)"
      >
        <AppButton
          leading-icon="restart"
          :disabled="loading"
          variant="secondary"
          @click="load(retryFilters, retryOffset)"
        >
          {{ $t('common.retry') }}
        </AppButton>
      </AppErrorState>
      <AppSkeleton
        v-if="loading && !page"
        variant="list"
        :rows="4"
      />
      <AppEmptyState
        v-if="!loading && !error && page && page.items.length === 0"
        :title="$t('privacyOperator.noMatches')"
      />
      <div
        v-if="page"
        class="core-privacy__list"
      >
        <PrivacyRequestCard
          v-for="row in page.items"
          :key="row.id"
          :request="row"
          :to="{ name: 'admin-privacy-request', params: { id: row.id } }"
        >
          <p>{{ $t('privacyOperator.subjectReference') }}: {{ row.subjectPersonId }}</p>
        </PrivacyRequestCard>
      </div>
      <AppPagination
        v-if="page"
        :offset="page.pagination.offset"
        :limit="25"
        :total="page.pagination.total"
        :loading="loading"
        :label="$t('admin.privacyRequests')"
        @update:offset="load(applied, $event)"
      />
    </template>
    <AppDialog
      v-model="createOpen"
      :title="$t('privacyOperator.intake')"
      :persistent="saving"
      size="l"
    >
      <AppFormPage
        class="core-privacy"
        width="full"
        :submitting="saving"
        :submit-disabled="
          uncertain || !acknowledged || !input.subjectPersonId || !input.identityVerificationCode
        "
        :submit-label="$t('privacyOperator.register')"
        :action-error="actionError ? resolveErrorMessage(actionError) : undefined"
        @submit="submit"
        @cancel="createOpen = false"
      >
        <p>{{ $t('privacyOperator.intakeHint') }}</p>
        <PrivacyPersonPicker
          id="op-person"
          v-model="input.subjectPersonId"
          :label="$t('privacyOperator.person')"
          :disabled="saving || uncertain"
        />
        <AppDropdown
          show-label
          id="op-intake-type"
          v-model="input.requestType"
          :label="$t('corePrivacy.requestType')"
          :options="types"
          :disabled="saving || uncertain"
        />
        <AppInput
          id="op-received"
          v-model="receivedLocal"
          type="datetime-local"
          :label="$t('privacyOperator.receivedAt')"
          :error="receivedError ? $t('privacyOperator.receivedInvalid') : undefined"
          required
          :disabled="saving || uncertain"
        />
        <AppDropdown
          show-label
          id="op-channel"
          v-model="input.sourceChannel"
          :label="$t('privacyOperator.channel')"
          :options="channels"
          :disabled="saving || uncertain"
        />
        <AppDropdown
          show-label
          id="op-verification"
          v-model="input.identityVerificationCode"
          :label="$t('privacyOperator.verification')"
          :options="verification"
          :disabled="saving || uncertain"
        />
        <AppInput
          id="op-evidence"
          v-model="input.identityEvidenceReference"
          :label="$t('privacyOperator.evidenceReference')"
          :hint="$t('privacyOperator.evidenceHint')"
          pattern="(vault|document|case|paper|email|signed)://[^\s]+"
          maxlength="500"
          required
          :disabled="saving || uncertain"
        />
        <AppInput
          id="op-representative-proof"
          :model-value="input.representativeVerificationReference ?? ''"
          @update:model-value="input.representativeVerificationReference = String($event)"
          :label="$t('privacyOperator.representativeProof')"
          :hint="$t('privacyOperator.optionalProof')"
          pattern="(vault|document|case|paper|email|signed)://[^\s]+"
          maxlength="500"
          :disabled="saving || uncertain"
        />
        <AppCheckbox
          id="op-intake-ack"
          v-model="acknowledged"
          :label="$t('privacyOperator.identityAck')"
          :disabled="saving || uncertain"
        />
        <p v-if="uncertain">{{ $t('corePrivacy.uncertain') }}</p>
        <AppButton
          v-if="uncertain"
          variant="secondary"
          :disabled="loading"
          @click="check"
        >
          {{ $t('corePrivacy.checkList') }}
        </AppButton>
      </AppFormPage>
    </AppDialog>
  </section>
</template>
<style scoped>
.privacy-operator__filters {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 200px), 1fr));
  align-items: end;
  gap: var(--space-12);
}
</style>
