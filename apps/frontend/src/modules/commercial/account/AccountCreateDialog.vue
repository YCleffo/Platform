<script setup lang="ts">
import { ref, watch } from 'vue';
import { useAccountStore } from '@/core/account/accountStore';
import { createIdempotencyKey } from '@/shared/api/idempotency';
import { useAsyncAction } from '@/shared/composables/useAsyncAction';
import { useForm } from '@/shared/composables/useForm';
import { label, machineCode } from '@/shared/validation/rules';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';

const open = defineModel<boolean>({ default: false });

const emit = defineEmits<{
  created: [accountId: string];
}>();

const store = useAccountStore();
const idempotencyKey = ref('');
const createdAccountId = ref<string | null>(null);

const form = useForm({
  initial: { code: '', displayName: '', legalName: '' },
  fields: {
    code: { id: 'account-code', rules: [machineCode(120)] },
    displayName: { id: 'account-name', rules: [label(200)] },
    legalName: { id: 'account-legal', rules: [label(240, { optional: true })] },
  },
});

const { submitting, message, run, clearError } = useAsyncAction(async () => {
  const result = await store.create(
    {
      code: form.values.code.trim(),
      display_name: form.values.displayName.trim(),
      legal_name: form.values.legalName.trim() === '' ? null : form.values.legalName.trim(),
    },
    idempotencyKey.value,
  );
  createdAccountId.value = result.id;
});

watch(open, (value) => {
  if (value) {
    idempotencyKey.value = createIdempotencyKey();
    createdAccountId.value = null;
    form.reset();
    clearError();
  }
});

async function onSubmit(): Promise<void> {
  if (!form.validate()) {
    return;
  }
  const ok = await run();
  if (ok && createdAccountId.value !== null) {
    open.value = false;
    emit('created', createdAccountId.value);
  }
}
</script>

<template>
  <AppDialog
    v-model="open"
    :title="$t('cabinet.createTitle')"
    :persistent="submitting"
    :confirm-close="form.isDirty.value"
  >
    <template #default="{ requestClose }">
      <AppFormPage
        width="full"
        :native-validation="false"
        :submitting="submitting"
        :action-error="message"
        :submit-label="$t('cabinet.create')"
        submit-icon="plus"
        @submit="onSubmit"
        @cancel="requestClose"
      >
        <AppInput
          id="account-code"
          v-model="form.values.code"
          :label="$t('cabinet.code')"
          :error="form.errors.code ? $t(form.errors.code) : undefined"
          placeholder="acme"
          autocomplete="off"
          required
        />
        <AppInput
          id="account-name"
          v-model="form.values.displayName"
          :label="$t('cabinet.displayName')"
          :error="form.errors.displayName ? $t(form.errors.displayName) : undefined"
          autocomplete="off"
          required
        />
        <AppInput
          id="account-legal"
          v-model="form.values.legalName"
          :label="$t('cabinet.legalName')"
          :error="form.errors.legalName ? $t(form.errors.legalName) : undefined"
          autocomplete="off"
        />
      </AppFormPage>
    </template>
  </AppDialog>
</template>
