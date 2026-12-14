<script setup lang="ts">
import { computed, getCurrentInstance } from 'vue';
import type { Router } from 'vue-router';
import {
  Bell,
  ChevronLeft,
  ChevronRight,
  Clock,
  Layers,
  LayoutGrid,
  Trash2,
} from '@/shared/ui/icons';
import { i18n } from '@/shared/i18n';
import { shortcutAria, shortcutLabel } from '@/shared/navigation/shortcuts';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { useNotifications } from '@/modules/notifications/useNotifications';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { useToast } from '@/shared/composables/useToast';
import { useOperationsCenter } from './useOperationsCenter';
import { globalSearchLocation, useHeaderSearch } from '@/shared/navigation/headerSearch';
import { usePageHistory } from '@/shared/navigation/usePageHistory';

withDefaults(
  defineProps<{
    showNotifications?: boolean;
    notificationsVariant?: 'ghost' | 'secondary';
    showWorkspaceLinks?: boolean;
    showSpotlight?: boolean;
    showOperations?: boolean;
    showBack?: boolean;
    compact?: boolean;
  }>(),
  {
    showNotifications: false,
    notificationsVariant: 'ghost',
    showWorkspaceLinks: false,
    showSpotlight: true,
    showOperations: true,
    showBack: false,
    compact: false,
  },
);

const vm = getCurrentInstance();
const operations = useOperationsCenter();
const notifications = useNotifications();
const auth = useAdminAuthStore();
const headerSearch = useHeaderSearch();
const pageSearch = computed(() => headerSearch?.field.value);
const hasWorkspaceSearch = computed(() => Boolean(pageSearch.value || auth.isAuthenticated));
const toast = useToast();
const notificationsOffline = computed(
  () =>
    operations.notificationsAvailable === false &&
    auth.isAuthenticated &&
    auth.can('notifications.use') &&
    !!operations.organizationId,
);

function openNotifications(event: MouseEvent): void {
  if (notificationsOffline.value) {
    toast.show(t('workspace.notificationServiceUnavailable'), 'warning');
  } else if (event.currentTarget instanceof HTMLElement) {
    notifications.panelAnchor = event.currentTarget;
  }
}

function t(key: string): string {
  return String(i18n.global.t(key));
}

function getRouter(): Router | undefined {
  return vm?.appContext.config.globalProperties.$router as Router | undefined;
}

const { canGoBack, canGoForward, goBack, goForward } = usePageHistory(getRouter());

function startSearch(event: MouseEvent): void {
  if (pageSearch.value) {
    headerSearch?.open(
      event.currentTarget instanceof HTMLElement ? event.currentTarget : undefined,
    );
  } else if (auth.isAuthenticated) {
    void getRouter()?.push(globalSearchLocation(''));
  } else {
    operations.commandPaletteOpen = true;
  }
}
</script>

<template>
  <div
    class="ws-shell-controls"
    :class="{ 'ws-shell-controls--compact': compact }"
    data-testid="workspace-shell-controls"
  >
    <AppIconButton
      v-if="showBack && canGoBack"
      class="ws-shell-controls__back"
      size="s"
      :label="t('nav.back')"
      data-testid="shell-back-btn"
      @click="goBack"
    >
      <ChevronLeft
        size="var(--icon-control)"
        aria-hidden="true"
      />
    </AppIconButton>
    <AppIconButton
      v-if="showBack && canGoForward"
      class="ws-shell-controls__back"
      size="s"
      :label="t('menus.forward')"
      data-testid="shell-forward-btn"
      @click="goForward"
    >
      <ChevronRight
        size="var(--icon-control)"
        aria-hidden="true"
      />
    </AppIconButton>

    <AppButton
      v-if="showSpotlight"
      icon="search"
      variant="ghost"
      size="s"
      :aria-haspopup="hasWorkspaceSearch ? undefined : 'dialog'"
      :label="
        pageSearch?.mode === 'local'
          ? t('workbench.searchPage')
          : hasWorkspaceSearch
            ? t('workspace.searchTitle')
            : `${t('nav.spotlight')} (${shortcutLabel('spotlight')})`
      "
      :aria-keyshortcuts="hasWorkspaceSearch ? undefined : shortcutAria('spotlight')"
      :data-header-search-trigger="hasWorkspaceSearch ? '' : undefined"
      :data-testid="hasWorkspaceSearch ? 'header-search-trigger' : 'command-palette-trigger'"
      @click="startSearch"
    />

    <AppIconButton
      v-if="showOperations"
      class="ws-shell-controls__icon-btn ws-shell-controls__operations-btn"
      :label="t('nav.operations') + ': ' + operations.activeBadgeCount"
      size="s"
      data-testid="operations-drawer-trigger"
      @click="operations.drawerOpen = true"
    >
      <Clock
        size="var(--icon-control)"
        aria-hidden="true"
      />
      <span
        v-if="operations.activeBadgeCount > 0"
        class="ws-shell-controls__badge"
        data-testid="operations-badge-count"
        aria-hidden="true"
      >
        {{ Math.min(operations.activeBadgeCount, 99) }}
      </span>
    </AppIconButton>

    <AppIconButton
      v-if="showNotifications && (notifications.scope || notificationsOffline)"
      :aria-haspopup="notificationsOffline ? undefined : 'dialog'"
      :aria-expanded="notificationsOffline ? undefined : !!notifications.panelAnchor"
      class="ws-shell-controls__icon-btn"
      :label="
        notificationsOffline
          ? t('workspace.notificationServiceUnavailable')
          : t('nav.notifications') + ': ' + notifications.unreadCount
      "
      :variant="notificationsVariant"
      round
      size="s"
      data-testid="shell-notifications-link"
      @click="openNotifications"
    >
      <Bell
        size="var(--icon-control)"
        aria-hidden="true"
      />
      <span
        v-if="notifications.unreadCount > 0"
        class="ws-shell-controls__badge"
        aria-hidden="true"
      >
        {{ Math.min(notifications.unreadCount, 99) }}
      </span>
    </AppIconButton>

    <AppIconButton
      v-if="showWorkspaceLinks"
      :to="{ name: 'workspace-modules' }"
      class="ws-shell-controls__icon-link ws-shell-controls__desktop-only"
      :label="t('workspace.moduleDirectory')"
      size="s"
      data-testid="shell-modules-link"
    >
      <LayoutGrid
        size="var(--icon-control)"
        aria-hidden="true"
      />
    </AppIconButton>

    <AppIconButton
      v-if="showWorkspaceLinks"
      :to="{ name: 'workspace' }"
      class="ws-shell-controls__icon-link ws-shell-controls__desktop-only"
      :label="t('nav.workspace')"
      size="s"
      data-testid="shell-workspace-link"
    >
      <Layers
        size="var(--icon-control)"
        aria-hidden="true"
      />
    </AppIconButton>

    <AppIconButton
      v-if="showWorkspaceLinks"
      :to="{ name: 'trash' }"
      class="ws-shell-controls__icon-link ws-shell-controls__desktop-only"
      :label="t('nav.trash')"
      size="s"
      data-testid="shell-trash-link"
    >
      <Trash2
        size="var(--icon-control)"
        aria-hidden="true"
      />
    </AppIconButton>
  </div>
</template>

<style scoped>
.ws-shell-controls {
  display: inline-flex;
  align-items: center;
  gap: var(--space-4);
  min-width: 0;
  flex: 0 0 auto;
}

.ws-shell-controls__icon-btn {
  position: relative;
}

.ws-shell-controls__badge {
  position: absolute;
  top: var(--space-2);
  right: var(--space-2);
  min-width: var(--icon-s);
  height: var(--icon-s);
  padding: 0 var(--space-4);
  border-radius: var(--radius-badge-pill);
  background: var(--accent);
  color: var(--on-accent);
  font-size: var(--type-body-ultra-small-size);
  line-height: var(--type-body-ultra-small-line);
  font-weight: var(--type-body-ultra-small-weight);
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

.ws-shell-controls__desktop-only {
  display: none;
}

@media (min-width: 768px) {
  .ws-shell-controls__desktop-only {
    display: inline-flex;
  }
}

@media (max-width: 1279px) {
  .ws-shell-controls--compact .ws-shell-controls__operations-btn {
    display: none;
  }
}

@media (max-width: 599px) {
  .ws-shell-controls--compact .ws-shell-controls__icon-link {
    display: none;
  }
}

@media (max-width: 359px) {
  .ws-shell-controls--compact .ws-shell-controls__back {
    display: none;
  }
}
</style>
