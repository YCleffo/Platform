<script setup lang="ts">
import AppDialog from './AppDialog.vue';
import AppFormActions from '@/shared/ui/surfaces/AppFormActions.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';

withDefaults(
  defineProps<{
    title: string;
    description?: string;
    confirmLabel: string;
    cancelLabel?: string;
    busy?: boolean;
    actionError?: string | null;
    confirmDisabled?: boolean;
    danger?: boolean;
  }>(),
  {
    description: undefined,
    cancelLabel: undefined,
    busy: false,
    actionError: null,
    confirmDisabled: false,
    danger: false,
  },
);

const open = defineModel<boolean>({ default: false });
const emit = defineEmits<{ confirm: [] }>();
</script>

<template>
  <AppDialog
    v-model="open"
    :title="title"
    :description="description"
    :persistent="busy"
    size="s"
  >
    <template
      v-if="$slots.default || actionError"
      #default
    >
      <AppErrorState
        v-if="actionError"
        :message="actionError"
        inline
      />
      <slot />
    </template>
    <template #footer>
      <AppFormActions
        class="confirm__actions"
        submit-type="button"
        :submit-label="confirmLabel"
        :submit-variant="danger ? 'danger' : 'primary'"
        :submit-disabled="confirmDisabled"
        :cancel-label="cancelLabel"
        :submitting="busy"
        @submit="emit('confirm')"
        @cancel="open = false"
      />
    </template>
  </AppDialog>
</template>
