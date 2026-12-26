<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { createSiteAnalyticsApi } from '@/shared/api/commercial/siteAnalytics';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppPasswordInput from '@/shared/ui/fields/AppPasswordInput.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import { operatorHttp } from './session';
import { useIntegrationSettings } from './useIntegrationSettings';
import { useMerchantProfile } from './useMerchantProfile';
import MerchantFields from './MerchantFields.vue';
import OperatorSecurity from './OperatorSecurity.vue';
import SiteTrafficReport from './SiteTrafficReport.vue';

const { t, te } = useI18n();
const api = createSiteAnalyticsApi(operatorHttp);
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
} = useIntegrationSettings('privacy', api.list, api.update, (reason) => {
  if (reason.status === 403 && reason.code === 'http_error') return 'analytics.site.tokenDenied';
  if (reason.status === 409) return 'analytics.site.conflict';
  if (reason.status === 422) return 'analytics.site.invalid';
  return reason.status >= 500 ? 'analytics.site.unavailable' : null;
});
const { seller, confirmed, sellerDirty, sellerValid } = useMerchantProfile(selected);
const counter = ref('');
const property = ref('');
const credential = ref('');
const clear = ref(false);
const google = computed(() => provider.value === 'google_analytics');
const options = computed(() =>
  items.value.map((item) => ({
    value: item.provider,
    label: te(`analytics.site.providers.${item.provider}`)
      ? t(`analytics.site.providers.${item.provider}`)
      : item.provider,
  })),
);
const dirty = computed(
  () =>
    !!selected.value &&
    (counter.value !== (selected.value.counter_id ?? '') ||
      property.value !== (selected.value.property_id ?? '') ||
      !!credential.value ||
      clear.value ||
      sellerDirty.value),
);
const valid = computed(
  () =>
    !!counter.value.trim() &&
    sellerValid.value &&
    (!google.value || !credential.value || !!property.value.trim()),
);
watch([counter, property, credential, clear, seller, confirmed], clearFeedback, {
  deep: true,
  flush: 'sync',
});
watch(
  selected,
  (item) => {
    counter.value = item?.counter_id ?? '';
    property.value = item?.property_id ?? '';
    credential.value = '';
    clear.value = false;
  },
  { immediate: true, flush: 'sync' },
);
onBeforeUnmount(() => {
  credential.value = '';
});

async function submit() {
  if (!valid.value || !selected.value) return;
  await save(
    {
      revision: selected.value.revision,
      enabled: true,
      counter_id: counter.value.trim(),
      property_id: property.value.trim() || null,
      ...(credential.value ? { report_key: credential.value.trim() } : {}),
      ...(clear.value ? { clear_report_key: true } : {}),
      seller: { ...seller.value },
    },
    'analytics.site.saved',
  );
}

async function disable() {
  if (selected.value?.enabled)
    await save({ revision: selected.value.revision, enabled: false }, 'analytics.site.disabled');
}
</script>

<template>
  <AppFormPage
    :title="t('analytics.site.title')"
    :loading="loading"
    :error="error"
    :error-kind="allowed ? undefined : 'access-denied'"
    :submitting="busy"
    :action-error="actionError"
    :success="success"
    :unsaved="dirty"
    guard-unsaved
    :submit-label="t('analytics.site.enable')"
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
      v-if="selected?.enabled"
      #header-actions
    >
      <AppButton
        variant="secondary"
        :disabled="busy || dirty"
        @click="disable"
      >
        {{ t('analytics.site.disable') }}
      </AppButton>
    </template>
    <AppSettingsSection
      v-if="selected"
      :title="t('analytics.site.connection')"
    >
      <AppDropdown
        id="site-counter-provider"
        :model-value="provider"
        :options="options"
        :label="t('analytics.site.provider')"
        show-label
        :disabled="busy || dirty"
        @update:model-value="provider = String($event)"
      />
      <AppInput
        id="site-counter-id"
        v-model="counter"
        :label="t(google ? 'analytics.site.measurement' : 'analytics.site.counter')"
        :disabled="busy"
        required
        autocomplete="off"
      />
      <AppInput
        v-if="google"
        id="site-property-id"
        v-model="property"
        :label="t('analytics.site.property')"
        :disabled="busy"
        autocomplete="off"
        :required="!!credential"
      />
      <AppPasswordInput
        id="site-report-key"
        v-model="credential"
        :label="t(google ? 'analytics.site.googleKey' : 'analytics.site.yandexKey')"
        :hint="
          t(
            selected.report_enabled
              ? 'operator.payments.replace'
              : 'analytics.site.optionalReports',
          )
        "
        autocomplete="new-password"
        :disabled="busy || clear"
      />
      <AppCheckbox
        v-if="selected.report_enabled"
        id="clear-report-key"
        v-model="clear"
        :disabled="busy || !!credential"
        :label="t('analytics.site.clearKey')"
      />
    </AppSettingsSection>
    <MerchantFields
      v-if="selected"
      v-model:seller="seller"
      v-model:confirmed="confirmed"
      :busy="busy"
    />
    <AppSettingsSection
      v-else
      :empty="t('analytics.site.noCounters')"
    />
    <SiteTrafficReport
      v-if="selected?.enabled && selected.report_enabled"
      :provider="provider"
      :revision="selected.revision"
    />
  </AppFormPage>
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
