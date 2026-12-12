<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { createIdempotencyKey } from '@/shared/api/idempotency';
import { useForm } from '@/shared/composables/useForm';
import { email as emailRule } from '@/shared/validation/rules';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import type { InvitationRole } from '@/shared/types';

const props = defineProps<{
  busy: boolean;
  error: string | null;
}>();

const open = defineModel<boolean>({ default: false });

const emit = defineEmits<{
  confirm: [payload: { email: string; role: InvitationRole; idempotencyKey: string }];
}>();

const { t } = useI18n();
const roles: InvitationRole[] = ['admin', 'billing', 'technical'];
const roleOptions = computed(() =>
  roles.map((value) => ({ value, label: t(`cabinet.role_${value}`) })),
);
const role = ref<InvitationRole>('admin');
const idempotencyKey = ref('');

const form = useForm({
  initial: { email: '' },
  fields: {
    email: { id: 'invitation-email', rules: [emailRule] },
  },
});

watch(
  open,
  (value) => {
    if (value) {
      form.reset();
      role.value = 'admin';
      idempotencyKey.value = createIdempotencyKey();
    }
  },
  { immediate: true },
);

function submit(): void {
  if (props.busy || !form.validate()) {
    return;
  }
  emit('confirm', {
    email: form.values.email.trim(),
    role: role.value,
    idempotencyKey: idempotencyKey.value,
  });
}
</script>

<template>
  <AppDialog
    v-model="open"
    :title="$t('invitations.createTitle')"
    :description="$t('invitations.createDescription')"
    :persistent="busy"
    :confirm-close="form.isDirty.value || role !== 'admin'"
    size="s"
  >
    <template #default="{ requestClose }">
      <AppFormPage
        width="full"
        :native-validation="false"
        :submitting="busy"
        :action-error="error"
        :submit-label="$t('invitations.send')"
        @submit="submit"
        @cancel="requestClose"
      >
        <AppInput
          id="invitation-email"
          v-model="form.values.email"
          :label="$t('invitations.email')"
          :error="form.errors.email ? $t(form.errors.email) : undefined"
          type="email"
          autocomplete="off"
          required
        />
        <AppDropdown
          id="invitation-role"
          v-model="role"
          :label="$t('invitations.role')"
          :options="roleOptions"
          :disabled="busy"
          show-label
        />
      </AppFormPage>
    </template>
  </AppDialog>
</template>
