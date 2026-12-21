<script setup lang="ts">
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { AppIcon } from '@/shared/ui/icons';
import { useShellPreferences } from './useShellPreferences';

defineProps<{ appearance?: { routeName: string; label: string } }>();

const { isDark, toggleTheme, localeLabel, toggleLocale } = useShellPreferences();
</script>

<template>
  <div class="app-shell-preferences">
    <AppIconButton
      :label="$t(isDark ? 'theme.light' : 'theme.dark')"
      @click="toggleTheme"
    >
      <AppIcon
        :name="isDark ? 'sun' : 'moon'"
        size="var(--icon-m)"
      />
    </AppIconButton>
    <AppIconButton
      :label="`${localeLabel}: ${$t('theme.locale')}`"
      data-testid="shell-locale-toggle"
      @click="toggleLocale"
    >
      <span class="app-shell-preferences__locale">{{ localeLabel }}</span>
    </AppIconButton>
    <AppIconButton
      v-if="appearance"
      icon="monitor"
      :label="appearance.label"
      :to="{ name: appearance.routeName }"
    />
  </div>
</template>

<style scoped>
.app-shell-preferences {
  display: inline-flex;
  align-items: center;
  gap: var(--space-4);
}

.app-shell-preferences__locale {
  font-size: var(--type-body-small-emphasis-size);
  font-weight: var(--type-body-small-emphasis-weight);
  line-height: var(--type-body-small-emphasis-line);
  letter-spacing: var(--type-body-small-emphasis-tracking);
}
</style>
