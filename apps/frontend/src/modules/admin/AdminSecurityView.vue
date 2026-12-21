<script setup lang="ts">
import { inject, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { coreSecurity } from '@/shared/api/core/security';
import { ApiError } from '@/shared/api/errors';
import { useAdminOperation } from './useAdminOperation';
import { requestSecurityConfirmation } from './securityConfirmation';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppPasswordChangeForm, {
  type PasswordChangeCredentials,
} from '@/shared/ui/settings/AppPasswordChangeForm.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';

const { t } = useI18n();
const operationGuard = useAdminOperation();
const confirmAgain = inject(requestSecurityConfirmation);
const form = ref<InstanceType<typeof AppPasswordChangeForm> | null>(null);
const busy = ref(false);
const error = ref('');
const success = ref('');

async function submit({ password }: PasswordChangeCredentials): Promise<void> {
  if (busy.value) return;
  const operation = operationGuard.begin();
  error.value = '';
  success.value = '';
  busy.value = true;
  try {
    await coreSecurity.changePassword(password);
    if (!operationGuard.current(operation)) return;
    form.value?.reset();
    success.value = t('admin.passwordChanged');
  } catch (caught) {
    if (!operationGuard.current(operation)) return;
    if (caught instanceof ApiError && caught.code === 'auth.recent_required' && confirmAgain) {
      void confirmAgain();
      return;
    }
    error.value = resolveErrorMessage(caught);
  } finally {
    if (operationGuard.current(operation)) busy.value = false;
  }
}
</script>

<template>
  <AppSettingsSection
    class="admin-security"
    :title="t('security.passwordTitle')"
    title-visually-hidden
  >
    <AppPasswordChangeForm
      ref="form"
      :ids="{
        current: 'admin-current-password',
        password: 'admin-new-password',
        confirmation: 'admin-confirm-password',
      }"
      :submitting="busy"
      :action-error="error"
      @submit="submit"
      @clear-error="error = ''"
    />
    <p
      v-if="success"
      class="app-notice app-notice--success app-notice--flush"
      role="status"
    >
      {{ success }}
    </p>
  </AppSettingsSection>
</template>
