<script setup lang="ts">
import type { Ref } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppSettingsRow from '@/shared/ui/settings/AppSettingsRow.vue';

const props = defineProps<{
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

const fields: {
  id: string;
  label: string;
  model: Ref<string>;
  type?: string;
  maxlength?: number;
}[] = [
  { id: 'billing-legal-name', label: 'billing.legalName', model: legalName },
  { id: 'billing-country', label: 'billing.country', model: countryCode, maxlength: 2 },
  { id: 'billing-contact-name', label: 'billing.contactName', model: contactName },
  {
    id: 'billing-contact-email',
    label: 'billing.contactEmail',
    model: contactEmail,
    type: 'email',
  },
  { id: 'billing-tax-id', label: 'billing.taxId', model: taxIdentifier },
  { id: 'billing-city', label: 'billing.city', model: city },
  { id: 'billing-line1', label: 'billing.address', model: line1 },
  { id: 'billing-postal', label: 'billing.postalCode', model: postalCode },
];

function save(): void {
  if (props.canManage && !props.actionBusy) emit('save');
}
</script>

<template>
  <AppFormPage
    width="full"
    :native-validation="false"
    :submitting="actionBusy"
    :submit-disabled="!canManage"
    :show-actions="false"
    :action-error="profileError"
    @submit="save"
  >
    <AppSettingsSection :title="$t('billing.profileTitle')">
      <AppSettingsRow
        v-for="field in fields"
        :key="field.id"
        :label="$t(field.label)"
        :label-for="field.id"
        control-width="full"
      >
        <AppInput
          :id="field.id"
          v-model="field.model.value"
          :type="field.type"
          :maxlength="field.maxlength"
          :disabled="!canManage || actionBusy"
        />
      </AppSettingsRow>
      <template #footer>
        <AppButton
          type="submit"
          :disabled="!canManage"
          :loading="actionBusy"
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
      </template>
    </AppSettingsSection>
  </AppFormPage>
</template>
