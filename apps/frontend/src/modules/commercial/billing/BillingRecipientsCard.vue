<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { sessionEpoch } from '@/core/auth/session';
import {
  parseRecipientAddress,
  type BillingRecipientDeployment,
  type BillingRecipientPage,
  type CommercialBillingApi,
} from '@/shared/api/commercial/billing';
import { useSensitiveAction, sensitiveFailure } from '@/shared/composables/useSensitiveAction';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import ReauthenticateDialog from '../security/ReauthenticateDialog.vue';

const props = defineProps<{ api: CommercialBillingApi; accountId: string }>();
const { t } = useI18n();
const open = ref(false);
const page = ref<BillingRecipientPage | null>(null);
const offset = ref(0);
const target = ref<BillingRecipientDeployment | null>(null);
const address = ref('');
const confirming = ref(false);
const { run, resume, cancel, busy, error, reauthOpen, needsMfaEnrollment } = useSensitiveAction([
  () => props.accountId,
  sessionEpoch,
  open,
]);
const failure = computed(() =>
  !error.value
    ? null
    : sensitiveFailure(error.value) === 'network'
      ? t('billing.operationUncertain')
      : resolveErrorMessage(error.value),
);
const columns = computed<AppDataTableColumn<BillingRecipientDeployment>[]>(() => [
  {
    key: 'installation',
    label: t('billingRecipient.installation'),
    mobile: 'primary',
    value: (row) => row.system_slug || row.installation_id,
  },
  {
    key: 'recipient',
    label: t('billingRecipient.address'),
    value: (row) =>
      row.organization_id && row.account_id
        ? [row.installation_id, row.organization_id, row.account_id].join(':')
        : null,
  },
  {
    key: 'status',
    label: t('billingRecipient.state'),
    value: (row) => t('billingRecipient.' + row.status),
  },
]);
const addressData = computed(() => parseRecipientAddress(address.value));
const valid = computed(
  () =>
    !!target.value &&
    (!!target.value.binding_id ||
      addressData.value?.installation_id === target.value.installation_id),
);
const actionLabel = computed(() =>
  t(target.value?.binding_id ? 'billingRecipient.revoke' : 'billingRecipient.assign'),
);
let read: AbortController | undefined;
onBeforeUnmount(() => read?.abort());
function rowMenu(row: BillingRecipientDeployment): ContextMenuItem[] {
  return row.binding_id
    ? [
        {
          id: 'revoke',
          label: t('billingRecipient.revoke'),
          danger: true,
          icon: 'close',
          disabled: busy.value,
        },
      ]
    : [{ id: 'assign', label: t('billingRecipient.assign'), icon: 'plus', disabled: busy.value }];
}
function choose(item: MenuItem, row: BillingRecipientDeployment) {
  if (busy.value || item.id !== (row.binding_id ? 'revoke' : 'assign')) return;
  target.value = row;
  address.value = '';
  confirming.value = true;
}
async function load(next = offset.value) {
  if (!open.value || busy.value) return;
  read?.abort();
  read = new AbortController();
  const signal = read.signal;
  await run(async (current) => {
    const result = await props.api.recipients(props.accountId, next, signal);
    current();
    offset.value = next;
    page.value = result;
  });
}
async function save() {
  const row = target.value;
  const data = addressData.value;
  if (!row || !valid.value || busy.value || !confirming.value) return;
  confirming.value = false;
  const done = await run(async () => {
    if (row.binding_id)
      await props.api.revokeRecipient(props.accountId, row.deployment_id, row.binding_id);
    else if (data) await props.api.grantRecipient(props.accountId, row.deployment_id, data);
  });
  // Reload separately so step-up during a read cannot replay a mutation.
  if (done) await load();
}
watch(open, (shown) => {
  if (shown) void load(0);
  else {
    read?.abort();
    page.value = null;
    offset.value = 0;
    address.value = '';
    target.value = null;
    confirming.value = false;
  }
});
</script>
<template>
  <AppPageSection>
    <AppDisclosure
      v-model="open"
      :label="t('billingRecipient.title')"
      :disabled="busy"
    >
      <AppDataTable
        v-if="open"
        :label="t('billingRecipient.title')"
        :columns="columns"
        :rows="page?.items ?? []"
        row-key="deployment_id"
        :pagination="{ offset, limit: 10, total: null, hasMore: page?.has_more, loading: busy }"
        :row-menu="rowMenu"
        :loading="busy && !page"
        :error="failure"
        :empty="t('billingRecipient.empty')"
        :refreshable="{ loading: busy, disabled: busy }"
        mobile-layout="accordion"
        @update:offset="load"
        @row-command="choose"
        @retry="load()"
      />
      <AppButton
        v-if="needsMfaEnrollment"
        :to="{ name: 'security', query: { billingAccount: accountId }, hash: '#commercial-mfa' }"
        variant="secondary"
      >
        {{ t('security.goToSecurity') }}
      </AppButton>
    </AppDisclosure>
    <AppConfirmDialog
      v-model="confirming"
      :title="actionLabel"
      :confirm-label="actionLabel"
      :confirm-disabled="!valid"
      :danger="!!target?.binding_id"
      :description="
        t(
          target?.binding_id
            ? 'billingRecipient.revokeDescription'
            : 'billingRecipient.assignDescription',
        )
      "
      @confirm="save"
    >
      <AppInput
        v-if="target && !target.binding_id"
        id="billing-recipient-address"
        v-model="address"
        :label="t('billingRecipient.address')"
        autocomplete="off"
        :maxlength="110"
        :error="address && !valid ? t('billingRecipient.invalid') : undefined"
        @keydown.enter.prevent="save"
      />
    </AppConfirmDialog>
    <ReauthenticateDialog
      v-model="reauthOpen"
      @authenticated="resume"
      @cancelled="cancel"
    />
  </AppPageSection>
</template>
