<script setup lang="ts">
import AppDialog from './AppDialog.vue';
import AppPage from '../pages/AppPage.vue';
import AppStructuredData from '../surfaces/AppStructuredData.vue';

defineProps<{
  title: string;
  data: unknown;
  confirmClose?: boolean | 'sensitive';
}>();
const open = defineModel<boolean>({ required: true });
</script>

<template>
  <AppDialog
    v-model="open"
    :title="title"
    :confirm-close="confirmClose"
    size="full"
  >
    <AppPage
      embedded
      as="div"
    >
      <slot name="notice" />
      <slot name="record">
        <AppStructuredData :data="data" />
      </slot>
    </AppPage>
  </AppDialog>
</template>
