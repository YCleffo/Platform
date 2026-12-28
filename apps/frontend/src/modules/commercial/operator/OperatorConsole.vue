<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppMfaFields from '@/shared/ui/fields/AppMfaFields.vue';
import AppAuthFrame from '@/shared/ui/surfaces/AppAuthFrame.vue';
import AppSignInForm from '@/shared/ui/surfaces/AppSignInForm.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppTableToolbar from '@/shared/ui/data/AppTableToolbar.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import { formatMoney } from '@/shared/formatting/money';
import { formatDateTime } from '@/shared/formatting/date';
import { Eye } from '@/shared/ui/icons';
import OperationDialog from '@/modules/admin/workbench/OperationDialog.vue';
import RecordDetailsDialog from '@/modules/admin/workbench/RecordDetailsDialog.vue';
import { rowsFrom, type Operation } from '@/modules/admin/workbench/form';
import { operatorOperations } from './operations';
import {
  operatorHttp,
  operatorIdentity,
  operatorEpoch,
  operatorChallenge,
  loginOperator,
  loginOperatorWithPasskey,
  verifyOperator,
  clearOperator,
} from './session';
import OperatorSecurity from './OperatorSecurity.vue';
import { useOperatorPreference } from './useOperatorPreference';
import { readCollectionPagination } from '@/shared/ui/data/collectionPreferences';
const { t, te, locale } = useI18n();
const registries = {
  requests: '/operator/privacy/requests',
  incidents: '/operator/privacy/incidents',
  compensations: '/operator/compensations',
  refundRequests: '/operator/refund-requests',
  paymentReconciliations: '/operator/payment-reconciliations',
};
type Registry = keyof typeof registries;
type OperatorRow = Record<string, unknown>;
const email = ref('');
const password = ref('');
const code = ref('');
const recovery = ref('');
const mfaMode = ref<'totp' | 'recovery'>('totp');
const mfaFields = ref<InstanceType<typeof AppMfaFields> | null>(null);
const error = ref('');
const listError = ref('');
const busy = ref(false);
const passkey = ref<AbortController | null>(null);
const passkeySubmitted = ref(false);
const listBusy = ref(false);
const rows = ref<OperatorRow[]>([]);
const props = defineProps<{ requestCompensations?: boolean }>();
const tab = ref<Registry>(props.requestCompensations ? 'compensations' : 'requests');
const financeDenied = computed(
  () => props.requestCompensations && !!operatorIdentity.value && !operatorIdentity.value.finance,
);
watch(
  () => props.requestCompensations,
  (requested) => {
    tab.value = requested ? 'compensations' : 'requests';
  },
);
const details = ref<OperatorRow | null>(null);
const recordDetails = computed(() => {
  const row = details.value;
  if (!row || tab.value !== 'refundRequests') return { data: row, notice: '' };
  const { marker_not_found_at: checkedAt, ...data } = row;
  delete data.can_close_missing;
  delete data.can_resolve_late;
  delete data.late_provider_conflict;
  const decision = refundDecision(row);
  if (!decision) return { data, notice: '' };
  if (decision.late) return { data, notice: decision.hint };
  const notice =
    typeof checkedAt === 'string' && Number.isFinite(Date.parse(checkedAt))
      ? t('operator.refundMarkerNotFound', { date: formatDateTime(checkedAt, locale.value) })
      : t('operator.refundSearchUnconfirmed');
  return { data, notice, hint: decision.allowed ? decision.hint : '' };
});
const detailsOpen = ref(false);
const offset = ref(0);
const total = ref(0);
const selected = ref<Operation | null>(null);
const target = ref<Record<string, unknown>>({});
const open = ref(false);
let generation = 0;
let controller: AbortController | undefined;
const privacyTab = computed(() => tab.value === 'requests' || tab.value === 'incidents');
const canView = computed(
  () =>
    !financeDenied.value &&
    (privacyTab.value ? operatorIdentity.value?.privacy : operatorIdentity.value?.finance),
);
const { value: savedPagination, ready: preferencesReady } = useOperatorPreference(
  () => (canView.value ? `collections.operator.${tab.value}.pagination` : undefined),
  readCollectionPagination,
);
const pageSize = computed(() => savedPagination.value.size);
const tabItems = computed<AppTabItem[]>(() => {
  const values: Registry[] = [];
  if (operatorIdentity.value?.privacy) values.push('requests', 'incidents');
  if (operatorIdentity.value?.finance)
    values.push('compensations', 'refundRequests', 'paymentReconciliations');
  return values.map((value) => ({ value, label: t('operator.' + value) }));
});
const pagination = computed(() => ({
  offset: offset.value,
  limit: pageSize.value,
  selectPageSize: true,
  total: total.value,
  label: t('operator.' + tab.value),
  loading: listBusy.value,
}));
function selectTab(value: string): void {
  if (tabItems.value.some((item) => item.value === value)) tab.value = value as Registry;
}
function state(value: unknown): string {
  const key = String(value ?? '');
  return te('operator.states.' + key)
    ? t('operator.states.' + key)
    : te('workbench.options.' + key)
      ? t('workbench.options.' + key)
      : key || '—';
}
const columns = computed<AppDataTableColumn<OperatorRow>[]>(() => {
  const status: AppDataTableColumn<OperatorRow> = {
    key: 'status',
    label: t('operator.catalogEditor.statusHeading'),
    value: (row) => refundDecision(row)?.status ?? state(row.status),
  };
  switch (tab.value) {
    case 'requests':
      return [
        {
          key: 'request_type',
          label: t('workbench.fields.requestType'),
          value: (row) => state(row.request_type),
          mobile: 'primary',
        },
        {
          key: 'subject_kind',
          label: t('workbench.fields.subjectKind'),
          value: (row) => state(row.subject_kind),
        },
        { key: 'received_at', label: t('workbench.fields.receivedAt'), format: 'datetime' },
        status,
      ];
    case 'incidents':
      return [
        {
          key: 'detected_at',
          label: t('workbench.fields.detectedAt'),
          format: 'datetime',
          mobile: 'primary',
        },
        { key: 'initial_notification_due_at', label: t('operator.initialDue'), format: 'datetime' },
        {
          key: 'investigation_notification_due_at',
          label: t('operator.investigationDue'),
          format: 'datetime',
        },
        status,
      ];
    default:
      return [
        { key: 'account_name', label: t('operator.account'), mobile: 'primary' },
        {
          key: 'amount_minor',
          label: t('operator.amount'),
          align: 'end',
          value: (row) => {
            const amount =
              typeof row.amount_minor === 'string' && /^\d+$/.test(row.amount_minor)
                ? Number(row.amount_minor)
                : row.amount_minor;
            return typeof amount === 'number' &&
              Number.isSafeInteger(amount) &&
              typeof row.currency === 'string'
              ? formatMoney(amount, row.currency, locale.value)
              : null;
          },
        },
        ...(tab.value === 'compensations'
          ? [
              {
                key: 'compensation_status',
                label: t('operator.compensationState'),
                value: (row: OperatorRow) => state(row.compensation_status),
              },
              {
                key: 'attestation_status',
                label: t('operator.attestationState'),
                value: (row: OperatorRow) => state(row.attestation_status),
              },
            ]
          : [
              { key: 'payment_id', label: t('operator.paymentId') },
              { key: 'created_at', label: t('operator.createdAt'), format: 'datetime' as const },
              status,
            ]),
      ];
  }
});
function action(key: string): Operation {
  return operatorOperations.find((op) => op.key === 'commercial.' + key)!;
}
function refundDecision(row: OperatorRow) {
  if (tab.value !== 'refundRequests' || row.status !== 'manual_review') return null;
  if (row.late_provider_conflict === true) {
    return {
      late: true,
      allowed: row.can_resolve_late === true,
      id: 'resolveLateRefund',
      operation: action('resolveLateRefund'),
      status: t('operator.lateRefundState'),
      hint: t('operator.resolveLateRefundHint'),
    };
  }
  const compensation = typeof row.plan_change_id === 'string' && row.plan_change_id !== '';
  const close = action('closeMissingRefund');
  return {
    late: false,
    allowed: row.can_close_missing === true,
    id: 'closeMissingRefund',
    operation: compensation ? { ...close, label: 'operator.closeMissingCompensation' } : close,
    status: compensation ? t('operator.compensationReviewState') : undefined,
    hint: t(
      compensation ? 'operator.closeMissingCompensationHint' : 'operator.closeMissingRefundHint',
    ),
  };
}
function rowMenu(row: OperatorRow): ContextMenuItem[] {
  if (!canView.value) return [];
  const items: ContextMenuItem[] = [{ id: 'details', label: t('operator.references'), icon: Eye }];
  if (tab.value === 'requests' && ['submitted', 'in_review'].includes(String(row.status))) {
    items.push({ id: 'resolve', label: t('operator.resolve'), icon: 'check' });
  }
  if (tab.value === 'incidents' && row.status !== 'closed') {
    items.push(
      { id: 'event', label: t('operator.event'), icon: 'plus' },
      { id: 'close', label: t('operator.close'), icon: 'lock', danger: true },
    );
  }
  if (tab.value === 'refundRequests' && row.status === 'requested') {
    items.push(
      {
        id: 'approveRefund',
        label: t('operator.approveRefund'),
        icon: 'check-circle',
        danger: true,
      },
      { id: 'rejectRefund', label: t('operator.rejectRefund'), icon: 'close', danger: true },
    );
  }
  const decision = refundDecision(row);
  if (decision) {
    if (!decision.late) {
      items.push({ id: 'reconcileRefund', label: t('operator.reconcileRefund'), icon: 'restart' });
    }
    if (decision.allowed) {
      items.push({
        id: decision.id,
        label: t(decision.operation.label),
        icon: decision.late ? 'check-circle' : 'close',
        danger: true,
      });
    }
  }
  if (
    tab.value === 'paymentReconciliations' &&
    ['pending_reconciliation', 'manual_review'].includes(String(row.status))
  ) {
    items.push({ id: 'reconcilePayment', label: t('operator.reconcilePayment'), icon: 'restart' });
    if (row.status === 'manual_review')
      items.push({
        id: 'closeMissingPayment',
        label: t('operator.closeMissingPayment'),
        icon: 'close',
        danger: true,
      });
  }
  if (tab.value === 'compensations') {
    if (!row.attestation_id && row.compensation_status === 'recovery_required') {
      items.push({ id: 'propose', label: t('operator.propose'), icon: 'file-text' });
    }
    if (row.attestation_id)
      items.push({ id: 'current', label: t('operator.current'), icon: 'info' });
    if (
      row.attestation_status === 'proposed' &&
      row.proposed_by !== operatorIdentity.value?.user.id
    ) {
      items.push(
        { id: 'approve', label: t('operator.approve'), icon: 'check-circle' },
        { id: 'reject', label: t('operator.reject'), icon: 'close', danger: true },
      );
    }
  }
  return items;
}
function selectRowAction(item: MenuItem, row: OperatorRow): void {
  if (!rowMenu(row).some((entry) => entry.id === item.id)) return;
  if (item.id === 'details') {
    details.value = row;
    detailsOpen.value = true;
  } else start(action(item.id), row);
}
async function login(withPasskey = false): Promise<void> {
  if (busy.value) return;
  const hasChallenge = Boolean(operatorChallenge.value);
  const isRecovery = mfaMode.value === 'recovery';
  const value = (isRecovery ? recovery.value : code.value).trim();
  if (hasChallenge && (isRecovery ? !value : !/^\d{6}$/.test(value))) {
    error.value = t(isRecovery ? 'validation.required' : 'coreAuth.totpInvalid');
    mfaFields.value?.focus();
    return;
  }
  busy.value = true;
  error.value = '';
  try {
    if (hasChallenge) {
      await verifyOperator(value, isRecovery, () => mfaFields.value?.showSuccess());
    } else if (withPasskey) {
      passkey.value = new AbortController();
      await loginOperatorWithPasskey(passkey.value.signal, () => {
        passkeySubmitted.value = true;
      });
    } else await loginOperator(email.value, password.value);
  } catch (e) {
    if (!passkey.value?.signal.aborted) error.value = resolveErrorMessage(e);
  } finally {
    passkey.value = null;
    passkeySubmitted.value = false;
    password.value = '';
    code.value = '';
    recovery.value = '';
    busy.value = false;
    if (hasChallenge && operatorChallenge.value) await nextTick(() => mfaFields.value?.focus());
  }
}

watch(
  operatorEpoch,
  () => {
    code.value = '';
    recovery.value = '';
    mfaMode.value = 'totp';
    error.value = '';
  },
  { flush: 'sync' },
);
async function load(): Promise<void> {
  controller?.abort();
  const version = ++generation;
  const epoch = operatorEpoch.value;
  rows.value = [];
  listError.value = '';
  if (!canView.value) return;
  listBusy.value = true;
  const request = new AbortController();
  controller = request;
  const timer = setTimeout(() => request.abort(), 10000);
  try {
    const path = registries[tab.value];
    const result = rowsFrom(
      await operatorHttp.get<unknown>(path, {
        query: { limit: pageSize.value, offset: offset.value },
        signal: request.signal,
        retryTransient: false,
      }),
    );
    if (version !== generation || epoch !== operatorEpoch.value) return;
    if (offset.value > 0 && offset.value >= result.total) {
      const next = Math.floor(Math.max(0, result.total - 1) / pageSize.value) * pageSize.value;
      setOffset(next);
      return;
    }
    rows.value = result.items;
    total.value = result.total;
  } catch (e) {
    if (version === generation && epoch === operatorEpoch.value) {
      listError.value = resolveErrorMessage(e);
      if (e instanceof ApiError && [401, 403, 404].includes(e.status)) {
        rows.value = [];
        open.value = false;
      }
    }
  } finally {
    clearTimeout(timer);
    if (version === generation) listBusy.value = false;
  }
}
function start(op: Operation, row: Record<string, unknown> = {}): void {
  if (open.value || !canView.value) return;
  const decision = refundDecision(row);
  const review = decision?.operation.key === op.key ? decision : null;
  selected.value = review?.operation ?? op;
  target.value = {
    ...row,
    label:
      tab.value === 'refundRequests' || tab.value === 'paymentReconciliations'
        ? [
            row.account_name,
            formatMoney(Number(row.amount_minor), String(row.currency), locale.value),
            row.payment_id,
            row.id,
            ...(review ? [review.hint] : []),
          ].join(' · ')
        : row.label,
    attestationId: row.attestation_id,
    externalTransactionReference: row.external_transaction_reference ?? '',
    documentReference: row.document_reference ?? '',
    documentSha256: row.document_sha256 ?? '',
  };
  open.value = true;
}
async function run(
  op: Operation,
  path: string,
  body: Record<string, unknown>,
  signal: AbortSignal,
): Promise<unknown> {
  if (
    op.key === 'commercial.intake' &&
    ((body.subjectKind === 'billing_contact' && !body.billingProfileId) ||
      (body.subjectKind === 'financial_snapshot' && !body.invoiceId && !body.receiptId))
  )
    throw new ApiError(422, 'validation_failed', t('operator.bindingRequired'));
  return operatorHttp.request<unknown>(path, {
    method: op.method,
    body: op.method === 'GET' ? undefined : body,
    signal,
    retryTransient: false,
  });
}
function setOffset(next: number): void {
  offset.value = Math.max(0, next);
  savedPagination.value = { size: pageSize.value, offset: offset.value };
  void load();
}
function selectPageSize(size: number): void {
  offset.value = 0;
  savedPagination.value = { size, offset: 0 };
  void load();
}
watch(
  [operatorIdentity, tab, preferencesReady],
  () => {
    if (operatorIdentity.value) email.value = '';
    offset.value = savedPagination.value.offset;
    total.value = 0;
    rows.value = [];
    detailsOpen.value = false;
    details.value = null;
    open.value = false;
    selected.value = null;
    target.value = {};
    const first = tabItems.value[0];
    if (!canView.value && first && !financeDenied.value) {
      selectTab(first.value);
    } else if (canView.value && preferencesReady.value) {
      void load();
    } else {
      controller?.abort();
      generation++;
      listBusy.value = !!canView.value;
    }
  },
  { immediate: true },
);
onBeforeUnmount(() => {
  generation++;
  controller?.abort();
  passkey.value?.abort();
  if (busy.value && !operatorIdentity.value) clearOperator();
  password.value = '';
  code.value = '';
  recovery.value = '';
  rows.value = [];
});
</script>
<template>
  <AppAuthFrame v-if="!operatorIdentity">
    <AppSignInForm
      v-model:email="email"
      v-model:password="password"
      :title="t(operatorChallenge ? 'auth.mfaTitle' : 'operator.signIn')"
      :context="operatorChallenge ? undefined : t('operator.boundary')"
      :submit-label="operatorChallenge ? t('auth.mfaSubmit') : undefined"
      :email-id="operatorChallenge ? undefined : 'operator-email'"
      :password-id="operatorChallenge ? undefined : 'operator-password'"
      passkey
      :submitting="busy && !passkey"
      :disabled="!!passkey"
      :passkey-pending="!!passkey"
      :passkey-submitted="passkeySubmitted"
      :error="error"
      native-validation
      @passkey="login(true)"
      @cancel-passkey="passkey?.abort()"
      @submit="login()"
    >
      <template #challenge>
        <AppMfaFields
          ref="mfaFields"
          v-model:mode="mfaMode"
          v-model:code="code"
          v-model:recovery="recovery"
          totp-id="operator-code"
          recovery-id="operator-recovery-code"
          toggle-recovery-id="operator-recovery"
          :invalid="Boolean(error)"
          :disabled="busy"
          @edit="error = ''"
          @completed="login()"
        />
      </template>
      <template
        v-if="operatorChallenge"
        #footer
      >
        <AppButton
          block
          variant="ghost"
          :disabled="busy"
          @click="clearOperator"
        >
          {{ t('common.cancel') }}
        </AppButton>
      </template>
    </AppSignInForm>
  </AppAuthFrame>
  <AppCollectionPage
    v-else
    :title="t('operator.registryTitle')"
    :access-denied="financeDenied"
    width="wide"
    :show-pagination="false"
  >
    <template
      v-if="tabItems.length"
      #toolbar
    >
      <AppTableToolbar
        :label="t('operator.registryTitle')"
        :pagination="pagination"
        @update:offset="setOffset"
        @update:page-size="selectPageSize"
      >
        <template #actions="{ compact }">
          <AppButton
            v-if="privacyTab"
            :key="tab"
            leading-icon="plus"
            @click="start(action(tab === 'requests' ? 'intake' : 'detect'))"
          >
            {{ t(tab === 'requests' ? 'operator.intake' : 'operator.detect') }}
          </AppButton>
          <AppButton
            key="refresh"
            icon="restart"
            :show-label="compact"
            :label="t('configuration.refresh')"
            variant="secondary"
            :loading="listBusy"
            @click="load"
          />
        </template>
      </AppTableToolbar>
    </template>
    <AppTabs
      v-if="tabItems.length"
      class="operator-console__tabs"
      :model-value="tab"
      :items="tabItems"
      :label="t('operator.registryTitle')"
      scrollable
      @update:model-value="selectTab"
    >
      <template #panel="{ value }">
        <AppDataTable
          :key="value"
          :columns="columns"
          :pagination="pagination"
          external-toolbar
          :rows="rows"
          :row-key="(row) => String(row.id)"
          :label="t('operator.' + value)"
          :loading="listBusy"
          :error="listError"
          :empty="t('operator.registryEmpty.' + value + '.title')"
          :empty-description="t('operator.registryEmpty.' + value + '.description')"
          :row-menu="rowMenu"
          mobile-layout="accordion"
          @retry="load"
          @row-command="selectRowAction"
        >
          <template #cell-status="{ row, value: status }">
            <AppBadge
              :variant="
                ['completed', 'closed'].includes(String(row.status)) ? 'success' : 'warning'
              "
            >
              {{ status }}
            </AppBadge>
          </template>
        </AppDataTable>
      </template>
    </AppTabs>
    <AppPageSection v-else-if="operatorIdentity?.catalog">
      <AppEmptyState :title="t('operator.noRegistries')">
        <AppButton
          variant="secondary"
          :to="{ name: 'operator-catalog' }"
        >
          {{ t('operator.catalog') }}
        </AppButton>
      </AppEmptyState>
    </AppPageSection>
    <OperatorSecurity manage-passkeys />
    <template #overlays>
      <RecordDetailsDialog
        v-model="detailsOpen"
        :title="t('operator.references')"
        :data="recordDetails.data"
      >
        <template
          v-if="details"
          #notice
        >
          <p v-if="recordDetails.notice">{{ recordDetails.notice }}</p>
          <p v-if="recordDetails.hint">{{ recordDetails.hint }}</p>
          <p
            v-if="
              tab === 'compensations' &&
              details.attestation_status === 'proposed' &&
              details.proposed_by === operatorIdentity?.user.id
            "
          >
            {{ t('operator.secondOperator') }}
          </p>
        </template>
      </RecordDetailsDialog>
      <OperationDialog
        v-model="open"
        :operation="selected"
        :row="target"
        :run="run"
        :session-key="`${operatorEpoch}:${operatorIdentity?.privacy}:${operatorIdentity?.finance}`"
        @done="load"
      >
        <template #authorization><OperatorSecurity /></template>
      </OperationDialog>
    </template>
  </AppCollectionPage>
</template>
