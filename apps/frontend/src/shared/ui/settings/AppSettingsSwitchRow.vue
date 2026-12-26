<script setup lang="ts">
import AppSwitch from '../fields/AppSwitch.vue';
import AppSettingsRow from './AppSettingsRow.vue';

defineProps<{
  id: string;
  label: string;
  description?: string;
  saving?: boolean;
  help?: string;
  disabled?: boolean;
}>();
const model = defineModel<boolean>({ required: true });
</script>

<template>
  <AppSettingsRow
    :label="label"
    :description="description"
    :saving="saving"
    :label-for="id"
    :help="help"
    :disabled="disabled"
  >
    <template #default="{ describedBy }">
      <AppSwitch
        :id="id"
        v-model="model"
        :label="label"
        :show-label="false"
        :disabled="disabled"
        :aria-describedby="describedBy"
      />
    </template>
  </AppSettingsRow>
</template>
