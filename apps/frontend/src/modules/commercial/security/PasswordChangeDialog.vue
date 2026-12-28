<script setup lang="ts">
import { ref, watch } from 'vue';
import { useAuthStore } from '@/core/auth/authStore';
import { sessionEpoch } from '@/core/auth/session';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppPasswordChangeForm, {
  type PasswordChangeCredentials,
} from '@/shared/ui/settings/AppPasswordChangeForm.vue';
import ReauthenticateDialog from './ReauthenticateDialog.vue';
import { useSensitiveAction } from '@/shared/composables/useSensitiveAction';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { password as passwordRule } from '@/shared/validation/rules';

const open = defineModel<boolean>({ default: false });
const emit = defineEmits<{
  completed: [];
  enrollmentRequired: [];
}>();

const auth = useAuthStore();
const dirty = ref(false);
const form = ref<InstanceType<typeof AppPasswordChangeForm> | null>(null);
const serverError = ref('');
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

watch(
  open,
  () => {
    dirty.value = false;
    form.value?.reset();
    serverError.value = '';
  },
  { flush: 'sync' },
);

async function submit({ current, password }: PasswordChangeCredentials): Promise<void> {
  serverError.value = '';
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
    :confirm-close="dirty"
    size="s"
  >
    <template #default="{ requestClose }">
      <AppPasswordChangeForm
        v-if="open"
        ref="form"
        :ids="{
          current: 'password-step-current',
          password: 'password-step-new',
          confirmation: 'password-step-confirm',
        }"
        require-current
        :password-rule="passwordRule"
        can-cancel
        :submitting="submitting"
        :action-error="serverError"
        @update:dirty="dirty = $event"
        @clear-error="serverError = ''"
        @submit="submit"
        @cancel="requestClose()"
      />
      <ReauthenticateDialog
        v-model="reauthOpen"
        @authenticated="sensitive.resume"
        @cancelled="sensitive.cancel"
      />
    </template>
  </AppDialog>
</template>
