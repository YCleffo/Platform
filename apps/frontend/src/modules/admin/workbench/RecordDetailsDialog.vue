<script setup lang="ts">
import AppRecordDetailsDialog from '@/shared/ui/overlays/AppRecordDetailsDialog.vue';
import RecordView from './RecordView.vue';

defineProps<{
  title: string;
  data: unknown;
  confirmClose?: boolean | 'sensitive';
}>();
const open = defineModel<boolean>({ required: true });
</script>

<template>
  <AppRecordDetailsDialog
    v-model="open"
    :title="title"
    :data="data"
    :confirm-close="confirmClose"
  >
    <template #notice>
      <slot name="notice" />
    </template>
    <template #record>
      <RecordView :data="data" />
    </template>
  </AppRecordDetailsDialog>
</template>
