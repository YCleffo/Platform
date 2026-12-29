<script setup lang="ts">
import { ChevronRight } from '@/shared/ui/icons';
import AppNavLink from '@/shared/ui/navigation/AppNavLink.vue';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';

defineProps<{
  items: readonly AppTabItem[];
  label: string;
  active?: string;
  persistent?: boolean;
}>();
</script>

<template>
  <AppCard padding="list">
    <nav
      class="app-settings-page__directory"
      :class="{ 'app-settings-page__directory--persistent': persistent }"
      :aria-label="label"
      :data-route-focus-preserve="persistent ? '' : undefined"
    >
      <ul class="settings-directory__sections">
        <li
          v-for="item in items"
          :key="item.value"
          class="settings-directory__section"
        >
          <AppNavLink
            v-tooltip.right.overflow="persistent"
            :aria-label="item.label"
            :to="item.to!"
            :data-settings-section-link="item.value"
            :current="item.value === active"
            class="settings-directory__link"
          >
            <span data-tooltip-label>{{ item.label }}</span>
            <ChevronRight
              size="var(--icon-s)"
              aria-hidden="true"
            />
          </AppNavLink>
        </li>
      </ul>
    </nav>
  </AppCard>
</template>

<style scoped>
.settings-directory__sections {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  margin: 0;
  padding: 0;
  list-style: none;
}

.settings-directory__section + .settings-directory__section {
  border-block-start: var(--control-stroke) solid var(--border);
}

.settings-directory__link {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-8);
  min-block-size: var(--control-size-m);
  padding: var(--space-6) var(--space-8);
  color: var(--text-1);
  text-decoration: none;
  overflow-wrap: break-word;
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  transition: var(--theme-transition);
}

.settings-directory__section:first-child .settings-directory__link {
  border-start-start-radius: var(--radius-control-m);
  border-start-end-radius: var(--radius-control-m);
}

.settings-directory__section:last-child .settings-directory__link {
  border-end-start-radius: var(--radius-control-m);
  border-end-end-radius: var(--radius-control-m);
}

.settings-directory__link > svg {
  flex: none;
  color: var(--text-2);
}

.app-settings-page__directory--persistent .settings-directory__link > span {
  min-inline-size: 0;
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.settings-directory__link:hover,
.settings-directory__link:focus-visible {
  background: var(--surface-hover);
}

.settings-directory__link[aria-current='page'] {
  background: var(--selected-surface);
  color: var(--accent-text);
}

.app-settings-page__directory:not(.app-settings-page__directory--persistent)
  .settings-directory__link[aria-current='page'] {
  font-weight: var(--type-body-medium-emphasis-weight);
}

.settings-directory__link[aria-current='page'] > svg {
  color: inherit;
}
</style>
