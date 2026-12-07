<script setup lang="ts">
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { RouterLink } from 'vue-router';
import { ChevronLeft, ChevronRight, LayoutGrid, ShieldCheck } from '@/shared/ui/icons';
import AppTooltip from '@/shared/ui/overlays/AppTooltip.vue';
import type { AdminSection } from './adminNavigation';

defineProps<{
  collapsed: boolean;
  resizing: boolean;
  sidebarWidth: number;
  activeRoute: string;
  sections: AdminSection[];
}>();

const emit = defineEmits<{
  toggle: [];
  'resize-start': [event: PointerEvent];
  'resize-by': [delta: number];
}>();

function onToggle(): void {
  emit('toggle');
}

function onResizePointerDown(event: PointerEvent): void {
  emit('resize-start', event);
}

function onResizeLeft(): void {
  emit('resize-by', -10);
}

function onResizeRight(): void {
  emit('resize-by', 10);
}
</script>

<template>
  <aside
    class="admin__sidebar"
    :class="{
      'admin__sidebar--collapsed': collapsed,
      'admin__sidebar--resizing': resizing,
    }"
    :aria-label="$t('admin.navigation')"
  >
    <div class="admin__sidebar-head">
      <RouterLink
        v-tooltip.right="collapsed"
        class="admin__brand"
        :to="{ name: 'admin-dashboard' }"
        :aria-label="collapsed ? $t('admin.title') : undefined"
      >
        <span
          class="admin__mark"
          aria-hidden="true"
        >
          <ShieldCheck :size="20" />
        </span>
        <span
          class="admin__brand-copy"
          :aria-hidden="collapsed"
        >
          <strong>{{ $t('admin.title') }}</strong>
          <small>{{ $t('admin.brandSubtitle') }}</small>
        </span>
      </RouterLink>
      <button
        v-tooltip="true"
        type="button"
        class="admin__collapse"
        :aria-label="collapsed ? $t('admin.expandSidebar') : $t('admin.collapseSidebar')"
        :aria-expanded="!collapsed"
        @click="onToggle"
      >
        <ChevronRight
          v-if="collapsed"
          :size="18"
          aria-hidden="true"
        />
        <ChevronLeft
          v-else
          :size="18"
          aria-hidden="true"
        />
      </button>
    </div>

    <div
      class="admin__resize"
      role="separator"
      aria-orientation="vertical"
      :aria-label="$t('admin.resizeSidebar')"
      :aria-valuemin="68"
      :aria-valuemax="340"
      :aria-valuenow="collapsed ? 68 : sidebarWidth"
      tabindex="0"
      @pointerdown="onResizePointerDown"
      @keydown.left.prevent="onResizeLeft"
      @keydown.right.prevent="onResizeRight"
    />

    <nav class="admin__nav">
      <div
        v-for="section in sections"
        :key="section.key"
        class="admin__section"
      >
        <p
          v-if="!collapsed"
          class="admin__section-title"
        >
          {{ section.title }}
        </p>
        <AppTooltip
          v-for="item in section.items"
          :key="item.name"
          :content="item.label"
          :disabled="!collapsed"
        >
          <RouterLink
            class="admin__link"
            :class="{ 'admin__link--active': activeRoute === item.name }"
            :to="{ name: item.name }"
            :aria-current="activeRoute === item.name ? 'page' : undefined"
            :aria-label="collapsed ? item.label : undefined"
          >
            <component
              :is="item.icon"
              :size="18"
              aria-hidden="true"
            />
            <span class="admin__link-label">{{ item.label }}</span>
          </RouterLink>
        </AppTooltip>
      </div>
    </nav>

    <div class="admin__sidebar-footer">
      <AppTooltip
        :content="$t('admin.customerSite')"
        :disabled="!collapsed"
      >
        <RouterLink
          :to="{ name: 'catalog' }"
          class="admin__link"
          :aria-label="collapsed ? $t('admin.customerSite') : undefined"
        >
          <LayoutGrid
            :size="18"
            aria-hidden="true"
          />
          <span class="admin__link-label">{{ $t('admin.customerSite') }}</span>
        </RouterLink>
      </AppTooltip>
    </div>
  </aside>
</template>

<style scoped>
.admin__sidebar {
  position: sticky;
  top: 0;
  z-index: 12;
  display: flex;
  flex-direction: column;
  gap: var(--admin-sidebar-gap);
  height: 100dvh;
  padding: 0 var(--space-12) var(--space-20);
  border-right: 1px solid var(--border);
  background: var(--surface);
  overflow: visible;
}
.admin__sidebar-head {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
  min-height: var(--admin-topbar-height);
}
.admin__brand {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
  padding: 0 var(--space-8);
  color: var(--text-1);
}
.admin__brand-copy {
  display: grid;
  gap: var(--space-2);
  min-width: 0;
  max-width: 150px;
  overflow: hidden;
  opacity: 1;
  transition:
    max-width var(--motion-control-duration) var(--motion-ease),
    opacity var(--motion-fast-duration) var(--motion-ease),
    var(--theme-transition);
}
.admin__brand-copy strong,
.admin__brand-copy small {
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.admin__resize {
  position: absolute;
  top: 0;
  right: -3px;
  z-index: 2;
  width: 6px;
  height: 100%;
  cursor: col-resize;
  outline: none;
}
.admin__resize::after {
  position: absolute;
  top: 0;
  bottom: 0;
  left: 2px;
  width: 1px;
  background: var(--border);
  content: '';
  transition:
    opacity var(--motion-fast-duration) var(--motion-ease),
    var(--theme-transition);
}
.admin__resize:hover::after,
.admin__resize:focus-visible::after,
.admin__sidebar--resizing .admin__resize::after {
  background: var(--accent);
  opacity: 0.55;
}
.admin__collapse {
  position: absolute;
  top: var(--space-20);
  right: -14px;
  z-index: 3;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 28px;
  height: 28px;
  flex: 0 0 auto;
  border: 1px solid var(--border);
  border-radius: 50%;
  background: var(--surface);
  color: var(--text-2);
  box-shadow: var(--shadow-soft);
  transition: var(--theme-transition);
}
.admin__collapse:hover {
  border-color: var(--accent);
  color: var(--text-1);
}
.admin__sidebar--collapsed .admin__brand-copy {
  max-width: 0;
  opacity: 0;
}
.admin__sidebar--collapsed .admin__sidebar-footer {
  padding-top: var(--space-4);
}
.admin__brand strong {
  font-size: var(--type-body-medium-emphasis-size);
  font-weight: var(--type-body-medium-emphasis-weight);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  line-height: var(--type-body-medium-emphasis-line);
}
.admin__brand small {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  color: var(--text-3);
}
.admin__mark {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 34px;
  height: 34px;
  border-radius: 10px;
  background: var(--accent);
  color: var(--on-accent);
  flex: 0 0 auto;
}
.admin__nav {
  display: grid;
  gap: var(--admin-nav-gap);
  overflow-y: auto;
  overflow-x: hidden;
}
.admin__section {
  display: grid;
  gap: var(--admin-section-gap);
}
.admin__section-title {
  padding: var(--space-4) var(--space-8);
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  letter-spacing: 0.04em;
  text-transform: uppercase;
  white-space: nowrap;
  overflow: hidden;
  color: var(--text-3);
}
.admin__link {
  display: flex;
  min-width: 0;
  align-items: center;
  gap: var(--space-8);
  min-height: 38px;
  padding: var(--space-6) var(--space-8);
  border-radius: var(--radius-control-s);
  color: var(--text-2);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  text-decoration: none;
  overflow: hidden;
  transition:
    gap var(--motion-control-duration) var(--motion-ease),
    var(--theme-transition);
}
.admin__link-label {
  flex: 1;
  min-width: 0;
  max-width: none;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  opacity: 1;
  transition:
    max-width var(--motion-control-duration) var(--motion-ease),
    opacity var(--motion-fast-duration) var(--motion-ease),
    var(--theme-transition);
}
.admin__sidebar--collapsed .admin__link {
  justify-content: center;
  gap: 0;
  padding-left: 0;
  padding-right: 0;
}
.admin__link svg {
  flex: 0 0 auto;
}
.admin__sidebar--collapsed .admin__link-label {
  max-width: 0;
  opacity: 0;
}
.admin__link:hover {
  background: var(--surface-hover);
  color: var(--text-1);
}
.admin__link--active {
  background: var(--accent-soft);
  color: var(--accent-text);
  font-weight: var(--type-body-medium-emphasis-weight);
}
.admin__sidebar-footer {
  margin-top: auto;
  border-top: 1px solid var(--border);
  padding-top: var(--space-8);
}
.admin__sidebar--resizing .admin__brand-copy,
.admin__sidebar--resizing .admin__link,
.admin__sidebar--resizing .admin__link-label {
  transition: none;
}
@media (max-width: 960px) {
  .admin__resize {
    display: none;
  }

  .admin__sidebar {
    display: none;
  }
}
@media (prefers-reduced-motion: reduce) {
  .admin__sidebar,
  .admin__brand-copy,
  .admin__link,
  .admin__link-label,
  .admin__collapse {
    transition: none;
  }
}
</style>
