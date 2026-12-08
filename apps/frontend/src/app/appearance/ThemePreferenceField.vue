<script setup lang="ts">
import { useTheme } from '@/app/theme';
import AppRadioGroup from '@/shared/ui/fields/AppRadioGroup.vue';
import { LayoutGrid, Moon, Sun } from '@/shared/ui/icons';

const { theme, setTheme } = useTheme();
const themes = [
  { value: 'light', icon: Sun },
  { value: 'dark', icon: Moon },
  { value: 'system', icon: LayoutGrid },
] as const;

function choose(value: string) {
  const option = themes.find((theme) => theme.value === value);
  if (option) setTheme(option.value);
}
</script>

<template>
  <AppRadioGroup
    name="appearance-theme"
    variant="cards"
    :label="$t('appearance.theme')"
    :model-value="theme"
    :options="
      themes.map((option) => ({ ...option, label: $t(`appearance.theme_${option.value}`) }))
    "
    @update:model-value="choose"
  />
</template>
