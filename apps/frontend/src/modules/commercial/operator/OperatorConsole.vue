<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppMfaFields from '@/shared/ui/fields/AppMfaFields.vue';
import AppAuthFrame from '@/shared/ui/surfaces/AppAuthFrame.vue';
import AppSignInForm from '@/shared/ui/surfaces/AppSignInForm.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import type { MenuItem } from '@/shared/ui/menus/types';
import { formatMoney } from '@/shared/formatting/money';
import { formatDateTime } from '@/shared/formatting/date';
import OperationDialog from '@/modules/admin/workbench/OperationDialog.vue';
import RecordView from '@/modules/admin/workbench/RecordView.vue';
import { rowsFrom, type Operation } from '@/modules/admin/workbench/form';
import { operatorOperations } from './operations';
import {
  operatorHttp,
  operatorIdentity,
  operatorEpoch,
  operatorChallenge,
  loginOperator,
  verifyOperator,
  clearOperator,
} from './session';
import OperatorSecurity from './OperatorSecurity.vue';
const { t, te, locale } = useI18n();
const email = ref('');
const password = ref('');
const code = ref('');
const recovery = ref('');
const mfaMode = ref<'totp' | 'recovery'>('totp');
const mfaFields = ref<InstanceType<typeof AppMfaFields> | null>(null);
const error = ref('');
const busy = ref(false);
const listBusy = ref(false);
const rows = ref<Record<string, unknown>[]>([]);
const tab = ref<'requests' | 'incidents' | 'compensations'>('requests');
const offset = ref(0);
const total = ref(0);
const selected = ref<Operation | null>(null);
const target = ref<Record<string, unknown>>({});
const open = ref(false);
let generation = 0;
let controller: AbortController | undefined;
const canView = computed(() =>
  tab.value === 'compensations' ? operatorIdentity.value?.finance : operatorIdentity.value?.privacy,
);
const tabItems = computed<AppTabItem[]>(() => {
  const values: Array<'requests' | 'incidents' | 'compensations'> = [];
  if (operatorIdentity.value?.privacy) values.push('requests', 'incidents');
  if (operatorIdentity.value?.finance) values.push('compensations');
  return values.map((value) => ({ value, label: t('operator.' + value) }));
});
function selectTab(value: string): void {
  tab.value = value as 'requests' | 'incidents' | 'compensations';
}
function state(value: unknown): string {
  const key = String(value ?? '');
  return te('operator.states.' + key)
    ? t('operator.states.' + key)
    : te('workbench.options.' + key)
      ? t('workbench.options.' + key)
      : key || '—';
}
function summary(row: Record<string, unknown>): { label: string; value: string }[] {
  if (tab.value === 'compensations') {
    const amount =
      typeof row.amount_minor === 'number'
        ? row.amount_minor
        : typeof row.amount_minor === 'string' && /^\d+$/.test(row.amount_minor)
          ? Number(row.amount_minor)
          : NaN;
    return [
      {
        label: t('operator.amount'),
        value:
          Number.isSafeInteger(amount) && typeof row.currency === 'string'
            ? formatMoney(amount, row.currency, locale.value)
            : '—',
      },
      { label: t('operator.compensationState'), value: state(row.compensation_status) },
      { label: t('operator.attestationState'), value: state(row.attestation_status) },
    ];
  }
  if (tab.value === 'requests')
    return [
      { label: t('workbench.fields.requestType'), value: state(row.request_type) },
      { label: t('workbench.fields.subjectKind'), value: state(row.subject_kind) },
      {
        label: t('workbench.fields.receivedAt'),
        value: formatDateTime(
          typeof row.received_at === 'string' ? row.received_at : null,
          locale.value,
        ),
      },
    ];
  return [
    {
      label: t('workbench.fields.detectedAt'),
      value: formatDateTime(
        typeof row.detected_at === 'string' ? row.detected_at : null,
        locale.value,
      ),
    },
    {
      label: t('operator.initialDue'),
      value: formatDateTime(
        typeof row.initial_notification_due_at === 'string'
          ? row.initial_notification_due_at
          : null,
        locale.value,
      ),
    },
    {
      label: t('operator.investigationDue'),
      value: formatDateTime(
        typeof row.investigation_notification_due_at === 'string'
          ? row.investigation_notification_due_at
          : null,
        locale.value,
      ),
    },
  ];
}
function action(key: string): Operation {
  return operatorOperations.find((op) => op.key === 'commercial.' + key)!;
}
function rowMenu(row: Record<string, unknown>): MenuItem[] {
  if (!canView.value) return [];
  if (tab.value === 'incidents' && row.status !== 'closed')
    return [{ id: 'close', label: t('operator.close'), danger: true }];
  if (tab.value !== 'compensations') return [];
  const items: MenuItem[] = [];
  if (row.attestation_id) items.push({ id: 'current', label: t('operator.current') });
  if (
    row.attestation_status === 'proposed' &&
    row.proposed_by !== operatorIdentity.value?.user.id
  ) {
    if (items.length) items.push({ id: 'divider', kind: 'separator', label: '' });
    items.push({ id: 'reject', label: t('operator.reject'), danger: true });
  }
  return items;
}
function selectRowAction(row: Record<string, unknown>, item: MenuItem): void {
  if (rowMenu(row).some((entry) => entry.id === item.id && entry.kind !== 'separator'))
    start(action(item.id), row);
}
async function login(): Promise<void> {
  if (busy.value) return;
  const isRecovery = mfaMode.value === 'recovery';
  const value = (isRecovery ? recovery.value : code.value).trim();
  if (operatorChallenge.value && (isRecovery ? !value : !/^\d{6}$/.test(value))) {
    error.value = t(isRecovery ? 'validation.required' : 'coreAuth.totpInvalid');
    mfaFields.value?.focus();
    return;
  }
  busy.value = true;
  error.value = '';
  try {
    if (operatorChallenge.value) await verifyOperator(value, isRecovery);
    else await loginOperator(email.value, password.value);
  } catch (e) {
    error.value = resolveErrorMessage(e);
  } finally {
    password.value = '';
    code.value = '';
    recovery.value = '';
    busy.value = false;
    if (operatorChallenge.value) await nextTick(() => mfaFields.value?.focus());
  }
}

function restartLogin(): void {
  clearOperator();
  code.value = '';
  recovery.value = '';
  mfaMode.value = 'totp';
  error.value = '';
}
async function load(): Promise<void> {
  controller?.abort();
  const version = ++generation;
  const epoch = operatorEpoch.value;
  rows.value = [];
  error.value = '';
  if (!canView.value) return;
  listBusy.value = true;
  controller = new AbortController();
  const timer = setTimeout(() => controller?.abort(), 10000);
  try {
    const path =
      tab.value === 'compensations' ? '/operator/compensations' : '/operator/privacy/' + tab.value;
    const result = rowsFrom(
      await operatorHttp.get<unknown>(path, {
        query: { limit: 25, offset: offset.value },
        signal: controller.signal,
        retryTransient: false,
      }),
    );
    if (version !== generation || epoch !== operatorEpoch.value) return;
    rows.value = result.items;
    total.value = result.total;
  } catch (e) {
    if (version === generation) {
      error.value = resolveErrorMessage(e);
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
  selected.value = op;
  target.value = {
    ...row,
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
function page(delta: number): void {
  offset.value = Math.max(0, offset.value + delta * 25);
  void load();
}
function setOffset(next: number): void {
  offset.value = Math.max(0, next);
  void load();
}
watch(
  () => [operatorIdentity.value, tab.value],
  () => {
    offset.value = 0;
    rows.value = [];
    open.value = false;
    selected.value = null;
    target.value = {};
    if (operatorIdentity.value) {
      if (!canView.value) tab.value = operatorIdentity.value.privacy ? 'requests' : 'compensations';
      void load();
    } else {
      controller?.abort();
      generation++;
      open.value = false;
    }
  },
);
onBeforeUnmount(() => {
  generation++;
  controller?.abort();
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
      :submitting="busy"
      :error="error"
      native-validation
      @submit="login"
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
          @click="restartLogin"
        >
          {{ t('common.cancel') }}
        </AppButton>
      </template>
    </AppSignInForm>
  </AppAuthFrame>
  <AppPage
    v-else
    class="operator-console"
    width="standard"
  >
    <template #header>
      <AppPageHeader :title="t('operator.title')" />
    </template>
    <template v-if="operatorIdentity">
      <p>{{ operatorIdentity.user.email }}</p>
      <OperatorSecurity />
      <AppTabs
        class="operator-console__tabs"
        :model-value="tab"
        :items="tabItems"
        :label="t('operator.title')"
        @update:model-value="selectTab"
      />
      <AppToolbar :label="t('operator.title')">
        <template #actions>
          <AppButton
            v-if="tab === 'requests'"
            :disabled="listBusy || !!error"
            @click="start(action('intake'))"
          >
            {{ t('operator.intake') }}
          </AppButton>
          <AppButton
            v-if="tab === 'incidents'"
            :disabled="listBusy || !!error"
            @click="start(action('detect'))"
          >
            {{ t('operator.detect') }}
          </AppButton>
          <AppButton
            icon="restart"
            :label="t('configuration.refresh')"
            variant="secondary"
            :loading="listBusy"
            @click="load"
          />
        </template>
      </AppToolbar>
      <p v-if="!rows.length && !listBusy && !error">{{ t('workbench.noRecords') }}</p>
      <AppPageSection
        v-for="row in rows"
        :key="String(row.id)"
        :title="
          tab === 'compensations'
            ? String(row.account_name || t('operator.compensations'))
            : t(tab === 'requests' ? 'operator.requestTitle' : 'operator.incidentTitle')
        "
      >
        <template #actions>
          <AppBadge
            :variant="
              ['completed', 'closed', 'approved', 'refunded'].includes(String(row.status))
                ? 'success'
                : 'warning'
            "
          >
            {{ state(row.status) }}
          </AppBadge>
          <AppContextMenu
            v-if="rowMenu(row).length"
            show-trigger
            :contextual="false"
            :items="rowMenu(row)"
            :label="t('menus.actionsFor', { name: row.account_name || row.id })"
            @select="selectRowAction(row, $event)"
          />
        </template>
        <dl class="operator-console__summary">
          <div
            v-for="entry in summary(row)"
            :key="entry.label"
          >
            <dt>{{ entry.label }}</dt>
            <dd>{{ entry.value }}</dd>
          </div>
        </dl>
        <AppDisclosure
          class="operator-console__references"
          :label="t('operator.references')"
        >
          <RecordView :data="row" />
        </AppDisclosure>
        <div class="operator-console__actions">
          <AppButton
            v-if="tab === 'requests' && ['submitted', 'in_review'].includes(String(row.status))"
            variant="secondary"
            @click="start(action('resolve'), row)"
          >
            {{ t('operator.resolve') }}
          </AppButton>
          <template v-if="tab === 'incidents' && row.status !== 'closed'">
            <AppButton
              variant="secondary"
              @click="start(action('event'), row)"
            >
              {{ t('operator.event') }}
            </AppButton>
          </template>
          <template v-if="tab === 'compensations'">
            <AppButton
              v-if="!row.attestation_id && row.compensation_status === 'recovery_required'"
              @click="start(action('propose'), row)"
            >
              {{ t('operator.propose') }}
            </AppButton>
            <template v-if="row.attestation_status === 'proposed'">
              <p v-if="row.proposed_by === operatorIdentity.user.id">
                {{ t('operator.secondOperator') }}
              </p>
              <AppButton
                v-else
                variant="secondary"
                @click="start(action('approve'), row)"
              >
                {{ t('operator.approve') }}
              </AppButton>
            </template>
          </template>
        </div>
      </AppPageSection>
      <AppPagination
        :offset="offset"
        :limit="25"
        :total="total"
        :label="t('operator.title')"
        :loading="listBusy"
        @prev="page(-1)"
        @next="page(1)"
        @update:offset="setOffset"
      />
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
    <p
      v-if="error"
      class="operator-console__error"
      role="alert"
    >
      {{ error }}
    </p>
  </AppPage>
</template>
<style scoped>
.operator-console__summary {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(200px, 100%), 1fr));
  gap: var(--space-16);
}
.operator-console__summary dt {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}
.operator-console__summary dd {
  margin-top: var(--space-4);
}
.operator-console__references {
  color: var(--text-2);
}
.operator-console__actions {
  display: flex;
  gap: var(--space-8);
  flex-wrap: wrap;
  align-items: center;
  margin-top: var(--space-12);
}
.operator-console__error {
  color: var(--danger);
}
</style>
