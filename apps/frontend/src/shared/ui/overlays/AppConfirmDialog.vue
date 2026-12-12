<script setup lang="ts">
import AppDialog from './AppDialog.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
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
        compact
      />
      <slot />
    </template>
    <template #footer>
      <div class="confirm__actions">
        <AppButton
          variant="secondary"
          :disabled="busy"
          @click="open = false"
        >
          {{ cancelLabel ?? $t('common.cancel') }}
        </AppButton>
        <AppButton
          :variant="danger ? 'danger' : 'primary'"
          leading-icon="check"
          :loading="busy"
          :disabled="confirmDisabled || busy"
          @click="!confirmDisabled && !busy && emit('confirm')"
        >
          {{ confirmLabel }}
        </AppButton>
      </div>
    </template>
  </AppDialog>
</template>

<style scoped>
.confirm__actions {
  display: flex;
  justify-content: flex-end;
  flex-wrap: wrap;
  gap: var(--space-8);
}
</style>
