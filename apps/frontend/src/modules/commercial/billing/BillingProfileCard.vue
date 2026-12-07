<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';

defineProps<{
  canManage: boolean;
  actionBusy: boolean;
  profileError: string | null;
  showCatalogReview: boolean;
}>();

const emit = defineEmits<{
  save: [];
  'review-catalog': [];
}>();

const legalName = defineModel<string>('legalName', { required: true });
const countryCode = defineModel<string>('countryCode', { required: true });
const contactName = defineModel<string>('contactName', { required: true });
const contactEmail = defineModel<string>('contactEmail', { required: true });
const taxIdentifier = defineModel<string>('taxIdentifier', { required: true });
const city = defineModel<string>('city', { required: true });
const line1 = defineModel<string>('line1', { required: true });
const postalCode = defineModel<string>('postalCode', { required: true });
</script>

<template>
  <AppCard>
    <h3>{{ $t('billing.profileTitle') }}</h3>
    <p class="billing__muted">{{ $t('billing.profileHint') }}</p>
    <div class="billing__form-grid">
      <AppInput
        id="billing-legal-name"
        v-model="legalName"
        :label="$t('billing.legalName')"
        :disabled="!canManage || actionBusy"
      />
      <AppInput
        id="billing-country"
        v-model="countryCode"
        :label="$t('billing.country')"
        maxlength="2"
        :disabled="!canManage || actionBusy"
      />
      <AppInput
        id="billing-contact-name"
        v-model="contactName"
        :label="$t('billing.contactName')"
        :disabled="!canManage || actionBusy"
      />
      <AppInput
        id="billing-contact-email"
        v-model="contactEmail"
        :label="$t('billing.contactEmail')"
        type="email"
        :disabled="!canManage || actionBusy"
      />
      <AppInput
        id="billing-tax-id"
        v-model="taxIdentifier"
        :label="$t('billing.taxId')"
        :disabled="!canManage || actionBusy"
      />
      <AppInput
        id="billing-city"
        v-model="city"
        :label="$t('billing.city')"
        :disabled="!canManage || actionBusy"
      />
      <AppInput
        id="billing-line1"
        v-model="line1"
        :label="$t('billing.address')"
        :disabled="!canManage || actionBusy"
      />
      <AppInput
        id="billing-postal"
        v-model="postalCode"
        :label="$t('billing.postalCode')"
        :disabled="!canManage || actionBusy"
      />
    </div>
    <p
      v-if="profileError"
      class="billing__error"
      role="alert"
    >
      {{ profileError }}
    </p>
    <div class="billing__actions">
      <AppButton
        :disabled="!canManage || actionBusy"
        :loading="actionBusy"
        @click="emit('save')"
      >
        {{ $t('billing.saveProfile') }}
      </AppButton>
      <AppButton
        v-if="showCatalogReview"
        variant="secondary"
        :loading="actionBusy"
        @click="emit('review-catalog')"
      >
        {{ $t('billing.confirmCatalog') }}
      </AppButton>
    </div>
  </AppCard>
</template>

<style scoped>
.billing__muted {
  margin-top: var(--space-4);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  color: var(--text-2);
  transition: var(--theme-transition);
}
.billing h3 {
  font-size: var(--type-h3-size);
  letter-spacing: var(--type-h3-tracking);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  color: var(--text-1);
}
.billing__form-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
  gap: var(--space-12);
  margin-top: var(--space-12);
}
.billing__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
  margin-top: var(--space-12);
}
.billing__error {
  padding: var(--space-12);
  border: 1px solid var(--danger);
  border-radius: var(--radius-control-m);
  background: var(--danger-soft);
  color: var(--danger-text);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
}
</style>
