<script setup lang="ts">
import AdminNavigationList from './AdminNavigationList.vue';
import { ShieldCheck, X } from '@/shared/ui/icons';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import type { AdminSection } from './adminNavigation';

defineProps<{
  open: boolean;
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
    <AdminNavigationList
      class="admin__drawer-nav"
      :sections="sections"
      :active-route="activeRoute"
      touch
      @select="onClose"
    />
  </div>
</template>

<style scoped>
.admin__drawer {
  position: fixed;
  inset: 0;
  z-index: var(--z-shell-overlay);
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
@media (max-width: 960px) {
  .admin__drawer {
    display: flex;
  }
}
</style>
