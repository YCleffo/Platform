<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppConfirmDialog from './AppConfirmDialog.vue';

defineProps<{
  title?: string;
  busy?: boolean;
  description?: string;
  confirmLabel?: string;
  saveLabel?: string;
  cancelLabel?: string;
}>();

const open = defineModel<boolean>({ required: true });
const emit = defineEmits<{ discard: []; save: [] }>();
</script>

<template>
  <AppConfirmDialog
    v-model="open"
    :title="title ?? $t('common.unsavedChangesTitle')"
    :description="description ?? $t('common.unsavedChangesDescription')"
    :cancel-label="cancelLabel ?? $t('common.keepEditing')"
    :confirm-label="confirmLabel ?? $t('common.discardChanges')"
    :busy="busy"
    danger
    @confirm="emit('discard')"
  >
    <template
      v-if="saveLabel || $slots.default"
      #default
    >
      <AppButton
        v-if="saveLabel"
        variant="primary"
        :disabled="busy"
        @click="emit('save')"
      >
        {{ saveLabel }}
      </AppButton>
      <slot />
    </template>
  </AppConfirmDialog>
</template>
