<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { createPaymentProviderApi } from '@/shared/api/commercial/paymentProviders';
import { formatDateTime } from '@/shared/formatting/date';
import MerchantFields from './MerchantFields.vue';
import { useMerchantProfile } from './useMerchantProfile';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppSettingsRow from '@/shared/ui/settings/AppSettingsRow.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppPasswordInput from '@/shared/ui/fields/AppPasswordInput.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import { receiptVatLabel } from '../billing/receiptDocument';
import { operatorHttp } from './session';
import { useIntegrationSettings } from './useIntegrationSettings';
import OperatorSecurity from './OperatorSecurity.vue';

const { t, te, locale } = useI18n();
const api = createPaymentProviderApi(operatorHttp);
const {
  items,
  provider,
  selected,
  allowed,
  loading,
  busy,
  error,
  actionError,
  success,
  reauth,
  load,
  save,
  clearFeedback,
} = useIntegrationSettings('finance', api.list, api.update, (reason) => {
  if (reason.code === 'provider_authentication_failed') return 'operator.payments.badKey';
  if (reason.status === 409) return 'operator.payments.conflict';
  if (reason.status === 422) return 'operator.payments.invalid';
  return reason.status >= 500 ? 'operator.payments.unavailable' : null;
});

const { seller, confirmed, sellerDirty, sellerValid } = useMerchantProfile(selected);
const secret = ref('');
const shop = ref('');
const test = ref(true);
const vat = ref('');
const tax = ref('');
const subject = ref('service');
const confirmDisable = ref(false);
const providerOptions = computed(() =>
  items.value.map((item) => ({
    value: item.provider,
    label: te(`billing.providers.${item.provider}`)
      ? t(`billing.providers.${item.provider}`)
      : item.provider,
  })),
);
const vatOptions = computed(() =>
  [1, 2, 3, 5, 7, 8, 9, 10, 11, 12].map((code) => ({
    value: String(code),
    label: receiptVatLabel(code, t),
  })),
);
const taxOptions = computed(() =>
  [1, 2, 3, 5, 6].map((code) => ({
    value: String(code),
    label: t(`billing.receiptDocument.tax.${code}`),
  })),
);
const subjectOptions = computed(() =>
  ['service', 'property_right', 'intellectual_activity'].map((value) => ({
    value,
    label: t(`billing.receiptDocument.subject.${value}`),
  })),
);
const hasKey = computed(() => selected.value?.has_key && selected.value.shop_id === shop.value);
const connectionDirty = computed(() => {
  const stored = selected.value;
  if (!stored) return false;
  return (
    !!secret.value ||
    shop.value !== (stored.shop_id ?? '') ||
    test.value !== (stored.test ?? true) ||
    vat.value !== String(stored.vat_code ?? '') ||
    tax.value !== String(stored.tax_system_code ?? '') ||
    subject.value !== (stored.payment_subject ?? 'service')
  );
});
const dirty = computed(() => connectionDirty.value || sellerDirty.value);
const valid = computed(
  () =>
    !!shop.value.trim() &&
    (hasKey.value || !!secret.value) &&
    !!vat.value &&
    !!tax.value &&
    sellerValid.value,
);
const methods = computed(() =>
  selected.value?.methods
    .map((method) =>
      method === 'bank_card'
        ? t('billing.bankCard')
        : te(`billing.${method}`)
          ? t(`billing.${method}`)
          : method,
    )
    .join(' · '),
);

watch([secret, shop, test, vat, tax, subject, seller, confirmed], clearFeedback, {
  deep: true,
  flush: 'sync',
});
watch(
  selected,
  (item) => {
    secret.value = '';
    confirmDisable.value = false;
    shop.value = item?.shop_id ?? '';
    vat.value = String(item?.vat_code ?? '');
    tax.value = String(item?.tax_system_code ?? '');
    subject.value = item?.payment_subject ?? 'service';
    test.value = item?.test ?? true;
  },
  { immediate: true, flush: 'sync' },
);
onBeforeUnmount(() => {
  secret.value = '';
});

async function submit() {
  if (!valid.value || !selected.value) return;
  await save(
    {
      revision: selected.value.revision,
      enabled: true,
      test: test.value,
      shop_id: shop.value.trim(),
      ...(secret.value ? { secret_key: secret.value } : {}),
      vat_code: Number(vat.value),
      tax_system_code: Number(tax.value),
      payment_subject: subject.value,
      seller: { ...seller.value },
    },
    'operator.payments.saved',
  );
}

async function publishDocuments() {
  if (!selected.value || selected.value.has_key || connectionDirty.value || !sellerValid.value)
    return;
  await save(
    {
      action: 'publish_documents',
      revision: 0,
      publication_id: selected.value.publication_id,
      seller: { ...seller.value },
    },
    'operator.payments.published',
  );
}

async function disable() {
  if (!selected.value?.enabled) return;
  await save(
    { revision: selected.value.revision, enabled: false },
    'operator.payments.disconnected',
  );
}
</script>

<template>
  <AppFormPage
    :title="t('operator.payments.title')"
    :loading="loading"
    :error="error"
    :error-kind="allowed ? undefined : 'access-denied'"
    :submitting="busy"
    :action-error="actionError"
    :success="success"
    :unsaved="dirty"
    guard-unsaved
    :submit-label="t('operator.payments.publish')"
    :show-actions="!!selected"
    :show-cancel="false"
    :submit-disabled="!valid"
    @retry="load"
    @submit="submit"
  >
    <template
      v-if="selected"
      #status
    >
      <AppBadge :variant="selected.enabled ? 'success' : 'neutral'">
        {{ t(selected.enabled ? 'operator.payments.active' : 'operator.payments.disabled') }}
      </AppBadge>
    </template>
    <template
      v-if="selected"
      #header-actions
    >
      <AppButton
        v-if="selected.publication_id"
        variant="secondary"
        :to="{ name: 'legal', params: { id: selected.publication_id, document: 'offer' } }"
        target="_blank"
        rel="noopener noreferrer"
      >
        {{ t('billing.legal') }}
      </AppButton>
      <AppButton
        v-if="selected.enabled"
        variant="danger"
        :disabled="busy || dirty"
        @click="confirmDisable = true"
      >
        {{ t('operator.payments.disconnect') }}
      </AppButton>
    </template>
    <AppSettingsSection
      v-if="selected"
      :title="t('operator.payments.connection')"
    >
      <AppDropdown
        v-if="items.length > 1"
        id="provider"
        :model-value="provider"
        :options="providerOptions"
        :label="t('billing.paymentProvider')"
        show-label
        :disabled="busy || dirty"
        @update:model-value="provider = String($event)"
      />
      <AppSettingsRow
        :label="providerOptions.find((item) => item.value === provider)?.label ?? provider"
        :description="
          selected.verified_at
            ? t('operator.payments.checked', { date: formatDateTime(selected.verified_at, locale) })
            : undefined
        "
      >
        <span v-if="methods">{{ methods }}</span>
      </AppSettingsRow>
      <AppInput
        id="payment-shop"
        v-model="shop"
        :label="t('operator.payments.shop')"
        required
        :disabled="busy"
        autocomplete="off"
      />
      <AppPasswordInput
        id="payment-secret"
        v-model="secret"
        :label="t('operator.payments.secret')"
        :required="!hasKey"
        :hint="hasKey ? t('operator.payments.replace') : undefined"
        autocomplete="new-password"
        :disabled="busy"
      />
      <AppDropdown
        id="payment-environment"
        :model-value="test ? 'test' : 'live'"
        :options="[
          { value: 'test', label: t('operator.payments.test') },
          { value: 'live', label: t('operator.payments.live') },
        ]"
        :label="t('operator.payments.environment')"
        show-label
        :disabled="busy"
        @update:model-value="test = $event === 'test'"
      />
    </AppSettingsSection>
    <AppSettingsSection
      v-if="selected"
      :title="t('operator.payments.fiscal')"
    >
      <AppDropdown
        id="payment-tax"
        :model-value="tax"
        :options="taxOptions"
        :label="t('operator.payments.taxSystem')"
        show-label
        :disabled="busy"
        @update:model-value="tax = String($event)"
      />
      <AppDropdown
        id="payment-vat"
        :model-value="vat"
        :options="vatOptions"
        :label="t('operator.payments.vat')"
        show-label
        :disabled="busy"
        @update:model-value="vat = String($event)"
      />
      <AppDropdown
        id="payment-subject"
        :model-value="subject"
        :options="subjectOptions"
        :label="t('operator.payments.subject')"
        show-label
        :disabled="busy"
        @update:model-value="subject = String($event)"
      />
    </AppSettingsSection>
    <MerchantFields
      v-if="selected"
      v-model:seller="seller"
      v-model:confirmed="confirmed"
      :busy="busy"
    />
    <AppButton
      v-if="selected && !selected.has_key"
      type="button"
      variant="secondary"
      :disabled="busy || connectionDirty || !sellerValid"
      @click="publishDocuments"
    >
      {{ t('operator.payments.publishDocuments') }}
    </AppButton>
    <AppSettingsSection
      v-if="!selected"
      :empty="t('operator.payments.noProviders')"
    />
  </AppFormPage>
  <AppConfirmDialog
    v-model="confirmDisable"
    :title="t('operator.payments.disconnect')"
    :description="t('operator.payments.disconnectInfo')"
    :confirm-label="t('operator.payments.disconnect')"
    :busy="busy"
    :action-error="actionError"
    danger
    @confirm="disable"
  />
  <AppDialog
    v-model="reauth"
    :title="t('operator.sessionSecurity')"
    @update:model-value="
      (value) => {
        if (!value && error) load();
      }
    "
  >
    <OperatorSecurity />
  </AppDialog>
</template>
