<script setup lang="ts">
import { ref, watch } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import AppPasswordInput from '@/shared/ui/fields/AppPasswordInput.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppDialog from './AppDialog.vue';

const props = defineProps<{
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
const field = ref<InstanceType<typeof AppPasswordInput> | null>(null);
const missing = ref(false);

watch([open, password], () => {
  missing.value = false;
});
watch(
  () => props.submitting,
  (busy) => {
    if (open.value && !busy && props.passwordError) field.value?.focus();
  },
  { flush: 'post' },
);

function submit(): void {
  if (!open.value || props.submitting) return;
  if (!props.passwordless && !password.value) {
    missing.value = true;
    field.value?.focus();
    return;
  }
  emit('submit');
}
</script>

<template>
  <AppDialog
    v-model="open"
    :title="$t('security.reauthTitle')"
    :description="description"
    :persistent="persistent"
    centered
  >
    <AppFormPage
      width="full"
      :native-validation="false"
      :submitting="submitting"
      :submit-label="submitLabel"
      :submit-icon="passwordless ? 'login' : 'check'"
      :action-error="actionError"
      @submit="submit"
      @cancel="open = false"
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
        autofocus
        required
      />
      <slot />
      <RouterLink
        :to="recoveryTo"
        :inert="submitting"
      >
        {{ $t('security.recoverAccess') }}
      </RouterLink>
    </AppFormPage>
  </AppDialog>
</template>
