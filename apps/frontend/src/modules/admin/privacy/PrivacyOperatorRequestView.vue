<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import {
  privacyOperator,
  allowedTransitions,
  type OperatorAction,
  type OperatorCommand,
  type ProcessingBlock,
} from '@/shared/api/core/privacyOperator';
import {
  responseKind,
  type OwnPrivacyRequest,
  type PrivacyResponse,
  type PrivacyDeadline,
} from '@/shared/api/core/privacy';
import { resolveErrorMessage, resolvePageErrorKind } from '@/shared/errors/humanize';
import { ApiError } from '@/shared/api/errors';
import { formatDateTime } from '@/shared/formatting/date';
import { useAdminOperation } from '../useAdminOperation';
import PrivacyOperationDialog from './PrivacyOperationDialog.vue';
import PrivacyRequestDetails from './PrivacyRequestDetails.vue';
import { usePrivacyRequestLabel } from './usePrivacyRequestLabel';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import PrivacyRequestResponse from './PrivacyRequestResponse.vue';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import PrivacyRequestStatus from './PrivacyRequestStatus.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import '../profile/privacy.css';
const route = useRoute();
const auth = useAdminAuthStore();
const { locale } = useI18n();
const label = usePrivacyRequestLabel();
const reads = useAdminOperation();
const actions = useAdminOperation();
const row = ref<OwnPrivacyRequest | null>(null);
const blocks = ref<ProcessingBlock[]>([]);
const purposes = ref<string[]>([]);
const loading = ref(false);
const error = ref<unknown>(null);
const busy = ref(false);
const actionError = ref<unknown>(null);
const uncertain = ref(false);
const notice = ref<string | null>(null);
const executionId = ref<string | null>(null);
const operation = ref<OperatorAction | null>(null);
const dialogOpen = computed({
  get: () => operation.value !== null,
  set: (value: boolean) => {
    if (!value) operation.value = null;
  },
});
const deadlineCode = ref('');
const blockId = ref('');
const response = ref<PrivacyResponse | null>(null);
const preview = ref(false);
let responseController: AbortController | null = null;
const canRead = computed(() => auth.can('core.privacy.requests.read'));
const canManage = computed(() => auth.can('core.privacy.requests.manage'));
const terminal = computed(() =>
  ['completed', 'partially_completed', 'cancelled', 'rejected'].includes(row.value?.status ?? ''),
);
const canAct = computed(
  () =>
    canRead.value &&
    canManage.value &&
    !busy.value &&
    !loading.value &&
    !uncertain.value &&
    !error.value,
);
const correctionConfirmed = computed(() =>
  row.value?.deadlines.some((d) => d.code === 'confirmed_correction'),
);
function clear() {
  responseController?.abort();
  responseController = null;
  response.value = null;
  preview.value = false;
}
async function load(preserve = false, explicit = false) {
  if (!canRead.value) return;
  const request = reads.begin();
  const id = String(route.params.id ?? '');
  loading.value = true;
  error.value = null;
  if (!preserve) {
    actions.begin();
    clear();
    row.value = null;
    blocks.value = [];
    purposes.value = [];
    operation.value = null;
    actionError.value = null;
    uncertain.value = false;
    notice.value = null;
    executionId.value = null;
    busy.value = false;
  }
  try {
    const [next, nextBlocks, nextPurposes] = await Promise.all([
      privacyOperator.get(id),
      privacyOperator.blocks(id),
      privacyOperator.options(),
    ]);
    if (!reads.current(request)) return;
    row.value = next;
    blocks.value = nextBlocks;
    purposes.value = nextPurposes;
    if (explicit) {
      uncertain.value = false;
      operation.value = null;
      actionError.value = null;
    }
  } catch (caught) {
    if (reads.current(request)) {
      error.value = caught;
      if (caught instanceof ApiError && [403, 404].includes(caught.status)) {
        row.value = null;
        blocks.value = [];
        purposes.value = [];
        clear();
        operation.value = null;
      }
    }
  } finally {
    if (reads.current(request)) loading.value = false;
  }
}
function open(kind: OperatorAction, code = '', id = '') {
  if (!canAct.value) return;
  actionError.value = null;
  deadlineCode.value = code;
  blockId.value = id;
  operation.value = kind;
}
const extendable = (deadline: PrivacyDeadline) =>
  !terminal.value &&
  !deadline.satisfiedAt &&
  !deadline.extendedDueAt &&
  ['access_response', 'processing_information_response', 'processing_termination'].includes(
    deadline.code,
  );
async function execute(command: OperatorCommand) {
  if (!canAct.value || !row.value) return;
  const request = actions.begin();
  const currentRow = row.value;
  busy.value = true;
  actionError.value = null;
  notice.value = null;
  executionId.value = null;
  try {
    let resultId: string | null = null;
    switch (command.kind) {
      case 'transition':
        await privacyOperator.transition(currentRow.id, command.toStatus, command.reasonCode);
        break;
      case 'extend':
        await privacyOperator.extend(currentRow.id, command.deadlineCode, command.reasonCode);
        break;
      case 'confirm':
        await privacyOperator.confirm(currentRow.id);
        break;
      case 'correct':
        resultId = await privacyOperator.correct(
          currentRow.id,
          command.contributorCode,
          command.resourceId,
          command.changes,
        );
        break;
      case 'block':
        await privacyOperator.block(currentRow.id, command.input);
        break;
      case 'release':
        await privacyOperator.release(command.blockId, command.reasonCode);
        break;
      case 'terminate':
        resultId = (await privacyOperator.terminate(currentRow.id)).executionId;
        break;
      case 'response':
        responseController = new AbortController();
        {
          const document = await privacyOperator.response(currentRow, responseController.signal);
          if (!actions.current(request)) return;
          response.value = document;
          preview.value = true;
        }
        break;
    }
    if (!actions.current(request)) return;
    executionId.value = resultId;
    notice.value = 'privacyOperator.saved';
    operation.value = null;
    await load(true);
  } catch (caught) {
    if (actions.current(request)) {
      actionError.value = caught;
      uncertain.value = !(
        caught instanceof ApiError &&
        caught.status >= 400 &&
        caught.status < 500
      );
      if (caught instanceof ApiError && [403, 404].includes(caught.status)) {
        operation.value = null;
        await load(true);
      }
    }
  } finally {
    if (actions.current(request)) {
      busy.value = false;
      responseController = null;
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
function clearContext(): void {
  reads.begin();
  actions.begin();
  clear();
  row.value = null;
  blocks.value = [];
  purposes.value = [];
  operation.value = null;
  notice.value = null;
  executionId.value = null;
  actionError.value = null;
  error.value = null;
  busy.value = false;
  loading.value = false;
  uncertain.value = false;
}
watch(coreAdminSessionEpoch, clearContext, { flush: 'sync' });
watch(
  canRead,
  (allowed) => {
    if (allowed) void load();
    else clearContext();
  },
  { flush: 'sync' },
);
onBeforeUnmount(clear);
</script>
<template>
  <AppEntityPage
    class="core-privacy"
    :title="canRead && row ? label('type', row.requestType) : $t('corePrivacy.details')"
    :back-to="{ name: 'admin-privacy' }"
    :back-label="$t('privacyOperator.back')"
    header-size="m"
    :access-denied="!canRead"
    :loading="loading && !row"
    :error="!row && error ? resolveErrorMessage(error) : null"
    :error-kind="!row ? resolvePageErrorKind(error) : undefined"
    @retry="load(true, true)"
  >
    <template
      v-if="row"
      #status
    >
      <PrivacyRequestStatus :status="row.status" />
    </template>
    <template #actions>
      <AppButton
        v-if="row && canManage && allowedTransitions(row.status).length"
        variant="secondary"
        :disabled="!canAct"
        @click="open('transition')"
      >
        {{ $t('privacyOperator.action_transition') }}
      </AppButton>
      <AppButton
        icon="restart"
        :label="$t('corePrivacy.refresh')"
        variant="secondary"
        :loading="loading"
        :disabled="loading || busy"
        @click="load(true, true)"
      />
    </template>
    <AppContentState
      v-if="row && error"
      :error="resolveErrorMessage(error)"
      compact
    />
    <AppCard
      v-if="notice"
      class="core-privacy__card"
    >
      <p role="status">{{ $t(notice) }}</p>
      <p v-if="executionId">{{ $t('privacyOperator.execution') }}: {{ executionId }}</p>
    </AppCard>
    <AppCard
      v-if="uncertain"
      class="core-privacy__card"
    >
      <p role="alert">{{ $t('privacyOperator.uncertain') }}</p>
    </AppCard>
    <AppCard
      v-if="actionError && !operation"
      class="core-privacy__card"
    >
      <p role="alert">{{ resolveErrorMessage(actionError) }}</p>
    </AppCard>
    <template v-if="row">
      <PrivacyRequestDetails
        :request="row"
        :additional-metadata="[
          { label: $t('privacyOperator.subjectReference'), value: row.subjectPersonId },
        ]"
      >
        <template #summary-footer>
          <p v-if="terminal">{{ $t('privacyOperator.terminalHint') }}</p>
        </template>
        <template #deadline-actions="{ deadline }">
          <AppButton
            v-if="canManage && extendable(deadline)"
            variant="secondary"
            :disabled="!canAct"
            @click="open('extend', deadline.code)"
          >
            {{ $t('privacyOperator.action_extend') }}
          </AppButton>
        </template>
      </PrivacyRequestDetails>
      <AppPageSection
        v-if="row.requestType === 'correction' && !terminal"
        :title="$t('privacyOperator.correction')"
      >
        <p>{{ $t('privacyOperator.correctionHint') }}</p>
        <div class="core-privacy__actions">
          <AppButton
            v-if="
              canManage && !correctionConfirmed && ['in_review', 'in_progress'].includes(row.status)
            "
            :disabled="!canAct"
            @click="open('confirm')"
          >
            {{ $t('privacyOperator.action_confirm') }}
          </AppButton>
          <AppButton
            v-if="canManage && correctionConfirmed && row.status === 'in_progress'"
            :disabled="!canAct"
            @click="open('correct')"
          >
            {{ $t('privacyOperator.action_correct') }}
          </AppButton>
        </div>
      </AppPageSection>
      <AppPageSection
        v-if="row.requestType === 'processing_termination' && !terminal"
        :title="$t('privacyOperator.action_terminate')"
      >
        <p>{{ $t('privacyOperator.hint_terminate') }}</p>
        <AppButton
          v-if="canManage"
          variant="danger"
          :disabled="!canAct || row.status !== 'in_progress'"
          @click="open('terminate')"
        >
          {{ $t('privacyOperator.action_terminate') }}
        </AppButton>
      </AppPageSection>
      <PrivacyRequestResponse
        v-if="responseKind(row)"
        v-model="preview"
        :title="$t('privacyOperator.response')"
        :response="response"
        :filename="`platform-privacy-${row.id}.json`"
      >
        <AppPageSection :title="$t('privacyOperator.response')">
          <p>
            {{
              $t(
                response
                  ? 'corePrivacy.receivedHint'
                  : row.status === 'in_progress'
                    ? 'corePrivacy.oneTimeWarning'
                    : terminal
                      ? row.status === 'completed'
                        ? 'corePrivacy.completedResponseHint'
                        : 'corePrivacy.closedHint'
                      : 'corePrivacy.waitingHint',
              )
            }}
          </p>
          <AppButton
            v-if="response"
            variant="secondary"
            @click="preview = true"
          >
            {{ $t('corePrivacy.preview') }}
          </AppButton>
          <AppButton
            v-else-if="canManage && row.status === 'in_progress' && row.intakeChannel"
            :disabled="!canAct"
            @click="open('response')"
          >
            {{ $t('privacyOperator.action_response') }}
          </AppButton>
          <p v-else-if="!row.intakeChannel">{{ $t('privacyOperator.onlineDelivery') }}</p>
        </AppPageSection>
      </PrivacyRequestResponse>
      <AppPageSection :title="$t('privacyOperator.blocks')">
        <template
          v-if="canManage && !terminal"
          #actions
        >
          <AppButton
            variant="secondary"
            :disabled="!canAct"
            @click="open('block')"
          >
            {{ $t('privacyOperator.action_block') }}
          </AppButton>
        </template>
        <p>{{ $t('privacyOperator.blocksHint') }}</p>
        <p v-if="blocks.length === 0">{{ $t('privacyOperator.noBlocks') }}</p>
        <div
          v-for="block in blocks"
          :key="block.id"
          class="privacy-operator__block"
        >
          <h3 class="privacy-operator__block-title">
            {{ $t('privacyOperator.scope_' + block.scope_type) }}
          </h3>
          <p>
            {{ block.reason_code }}
            <span v-if="block.purpose_code">· {{ block.purpose_code }}</span>
          </p>
          <p v-if="block.resource_type">{{ block.resource_type }} · {{ block.resource_id }}</p>
          <p>
            {{ formatDateTime(block.started_at, locale) }}
            <span v-if="block.expires_at">
              · {{ $t('privacyOperator.expires') }}: {{ formatDateTime(block.expires_at, locale) }}
            </span>
          </p>
          <AppButton
            v-if="canManage"
            variant="secondary"
            :disabled="!canAct"
            @click="open('release', '', block.id)"
          >
            {{ $t('privacyOperator.action_release') }}
          </AppButton>
        </div>
      </AppPageSection>
    </template>
    <template #overlays>
      <PrivacyOperationDialog
        v-if="row && operation"
        :key="row.id + operation"
        v-model="dialogOpen"
        :kind="operation"
        :row="row"
        :purposes="purposes"
        :deadline-code="deadlineCode"
        :block-id="blockId"
        :busy="busy"
        :uncertain="uncertain"
        :error="actionError"
        @submit="execute"
      />
    </template>
  </AppEntityPage>
</template>
<style scoped>
.privacy-operator__block {
  display: grid;
  gap: var(--space-8);
  padding-top: var(--space-16);
  border-top: var(--control-stroke) solid var(--border);
}
.privacy-operator__block-title {
  font-size: var(--type-h3-size);
  font-weight: var(--type-h3-weight);
  letter-spacing: var(--type-h3-tracking);
  line-height: var(--type-h3-line);
  color: var(--text-1);
  overflow-wrap: anywhere;
}
</style>
