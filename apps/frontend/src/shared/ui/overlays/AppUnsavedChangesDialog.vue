<script setup lang="ts">
import AppConfirmDialog from './AppConfirmDialog.vue';

const open = defineModel<boolean>({ required: true });
const emit = defineEmits<{ discard: [] }>();
</script>

<template>
  <AppConfirmDialog
    v-model="open"
    :title="$t('common.unsavedChangesTitle')"
    :description="$t('common.unsavedChangesDescription')"
    :cancel-label="$t('common.keepEditing')"
    :confirm-label="$t('common.discardChanges')"
    danger
    @confirm="emit('discard')"
  />
</template>
