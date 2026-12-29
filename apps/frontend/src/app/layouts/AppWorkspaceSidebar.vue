<script setup lang="ts">
import { useId } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import { navigationLocation } from '@/shared/navigation/activeRoute';
import AppNavLink from '@/shared/ui/navigation/AppNavLink.vue';
import AppNavRail from '@/shared/ui/navigation/AppNavRail.vue';
import AppSidebarToggle from '@/shared/ui/navigation/AppSidebarToggle.vue';
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';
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
    <div class="app-workspace-sidebar__heading app-header-band">
      <AppSidebarToggle
        class="app-workspace-sidebar__toggle"
        :expanded="!collapsed"
        :controls="navigationId"
        @toggle="emit('toggle')"
      />
      <RouterLink
        v-tooltip.right.overflow="!collapsed"
        :to="sidebar.home"
        :aria-label="$t('app.name')"
        class="app-workspace-sidebar__brand"
        :tabindex="collapsed ? -1 : undefined"
        :aria-hidden="collapsed || undefined"
      >
        {{ $t('app.name') }}
      </RouterLink>
    </div>
    <AppScrollArea
      v-slot="{ viewport }"
      :rail="!collapsed"
      :label="sidebar.label"
      compact
    >
      <div
        v-bind="viewport"
        class="app-workspace-sidebar__scroll"
      >
        <AppNavRail
          :id="navigationId"
          class="app-workspace-sidebar__nav"
          :label="sidebar.label"
          :active-key="activeRoute"
          marker-size="s"
          hover-preview
        >
          <div
            v-for="group in sidebar.groups"
            :key="group.key"
            class="app-workspace-sidebar__group"
            :role="sidebar.groups.length > 1 ? 'group' : undefined"
            :aria-label="sidebar.groups.length > 1 ? group.title : undefined"
          >
            <AppNavLink
              v-for="item in group.links"
              :key="item.routeName"
              v-tooltip.right.overflow="true"
              class="app-workspace-sidebar__link"
              :to="navigationLocation(item)"
              :aria-label="item.label"
              :current="activeRoute === item.routeName"
              @pointerenter="emit('prefetch', item)"
              @focus="emit('prefetch', item)"
            >
              <span
                class="app-workspace-sidebar__icon"
                aria-hidden="true"
              >
                <component
                  :is="item.icon"
                  size="var(--icon-m)"
                />
              </span>
              <span
                class="app-workspace-sidebar__label"
                data-tooltip-label
              >
                {{ item.label }}
              </span>
            </AppNavLink>
          </div>
        </AppNavRail>
      </div>
    </AppScrollArea>
  </aside>
</template>

<style scoped>
.app-workspace-sidebar {
  --workspace-sidebar-inset: min(
    var(--space-8),
    (var(--app-header-desktop-min-height) - var(--control-size-m)) / 2
  );
  --workspace-sidebar-leading: calc(
    var(--app-header-desktop-min-height) - 2 * var(--workspace-sidebar-inset)
  );
  position: sticky;
  inset-block-start: 0;
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  grid-template-rows: var(--app-layout-header-height) minmax(0, 1fr);
  block-size: 100dvh;
  min-inline-size: 0;
  background: var(--surface);
}
.app-workspace-sidebar::after {
  position: absolute;
  inset-block: 0;
  inset-inline-end: 0;
  border-inline-end: var(--control-stroke) solid var(--border);
  pointer-events: none;
  content: '';
}
.app-workspace-sidebar__heading {
  display: grid;
  grid-template-columns: var(--workspace-sidebar-leading) minmax(0, 1fr);
  column-gap: clamp(0px, 100% - var(--workspace-sidebar-leading), var(--space-6));
  grid-template-rows: var(--app-header-desktop-min-height);
  align-items: center;
  align-content: start;
  padding-inline: var(--workspace-sidebar-inset);
  overflow: clip;
}
.app-workspace-sidebar__toggle {
  justify-self: center;
}
.app-workspace-sidebar__scroll {
  overflow: hidden auto;
  overscroll-behavior: contain;
  padding-block: var(--space-8);
  padding-inline: var(--workspace-sidebar-inset);
  scroll-padding-block: var(--space-8);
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
  grid-template-columns: var(--workspace-sidebar-leading) minmax(0, 1fr);
  column-gap: clamp(0px, 100% - var(--workspace-sidebar-leading), var(--space-6));
  align-items: center;
  min-inline-size: 0;
  min-block-size: var(--control-size-m);
  border-radius: var(--radius-control-m);
  overflow: hidden;
  color: var(--text-2);
  text-decoration: none;
  transition: var(--theme-transition);
}
.app-workspace-sidebar__icon {
  position: relative;
  isolation: isolate;
  display: grid;
  place-items: center;
  justify-self: center;
  inline-size: var(--control-h-s);
  block-size: var(--control-h-s);
  border-radius: var(--radius-control-m);
  transition: var(--theme-transition);
}
.app-workspace-sidebar__icon::before {
  position: absolute;
  z-index: -1;
  inset: 0;
  border-radius: inherit;
  background: var(--surface-hover);
  opacity: 0;
  transform: scale(0.86);
  pointer-events: none;
  content: '';
  transition:
    var(--theme-transition),
    opacity var(--motion-enter-duration) var(--motion-nav-ease),
    transform var(--motion-enter-duration) var(--motion-nav-ease);
}
.app-workspace-sidebar__link[aria-current='page'] {
  color: var(--accent-text);
  font-weight: var(--type-body-small-emphasis-weight);
}
.app-workspace-sidebar__link:is([aria-current='page'], :hover, :focus-visible, :active)
  .app-workspace-sidebar__icon::before {
  opacity: 1;
  transform: none;
}
.app-workspace-sidebar__link:active .app-workspace-sidebar__icon::before {
  background: var(--surface-2);
}
.app-workspace-sidebar__link:focus-visible {
  outline: none;
}
.app-workspace-sidebar__link:focus-visible .app-workspace-sidebar__icon,
.app-workspace-sidebar__brand:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}
.app-workspace-sidebar__brand {
  justify-self: start;
  max-inline-size: 100%;
  color: var(--text-1);
  font-size: var(--type-body-medium-emphasis-size);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  text-decoration: none;
}
:is(.app-workspace-sidebar__brand, .app-workspace-sidebar__label) {
  min-inline-size: 0;
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
  opacity: 1;
  transition:
    var(--theme-transition),
    opacity var(--motion-fast-duration) var(--motion-ease) var(--motion-control-duration);
}
.app-workspace-sidebar--collapsed .app-workspace-sidebar__scroll {
  /* The native viewport still handles wheel, touch and keyboard movement. */
  scrollbar-width: none;
}
.app-workspace-sidebar--collapsed
  :is(.app-workspace-sidebar__brand, .app-workspace-sidebar__label) {
  opacity: 0;
  transition: var(--theme-transition);
  pointer-events: none;
}
</style>
