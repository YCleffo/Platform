<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAuthStore } from '@/core/auth/authStore';
import { sessionEpoch } from '@/core/auth/session';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppPasswordInput from '@/shared/ui/fields/AppPasswordInput.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import ReauthenticateDialog from './ReauthenticateDialog.vue';
import { useSensitiveAction } from '@/shared/composables/useSensitiveAction';
import { resolveErrorMessage } from '@/shared/errors/humanize';

const open = defineModel<boolean>({ default: false });
const emit = defineEmits<{
  completed: [];
  enrollmentRequired: [];
}>();

const { t } = useI18n();
const auth = useAuthStore();
const step = ref<1 | 2 | 3>(1);
const serverError = ref('');
const error = reactive({ current: '', password: '', confirmation: '' });
const form = reactive({ current: '', password: '', confirmation: '' });

const sensitive = useSensitiveAction([open, sessionEpoch]);
const { reauthOpen, busy: submitting } = sensitive;
watch(sensitive.error, (failure) => {
  if (!failure) return;
  if (sensitive.needsMfaEnrollment.value) {
    emit('enrollmentRequired');
    open.value = false;
  } else {
    serverError.value = resolveErrorMessage(failure);
  }
});

const stepLabel = computed(() => t('security.passwordStepOf', { current: step.value, total: 3 }));

watch(
  open,
  () => {
    step.value = 1;
    serverError.value = '';
    error.current = '';
    error.password = '';
    error.confirmation = '';
    form.current = '';
    form.password = '';
    form.confirmation = '';
  },
  { flush: 'sync' },
);

function back(): void {
  serverError.value = '';
  if (step.value === 1) {
    open.value = false;
    return;
  }
  step.value = (step.value - 1) as 1 | 2;
}

function next(): void {
  if (submitting.value) return;
  serverError.value = '';
  if (step.value === 1) {
    error.current = form.current === '' ? 'validation.required' : '';
    if (error.current === '') step.value = 2;
    return;
  }
  if (step.value === 2) {
    error.password =
      form.password.length < 12
        ? 'validation.passwordMin'
        : form.password === form.current
          ? 'validation.passwordReuse'
          : '';
    if (error.password === '') step.value = 3;
    return;
  }
  error.confirmation =
    form.confirmation === '' || form.confirmation !== form.password
      ? 'validation.passwordMismatch'
      : '';
  if (error.confirmation === '') void submit();
}

async function submit(): Promise<void> {
  const { current, password } = form;
  const completed = await sensitive.run(async () => {
    await auth.changePassword(current, password);
  });
  if (completed) {
    open.value = false;
    emit('completed');
  }
}
</script>

<template>
  <AppDialog
    v-model="open"
    :title="$t('security.changePassword')"
    :persistent="submitting"
    :confirm-close="Boolean(form.current || form.password || form.confirmation)"
    size="s"
  >
    <template #default="{ requestClose }">
      <AppFormPage
        width="full"
        :native-validation="false"
        :submitting="submitting"
        :action-error="serverError"
        :cancel-label="step === 1 ? $t('common.cancel') : $t('security.passwordBack')"
        :submit-label="step === 3 ? $t('security.changePassword') : $t('security.passwordNext')"
        @submit="next"
        @cancel="step === 1 ? requestClose() : back()"
      >
        <p class="password-change__progress">{{ stepLabel }}</p>

        <AppPasswordInput
          v-if="step === 1"
          id="password-step-current"
          v-model="form.current"
          :label="$t('security.currentPassword')"
          :error="error.current ? $t(error.current) : undefined"
          autocomplete="current-password"
          required
        />
        <AppPasswordInput
          v-else-if="step === 2"
          id="password-step-new"
          v-model="form.password"
          :label="$t('security.newPassword')"
          :error="error.password ? $t(error.password) : undefined"
          autocomplete="new-password"
          required
        />
        <AppPasswordInput
          v-else
          id="password-step-confirm"
          v-model="form.confirmation"
          :label="$t('security.confirmPassword')"
          :error="error.confirmation ? $t(error.confirmation) : undefined"
          autocomplete="new-password"
          required
        />
      </AppFormPage>

      <ReauthenticateDialog
        v-model="reauthOpen"
        @authenticated="sensitive.resume"
        @cancelled="sensitive.cancel"
      />
    </template>
  </AppDialog>
</template>

<style scoped>
.password-change__progress {
  color: var(--text-3);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}
</style>
