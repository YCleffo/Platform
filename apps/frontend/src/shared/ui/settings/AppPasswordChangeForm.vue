<script setup lang="ts">
import { computed, nextTick, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AppPasswordInput from '@/shared/ui/fields/AppPasswordInput.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import { passwordMinimum, type Rule } from '@/shared/validation/rules';

type Field = 'current' | 'password' | 'confirmation';
export interface PasswordChangeCredentials {
  current: string;
  password: string;
}

const props = defineProps<{
  ids: Record<Field, string>;
  requireCurrent?: boolean;
  passwordRule?: Rule;
  canCancel?: boolean;
  submitting?: boolean;
  actionError?: string | null;
}>();
const emit = defineEmits<{
  submit: [credentials: PasswordChangeCredentials];
  cancel: [];
  'update:dirty': [dirty: boolean];
  'clear-error': [];
}>();
const { t } = useI18n();
const fields = computed<readonly Field[]>(() =>
  props.requireCurrent ? ['current', 'password', 'confirmation'] : ['password', 'confirmation'],
);
const form = reactive({ current: '', password: '', confirmation: '' });
const step = ref(0);
const error = ref('');
const input = ref<InstanceType<typeof AppPasswordInput> | null>(null);
const field = computed(() => fields.value[step.value]!);
const last = computed(() => step.value === fields.value.length - 1);
const labels = {
  current: 'security.currentPassword',
  password: 'security.newPassword',
  confirmation: 'security.confirmPassword',
} as const;
const dirty = computed(() => Boolean(form.current || form.password || form.confirmation));
watch(dirty, (value) => emit('update:dirty', value), { flush: 'sync' });

function reset(): void {
  form.current = '';
  form.password = '';
  form.confirmation = '';
  step.value = 0;
  error.value = '';
}

function focus(): void {
  void nextTick(() => input.value?.focus());
}

function back(): void {
  emit('clear-error');
  error.value = '';
  if (step.value === 0) emit('cancel');
  else {
    step.value--;
    focus();
  }
}

function next(): void {
  if (props.submitting) return;
  emit('clear-error');
  error.value = '';
  switch (field.value) {
    case 'current':
      if (!form.current) error.value = 'validation.required';
      break;
    case 'password':
      error.value = (props.passwordRule ?? passwordMinimum)(form.password) ?? '';
      if (!error.value && props.requireCurrent && form.password === form.current)
        error.value = 'validation.passwordReuse';
      break;
    case 'confirmation':
      if (!form.confirmation || form.confirmation !== form.password)
        error.value = 'validation.passwordMismatch';
      break;
  }
  if (error.value) {
    focus();
    return;
  }
  if (last.value) emit('submit', { current: form.current, password: form.password });
  else {
    step.value++;
    focus();
  }
}

defineExpose({ reset });
</script>

<template>
  <AppFormPage
    width="full"
    :native-validation="false"
    :submitting="submitting"
    :action-error="actionError"
    :show-cancel="canCancel || step > 0"
    :cancel-label="step === 0 ? t('common.cancel') : t('security.passwordBack')"
    :submit-label="last ? t('security.changePassword') : t('security.passwordNext')"
    @submit="next"
    @cancel="back"
  >
    <p class="app-secondary-text">
      {{ t('security.passwordStepOf', { current: step + 1, total: fields.length }) }}
    </p>
    <AppPasswordInput
      :key="field"
      ref="input"
      :id="ids[field]"
      v-model="form[field]"
      :label="t(labels[field])"
      :error="error ? t(error) : undefined"
      :autocomplete="field === 'current' ? 'current-password' : 'new-password'"
      :disabled="submitting"
      required
      @update:model-value="
        error = '';
        emit('clear-error');
      "
    />
  </AppFormPage>
</template>
