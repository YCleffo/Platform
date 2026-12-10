<script setup lang="ts">
import { useId } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import AppNavRail from '@/shared/ui/navigation/AppNavRail.vue';
import AppSidebarToggle from '@/shared/ui/navigation/AppSidebarToggle.vue';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import type { MenuGroup, MenuLink } from './appNavigationLinks';

export interface WorkspaceSidebar {
  id: string;
  label: string;
  home: RouteLocationRaw;
  groups: readonly MenuGroup[];
  activeRoute?: string;
}

defineProps<{
  sidebar: WorkspaceSidebar;
  collapsed: boolean;
  activeRoute: string;
}>();
const emit = defineEmits<{ toggle: []; prefetch: [link: MenuLink] }>();
const navigationId = useId();
</script>

<template>
  <aside
    class="app-workspace-sidebar"
    :class="{ 'app-workspace-sidebar--collapsed': collapsed }"
    :aria-label="sidebar.label"
  >
    <div class="app-workspace-sidebar__heading">
      <RouterLink
        :to="sidebar.home"
        class="app-workspace-sidebar__brand"
        :tabindex="collapsed ? -1 : undefined"
        :aria-hidden="collapsed || undefined"
      >
        {{ $t('app.name') }}
      </RouterLink>
      <AppSidebarToggle
        :expanded="!collapsed"
        :controls="navigationId"
        @toggle="emit('toggle')"
      />
    </div>
    <div class="app-workspace-sidebar__scroll">
      <AppNavRail
        :id="navigationId"
        class="app-workspace-sidebar__nav"
        :label="sidebar.label"
        :active-key="activeRoute"
      >
        <div
          v-for="group in sidebar.groups"
          :key="group.key"
          class="app-workspace-sidebar__group"
          :role="sidebar.groups.length > 1 ? 'group' : undefined"
          :aria-label="sidebar.groups.length > 1 ? group.title : undefined"
        >
          <RouterLink
            v-for="item in group.links"
            :key="item.routeName"
            v-tooltip.right="collapsed"
            class="app-workspace-sidebar__link"
            :to="item.to ?? { name: item.routeName }"
            :aria-label="item.label"
            :aria-current="activeRoute === item.routeName ? 'page' : undefined"
            active-class=""
            exact-active-class=""
            @pointerenter="emit('prefetch', item)"
            @focus="emit('prefetch', item)"
          >
            <component
              :is="item.icon"
              :size="21"
              aria-hidden="true"
            />
            <span class="app-workspace-sidebar__label">{{ item.label }}</span>
          </RouterLink>
        </div>
      </AppNavRail>
    </div>
  </aside>
</template>

<style scoped>
.app-workspace-sidebar {
  position: sticky;
  inset-block-start: 0;
  display: grid;
  grid-template-rows: auto minmax(0, 1fr);
  gap: var(--space-8);
  block-size: 100dvh;
  min-inline-size: 0;
  padding: var(--space-8);
  border-inline-end: var(--control-stroke) solid var(--border);
  background: var(--surface);
}
.app-workspace-sidebar__heading {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: center;
  min-block-size: var(--action-touch-min);
  padding-inline-start: var(--space-8);
}
.app-workspace-sidebar__scroll {
  overflow: hidden auto;
  overscroll-behavior: contain;
  scrollbar-width: thin;
}
.app-workspace-sidebar__nav {
  display: grid;
  gap: var(--space-8);
  min-inline-size: 0;
}
.app-workspace-sidebar__group {
  display: grid;
  gap: var(--space-2);
  min-inline-size: 0;
}
.app-workspace-sidebar__group + .app-workspace-sidebar__group {
  padding-block-start: var(--space-8);
  border-block-start: var(--control-stroke) solid var(--border);
}
.app-workspace-sidebar__link {
  display: grid;
  grid-template-columns: var(--action-touch-min) minmax(0, 1fr);
  align-items: center;
  min-inline-size: 0;
  min-block-size: var(--action-touch-min);
  border-radius: var(--radius-control-m);
  overflow: hidden;
  color: var(--text-2);
  text-decoration: none;
  transition: var(--theme-transition);
}
.app-workspace-sidebar__link > svg {
  justify-self: center;
}
.app-workspace-sidebar__link[aria-current='page'] {
  color: var(--accent-text);
  font-weight: var(--type-body-small-emphasis-weight);
}
.app-workspace-sidebar__link:hover,
.app-workspace-sidebar__link:focus-visible {
  background: var(--surface-hover);
}
.app-workspace-sidebar__link:focus-visible,
.app-workspace-sidebar__brand:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}
.app-workspace-sidebar__brand {
  color: var(--text-1);
  font-size: var(--type-body-medium-emphasis-size);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  text-decoration: none;
}
.app-workspace-sidebar__brand,
.app-workspace-sidebar__label {
  min-inline-size: 0;
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
  opacity: 1;
  transition:
    var(--theme-transition),
    opacity var(--motion-control-duration) var(--motion-segment-ease);
}
.app-workspace-sidebar:not(.app-workspace-sidebar--collapsed)
  :is(.app-workspace-sidebar__brand, .app-workspace-sidebar__label) {
  transition-delay: calc(var(--motion-control-duration) / 2);
}
.app-workspace-sidebar--collapsed
  :is(.app-workspace-sidebar__brand, .app-workspace-sidebar__label) {
  opacity: 0;
}
</style>
