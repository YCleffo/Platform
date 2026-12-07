<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';

const route = useRoute();
const { t } = useI18n();

const items = computed<AppTabItem[]>(() => [
  { value: 'settings', label: t('appearance.appearance'), to: { name: 'settings' } },
  { value: 'security', label: t('nav.security'), to: { name: 'security' } },
  { value: 'privacy', label: t('privacy.title'), to: { name: 'privacy' } },
  { value: 'settings-developer', label: t('developer.title'), to: { name: 'settings-developer' } },
  {
    value: 'settings-components',
    label: t('menus.components'),
    to: { name: 'settings-components' },
  },
]);

const active = computed(() => String(route.name ?? 'settings'));
</script>

<template>
  <section class="settings-layout">
    <header class="settings-layout__header">
      <h1>{{ $t('appearance.title') }}</h1>
      <p>{{ $t('appearance.subtitle') }}</p>
    </header>
    <AppTabs
      :model-value="active"
      :items="items"
      :label="$t('appearance.sections')"
    />
    <RouterView />
  </section>
</template>

<style scoped>
.settings-layout {
  width: 100%;
  max-width: 1120px;
  margin: 0 auto;
  display: grid;
  gap: var(--space-24);
}
.settings-layout__header h1 {
  font-size: var(--type-h1-size);
  letter-spacing: var(--type-h1-tracking);
  line-height: var(--type-h1-line);
  font-weight: var(--type-h1-weight);
}
.settings-layout__header p {
  margin-top: var(--space-6);
  color: var(--text-2);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  transition: var(--theme-transition);
}
</style>
