<script setup lang="ts">
import { ref, watch } from 'vue';
import AppFormDialog from '@/shared/ui/overlays/AppFormDialog.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import type { RoleOption } from './accountPresentation';
import type { AccountRole } from '@/shared/types';

const props = defineProps<{
  memberEmail: string;
  roles: RoleOption[];
  busy: boolean;
  error: string | null;
}>();

const open = defineModel<boolean>({ default: false });

const emit = defineEmits<{
  confirm: [role: AccountRole];
}>();

const selected = ref<AccountRole | ''>('');

watch(
  open,
  (value) => {
    if (value) selected.value = props.roles[0]?.value ?? '';
  },
  { immediate: true },
);

function submit(): void {
  if (selected.value !== '' && !props.busy) {
    emit('confirm', selected.value);
  }
}
</script>

<template>
  <AppFormDialog
    v-model="open"
    :title="$t('account.roleDialogTitle')"
    :description="$t('account.roleDialogDescription', { email: memberEmail })"
    size="s"
    :submitting="busy"
    :submit-disabled="selected === ''"
    :action-error="error"
    @submit="submit"
  >
    <AppDropdown
      id="member-role"
      v-model="selected"
      :label="$t('account.selectRole')"
      :options="roles"
      :disabled="busy"
      show-label
    />
  </AppFormDialog>
</template>
