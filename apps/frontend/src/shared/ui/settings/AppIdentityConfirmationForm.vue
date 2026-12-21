<script setup lang="ts">
import { ref, watch } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import AppPasswordInput from '@/shared/ui/fields/AppPasswordInput.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';

const props = withDefaults(
  defineProps<{
    passwordId: string;
    recoveryTo?: RouteLocationRaw;
    submitLabel: string;
    submitting: boolean;
    passwordless?: boolean;
    passwordError?: string | null;
    actionError?: string | null;
    showCancel?: boolean;
    autofocus?: boolean;
    active?: boolean;
  }>(),
  { showCancel: true, autofocus: true, active: true },
);
const password = defineModel<string>('password', { required: true });
const emit = defineEmits<{ submit: []; cancel: [] }>();
const field = ref<InstanceType<typeof AppPasswordInput> | null>(null);
const missing = ref(false);

watch([() => props.active, password], () => {
  missing.value = false;
});
watch(
  () => props.submitting,
  (busy) => {
    if (props.active && !busy && props.passwordError) focus();
  },
  { flush: 'post' },
);

function focus(): void {
  field.value?.focus();
}

function submit(): void {
  if (!props.active || props.submitting) return;
  if (!props.passwordless && !password.value) {
    missing.value = true;
    focus();
    return;
  }
  emit('submit');
}

defineExpose({ focus });
</script>

<template>
  <AppFormPage
    width="full"
    :native-validation="false"
    :submitting="submitting"
    :submit-label="submitLabel"
    :submit-icon="passwordless ? 'login' : 'check'"
    :action-error="actionError"
    :show-cancel="showCancel"
    @submit="submit"
    @cancel="emit('cancel')"
  >
    <AppPasswordInput
      v-if="!passwordless"
      :id="passwordId"
      ref="field"
      v-model="password"
      :label="$t('security.currentPassword')"
      :error="missing ? $t('validation.required') : passwordError || undefined"
      autocomplete="current-password"
      :disabled="submitting"
      :autofocus="autofocus"
      required
    />
    <slot />
    <RouterLink
      v-if="recoveryTo"
      :to="recoveryTo"
      :inert="submitting"
    >
      {{ $t('security.recoverAccess') }}
    </RouterLink>
  </AppFormPage>
</template>
