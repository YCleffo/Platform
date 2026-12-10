<script setup lang="ts">
import AppConfirmDialog from './AppConfirmDialog.vue';

defineProps<{
  title?: string;
  description?: string;
  confirmLabel?: string;
  cancelLabel?: string;
}>();

const open = defineModel<boolean>({ required: true });
const emit = defineEmits<{ discard: [] }>();
</script>

<template>
  <AppConfirmDialog
    v-model="open"
    :title="title ?? $t('common.unsavedChangesTitle')"
    :description="description ?? $t('common.unsavedChangesDescription')"
    :cancel-label="cancelLabel ?? $t('common.keepEditing')"
    :confirm-label="confirmLabel ?? $t('common.discardChanges')"
    danger
    @confirm="emit('discard')"
  />
</template>
