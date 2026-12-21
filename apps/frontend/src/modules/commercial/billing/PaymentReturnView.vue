<script setup lang="ts">
import { computed, watch } from 'vue';
import { useRoute } from 'vue-router';
import { commercialBilling } from '@/core/api';
import { hasSession, sessionEpoch } from '@/core/auth/session';
import { useCommercialSessionRead } from '@/core/auth/useCommercialSessionRead';
import { ApiError } from '@/shared/api/errors';
import { isUuid } from '@/shared/api/guards';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';

const route = useRoute();
const paymentId = computed(() => {
  const id = route.query.paymentId;
  return isUuid(id) ? id.toLowerCase() : null;
});
const { data, error, errorMessage, loading, load, clear } = useCommercialSessionRead(
  (signal, id: string) => commercialBilling.paymentReturnStatus(id, signal),
);
const unavailable = computed(
  () => error.value instanceof ApiError && [403, 404].includes(error.value.status),
);

function checkStatus(): void {
  clear();
  if (paymentId.value && hasSession()) void load(paymentId.value);
}

watch([paymentId, sessionEpoch], checkStatus, { immediate: true, flush: 'sync' });
</script>

<template>
  <AppEntityPage
    width="narrow"
    :title="$t('billing.paymentReturnTitle')"
    :back-to="{ name: 'cabinet' }"
    :back-label="$t('nav.cabinet')"
    :loading="loading"
    :error="unavailable ? null : errorMessage"
    @retry="checkStatus"
  >
    <AppPageSection v-if="data">
      <p role="status">
        {{
          data.status === 'succeeded'
            ? $t('billing.paymentReturnSucceeded')
            : data.status === 'cancelled'
              ? $t('billing.paymentReturnCancelled')
              : $t('billing.paymentReturnPending')
        }}
      </p>
      <template #footer>
        <AppButton
          v-if="data.status === 'pending'"
          @click="checkStatus"
        >
          {{ $t('billing.recheckStatus') }}
        </AppButton>
        <AppButton
          :variant="data.status === 'pending' ? 'secondary' : 'primary'"
          :to="{ name: 'account-billing', params: { accountId: data.account_id } }"
        >
          {{ $t('usage.openBilling') }}
        </AppButton>
      </template>
    </AppPageSection>
    <AppEmptyState
      v-else
      :title="$t('billing.paymentReturnUnavailable')"
      :description="$t('billing.paymentReturnHint')"
    />
  </AppEntityPage>
</template>
