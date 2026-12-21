<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router';
import AppIdentityConfirmationForm from '@/shared/ui/settings/AppIdentityConfirmationForm.vue';
import AppDialog from './AppDialog.vue';

defineProps<{
  description: string;
  passwordId: string;
  recoveryTo: RouteLocationRaw;
  submitLabel: string;
  submitting: boolean;
  passwordless?: boolean;
  persistent?: boolean;
  passwordError?: string | null;
  actionError?: string | null;
}>();
const open = defineModel<boolean>({ required: true });
const password = defineModel<string>('password', { required: true });
const emit = defineEmits<{ submit: [] }>();
</script>

<template>
  <AppDialog
    v-model="open"
    :title="$t('security.reauthTitle')"
    :description="description"
    :persistent="persistent"
    centered
  >
    <AppIdentityConfirmationForm
      v-model:password="password"
      :password-id="passwordId"
      :password-error="passwordError"
      :recovery-to="recoveryTo"
      :passwordless="passwordless"
      :active="open"
      :submitting="submitting"
      :submit-label="submitLabel"
      :action-error="actionError"
      @submit="emit('submit')"
      @cancel="open = false"
    >
      <slot />
    </AppIdentityConfirmationForm>
  </AppDialog>
</template>
