<script setup lang="ts">
import AppAvatar from '@/shared/ui/surfaces/AppAvatar.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';

defineProps<{
  modelValue: File | null;
  src?: string | Blob | null;
  name?: string | null;
  label: string;
  hint?: string;
  disabled?: boolean;
  busy?: boolean;
}>();
const emit = defineEmits<{
  'update:modelValue': [file: File | null];
  select: [files: File[]];
  clear: [];
}>();
</script>

<template>
  <div class="app-profile-avatar-field">
    <AppAvatar
      :src="src"
      :name="name"
      :label="label"
      size="l"
    />
    <AppFileDropzone
      class="app-profile-avatar-field__picker"
      :model-value="modelValue"
      :label="label"
      :hint="hint"
      accept="image/jpeg,image/png,image/webp"
      compact
      :disabled="disabled"
      :busy="busy"
      @update:model-value="
        emit('update:modelValue', Array.isArray($event) ? ($event[0] ?? null) : $event)
      "
      @select="emit('select', $event)"
      @clear="emit('clear')"
    />
    <slot name="remove" />
  </div>
</template>

<style scoped>
.app-profile-avatar-field {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-12);
  min-width: 0;
}
.app-profile-avatar-field__picker {
  flex: 1 1 min(100%, 16rem);
  min-width: 0;
}
</style>
