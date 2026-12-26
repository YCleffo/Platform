<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppRadioGroup, { type RadioOption } from '@/shared/ui/fields/AppRadioGroup.vue';
import AppSwitch from '@/shared/ui/fields/AppSwitch.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import type { CheckoutProvider } from '@/shared/api/commercial/billingState';

const props = defineProps<{ disabled: boolean; providers: CheckoutProvider[] }>();

const { t, te } = useI18n();
const checkoutProvider = defineModel<string>('checkoutProvider', { required: true });
const checkoutMethod = defineModel<string>('checkoutMethod', { required: true });
const chosen = computed(() =>
  props.providers.find((item) => item.provider === checkoutProvider.value),
);
const methods = computed(() => chosen.value?.methods ?? []);
const paymentOptions = computed<RadioOption[]>(() =>
  methods.value.map(({ code }) => ({
    value: code,
    label:
      code === 'bank_card'
        ? t('billing.bankCard')
        : te(`billing.${code}`)
          ? t(`billing.${code}`)
          : code,
  })),
);
const providerOptions = computed(() =>
  props.providers.map(({ provider }) => ({
    value: provider,
    label: te(`billing.providers.${provider}`) ? t(`billing.providers.${provider}`) : provider,
  })),
);
const canSave = computed(() =>
  methods.value.some((method) => method.code === checkoutMethod.value && method.can_save),
);
const savePaymentMethod = defineModel<boolean>('savePaymentMethod', { required: true });
const acceptOffer = defineModel<boolean>('acceptOffer', { default: false });
</script>

<template>
  <p
    v-if="!providers.length"
    role="status"
  >
    {{ t('billing.noCheckoutMethods') }}
  </p>
  <div
    v-else
    class="billing__form-grid"
  >
    <AppDropdown
      v-if="providers.length > 1"
      id="billing-provider"
      :model-value="checkoutProvider"
      :options="providerOptions"
      :label="t('billing.paymentProvider')"
      show-label
      :disabled="disabled"
      @update:model-value="checkoutProvider = String($event)"
    />
    <AppRadioGroup
      name="billing-payment-method"
      :label="$t('billing.paymentMethod')"
      :model-value="checkoutMethod"
      :options="paymentOptions"
      :disabled="disabled"
      @update:model-value="checkoutMethod = String($event)"
    />
    <div
      v-if="chosen?.publication_id"
      class="billing__agreements"
    >
      <p
        v-if="chosen.test"
        role="status"
      >
        {{ t('billing.testShop') }}
      </p>
      <AppCheckbox
        id="billing-accept-offer"
        v-model="acceptOffer"
        :label="t('billing.acceptOffer')"
        :disabled="disabled"
      />
      <AppButton
        variant="text"
        :to="{ name: 'legal', params: { id: chosen.publication_id, document: 'offer' } }"
        target="_blank"
        rel="noopener noreferrer"
      >
        {{ t('billing.offer') }}
      </AppButton>
      <AppCheckbox
        v-if="canSave"
        id="billing-save-method"
        v-model="savePaymentMethod"
        :label="t('billing.recurringConsent')"
        :disabled="disabled"
      />
      <AppButton
        v-if="canSave"
        variant="text"
        :to="{ name: 'legal', params: { id: chosen.publication_id, document: 'recurring' } }"
        target="_blank"
        rel="noopener noreferrer"
      >
        {{ t('billing.recurringTerms') }}
      </AppButton>
    </div>
    <AppSwitch
      v-else-if="canSave"
      id="billing-save-method"
      v-model="savePaymentMethod"
      :label="$t('billing.saveMethod')"
      :disabled="disabled"
    />
  </div>
</template>

<style scoped>
.billing__form-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
  gap: var(--space-12);
}
.billing__agreements {
  display: grid;
  justify-items: start;
  gap: var(--space-8);
}
</style>
