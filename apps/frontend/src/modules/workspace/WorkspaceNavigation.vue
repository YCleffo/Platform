<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import { workspaceDestinations } from './workspaceNavigation';

const route = useRoute();
const { t } = useI18n();
const tabs = computed<AppTabItem[]>(() =>
  workspaceDestinations.map(({ routeName, labelKey }) => ({
    value: routeName,
    label: t(labelKey),
    to: { name: routeName },
  })),
);
</script>

<template>
  <div class="workspace-navigation">
    <AppTabs
      :model-value="String(route.name ?? '')"
      :items="tabs"
      :label="t('workspace.title')"
      size="s"
      scrollable
    />
    <div
      v-if="$slots.actions"
      class="workspace-navigation__actions"
    >
      <slot name="actions" />
    </div>
  </div>
</template>

<style scoped>
.workspace-navigation {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-items: center;
  min-inline-size: 0;
  gap: var(--gap-s);
}

.workspace-navigation:has(.workspace-navigation__actions) {
  grid-template-columns: minmax(0, 1fr) auto;
}
.workspace-navigation__actions {
  display: flex;
  align-items: center;
  gap: var(--gap-s);
}
</style>
