<script setup lang="ts">
import type { SellerProfile } from '@/shared/types';
import { useI18n } from 'vue-i18n';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import { fields } from './useMerchantProfile';
const { t } = useI18n();
const seller = defineModel<SellerProfile>('seller', { required: true });
const confirmed = defineModel<boolean>('confirmed', { required: true });
defineProps<{ busy: boolean }>();
</script>

<template>
  <AppSettingsSection :title="t('operator.payments.merchant')">
    <AppInput
      v-for="field in fields"
      :id="`seller-${field}`"
      :key="field"
      v-model="seller[field]"
      :label="t(`operator.payments.${field}`)"
      :type="
        field === 'website'
          ? 'url'
          : field === 'email'
            ? 'email'
            : field === 'phone'
              ? 'tel'
              : 'text'
      "
      :disabled="busy"
      required
      autocomplete="off"
    />
    <AppCheckbox
      id="seller-publication"
      v-model="confirmed"
      :label="t('operator.payments.merchantHint')"
      :disabled="busy"
    />
  </AppSettingsSection>
</template>
