<script setup lang="ts">
import AppIconButton from '../actions/AppIconButton.vue';
import { AppIcon } from '@/shared/ui/icons';

withDefaults(
  defineProps<{
    direction: 'down' | 'up';
    fieldLabel?: string;
    variant?: 'secondary' | 'ghost';
    disabled?: boolean;
  }>(),
  { fieldLabel: '', variant: 'secondary', disabled: false },
);
</script>

<template>
  <AppIconButton
    size="xs"
    :variant="variant"
    :disabled="disabled"
    :label="
      $t(direction === 'down' ? 'common.decrease' : 'common.increase', {
        label: fieldLabel || $t('common.numericValue'),
      })
    "
  >
    <AppIcon
      :name="direction === 'down' ? 'minus' : 'plus'"
      :size="16"
      aria-hidden="true"
    />
  </AppIconButton>
</template>
