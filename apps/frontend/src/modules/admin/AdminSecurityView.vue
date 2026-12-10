<script setup lang="ts">
import { inject, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { coreSecurity } from '@/shared/api/core/security';
import { ApiError } from '@/shared/api/errors';
import { useAdminOperation } from './useAdminOperation';
import { requestSecurityConfirmation } from './securityConfirmation';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppPasswordInput from '@/shared/ui/fields/AppPasswordInput.vue';

const { t } = useI18n();
const operationGuard = useAdminOperation();
const confirmAgain = inject(requestSecurityConfirmation);
const form = reactive({ password: '', confirmation: '' });
const busy = ref(false);
const error = ref('');
const success = ref('');

async function submit(): Promise<void> {
  if (busy.value) return;
  const operation = operationGuard.begin();
  error.value = '';
  success.value = '';
  if (form.password.length < 12) {
    error.value = t('validation.passwordMin');
    return;
  }
  if (form.password !== form.confirmation) {
    error.value = t('validation.passwordMismatch');
    return;
  }
  busy.value = true;
  try {
    await coreSecurity.changePassword(form.password);
    if (!operationGuard.current(operation)) return;
    form.password = '';
    form.confirmation = '';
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
  <section class="admin-security">
    <AppCard>
      <form
        class="admin-security__form"
        @submit.prevent="submit"
      >
        <AppPasswordInput
          id="admin-new-password"
          v-model="form.password"
          :label="$t('admin.newPassword')"
          autocomplete="new-password"
          required
        />
        <AppPasswordInput
          id="admin-confirm-password"
          v-model="form.confirmation"
          :label="$t('admin.confirmPassword')"
          autocomplete="new-password"
          required
        />
        <p
          v-if="error"
          class="admin-security__error"
          role="alert"
        >
          {{ error }}
        </p>
        <p
          v-if="success"
          class="admin-security__success"
          role="status"
        >
          {{ success }}
        </p>
        <AppButton
          leading-icon="check"
          type="submit"
          :loading="busy"
          block
        >
          {{ $t('admin.changePassword') }}
        </AppButton>
      </form>
    </AppCard>
  </section>
</template>

<style scoped>
.admin-security {
  display: grid;
  gap: var(--space-16);
  max-width: 640px;
}
.admin-security__form {
  display: grid;
  gap: var(--space-12);
}
.admin-security__error {
  color: var(--danger);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
}
.admin-security__success {
  color: var(--success);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
}
</style>
