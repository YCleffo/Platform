<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppAuthenticatorSetup from './AppAuthenticatorSetup.vue';

defineProps<{
  codeId: string;
  setup?: { uri: string; secret: string; expiresAt?: string | null } | null;
  submitting?: boolean;
  actionError?: string | null;
  submitLabel?: string;
  submitVariant?: 'primary' | 'danger';
  nativeValidation?: boolean;
}>();
const code = defineModel<string>({ required: true });
const emit = defineEmits<{ submit: [] }>();
const { t } = useI18n();
</script>

<template>
  <AppFormPage
    width="full"
    :native-validation="nativeValidation ?? false"
    :submitting="submitting"
    :submit-disabled="!code.trim()"
    :action-error="actionError"
    :submit-label="submitLabel ?? t('security.confirm')"
    :submit-variant="submitVariant"
    :show-cancel="false"
    @submit="emit('submit')"
  >
    <AppAuthenticatorSetup
      v-if="setup"
      :uri="setup.uri"
      :secret="setup.secret"
      :expires-at="setup.expiresAt"
    />
    <slot />
    <AppInput
      :id="codeId"
      v-model="code"
      :label="t('security.codeLabel')"
      inputmode="numeric"
      autocomplete="one-time-code"
      pattern="[0-9]{6}"
      maxlength="6"
      :disabled="submitting"
      required
    />
  </AppFormPage>
</template>
