<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { useAdminResourceConfigs } from './adminConfigs';
import ResourceTable from './workbench/ResourceTable.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';

const route = useRoute();
const configs = useAdminResourceConfigs();
const key = computed(() => String(route.meta.adminResource ?? ''));
const config = computed(() => configs.value[key.value]);
</script>

<template>
  <ResourceTable
    v-if="config"
    :config="config"
    contained
  />
  <AppErrorState
    v-else
    :message="$t('admin.unknownResource')"
  />
</template>
