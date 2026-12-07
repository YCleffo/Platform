<script setup lang="ts">
import { RouterLink } from 'vue-router';
import { ShieldCheck, X } from '@/shared/ui/icons';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import type { AdminSection } from './adminNavigation';

defineProps<{
  open: boolean;
  collapsed: boolean;
  activeRoute: string;
  sections: AdminSection[];
  registerRoot?: (element: unknown) => void;
}>();

const emit = defineEmits<{
  close: [];
}>();

function onClose(): void {
  emit('close');
}
</script>

<template>
  <div
    :ref="registerRoot"
    id="admin-navigation-drawer"
    class="admin__drawer"
    :class="{ 'admin__drawer--collapsed': collapsed }"
    role="dialog"
    aria-modal="true"
    :aria-label="$t('admin.navigation')"
    :aria-hidden="open ? undefined : 'true'"
    :inert="open ? undefined : true"
    tabindex="-1"
  >
    <div class="admin__drawer-head">
      <span class="admin__brand">
        <span
          class="admin__mark"
          aria-hidden="true"
        >
          <ShieldCheck :size="20" />
        </span>
        <strong>{{ $t('admin.title') }}</strong>
      </span>
      <AppIconButton
        :label="$t('common.close')"
        @click="onClose"
      >
        <X
          :size="22"
          aria-hidden="true"
        />
      </AppIconButton>
    </div>
    <nav class="admin__drawer-nav">
      <div
        v-for="section in sections"
        :key="section.key"
      >
        <p class="admin__section-title">{{ section.title }}</p>
        <RouterLink
          v-for="item in section.items"
          :key="item.name"
          class="admin__link"
          :class="{ 'admin__link--active': activeRoute === item.name }"
          :to="{ name: item.name }"
          :aria-current="activeRoute === item.name ? 'page' : undefined"
          @click="onClose"
        >
          <component
            :is="item.icon"
            :size="18"
            aria-hidden="true"
          />
          <span>{{ item.label }}</span>
        </RouterLink>
      </div>
    </nav>
  </div>
</template>

<style scoped>
.admin__drawer {
  position: fixed;
  inset: 0;
  z-index: 800;
  display: none;
  flex-direction: column;
  padding: max(var(--space-12), env(safe-area-inset-top)) var(--pad-page-mobile-horizontal)
    max(var(--space-16), env(safe-area-inset-bottom));
  background: var(--bg);
  overflow-y: auto;
}

.admin-drawer-enter-active,
.admin-drawer-leave-active {
  transition:
    var(--theme-transition),
    opacity var(--motion-enter-duration) var(--motion-ease);
}

.admin-drawer-leave-active {
  pointer-events: none;
  transition:
    var(--theme-transition),
    opacity var(--motion-leave-duration) var(--motion-ease);
}

.admin-drawer-enter-from,
.admin-drawer-leave-to {
  opacity: 0;
}
.admin__drawer-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding-bottom: var(--space-12);
  border-bottom: 1px solid var(--border);
}
.admin__drawer-nav {
  display: grid;
  gap: var(--space-16);
  padding-top: var(--space-16);
}
.admin__brand {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
  padding: 0 var(--space-8);
  color: var(--text-1);
}
.admin__brand strong {
  font-size: var(--type-body-medium-emphasis-size);
  font-weight: var(--type-body-medium-emphasis-weight);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  line-height: var(--type-body-medium-emphasis-line);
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
.admin__link svg {
  flex: 0 0 auto;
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
.admin__drawer--collapsed .admin__link {
  justify-content: center;
  gap: 0;
  padding-left: 0;
  padding-right: 0;
}
@media (max-width: 960px) {
  .admin__drawer {
    display: flex;
  }
  .admin__drawer .admin__link {
    min-height: 44px;
  }
}
@media (prefers-reduced-motion: reduce) {
  .admin__link {
    transition: none;
  }
}
</style>
