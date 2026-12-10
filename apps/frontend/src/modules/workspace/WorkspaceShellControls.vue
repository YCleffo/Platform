<script setup lang="ts">
import { computed, getCurrentInstance, ref } from 'vue';
import type { Router } from 'vue-router';
import { Bell, ChevronLeft, Clock, Layers, Search, Trash2 } from '@/shared/ui/icons';
import { i18n } from '@/shared/i18n';
import { shortcutAria, shortcutLabel } from '@/shared/navigation/shortcuts';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import { useNotifications } from '@/modules/notifications/useNotifications';
import { useOperationsCenter } from './useOperationsCenter';

const props = withDefaults(
  defineProps<{
    showSearchInput?: boolean;
    showSearchLink?: boolean;
    showNotifications?: boolean;
    notificationsVariant?: 'ghost' | 'secondary';
    showWorkspaceLinks?: boolean;
    showCommandPalette?: boolean;
    showOperations?: boolean;
    showBack?: boolean;
    compact?: boolean;
  }>(),
  {
    showSearchInput: false,
    showSearchLink: true,
    showNotifications: false,
    notificationsVariant: 'ghost',
    showWorkspaceLinks: false,
    showCommandPalette: true,
    showOperations: true,
    showBack: false,
    compact: false,
  },
);

const vm = getCurrentInstance();
const operations = useOperationsCenter();
const notifications = useNotifications();
const quickQuery = ref('');

function t(key: string): string {
  return String(i18n.global.t(key));
}

function getRouter(): Router | undefined {
  return vm?.appContext.config.globalProperties.$router as Router | undefined;
}

const canGoBack = computed(
  () => props.showBack && typeof window !== 'undefined' && window.history.length > 1,
);

function goBack(): void {
  const router = getRouter();
  if (router) {
    router.back();
  } else if (typeof window !== 'undefined') {
    window.history.back();
  }
}

function submitQuickSearch(): void {
  const q = quickQuery.value.trim();
  const router = getRouter();
  if (router) {
    void router.push(q ? { name: 'search', query: { q } } : { name: 'search' });
  }
  quickQuery.value = '';
}
</script>

<template>
  <div
    class="ws-shell-controls"
    :class="{
      'ws-shell-controls--compact': compact,
      'ws-shell-controls--has-search-input': showSearchInput,
    }"
    data-testid="workspace-shell-controls"
  >
    <AppIconButton
      v-if="canGoBack"
      class="ws-shell-controls__back"
      size="s"
      :label="t('nav.back')"
      data-testid="shell-back-btn"
      @click="goBack"
    >
      <ChevronLeft
        :size="18"
        aria-hidden="true"
      />
    </AppIconButton>

    <form
      v-if="showSearchInput"
      class="ws-shell-controls__search"
      role="search"
      @submit.prevent="submitQuickSearch"
    >
      <AppSearchField
        id="shell-search"
        v-model="quickQuery"
        :label="t('nav.search')"
        :placeholder="t('workspace.searchPlaceholder')"
        size="s"
        data-testid="shell-search-input"
      />
    </form>

    <AppIconButton
      v-if="showSearchLink"
      :to="{ name: 'search' }"
      class="ws-shell-controls__icon-link ws-shell-controls__search-link"
      :label="t('nav.search')"
      size="s"
      data-testid="shell-search-link"
    >
      <Search
        :size="18"
        aria-hidden="true"
      />
    </AppIconButton>

    <AppButton
      v-if="showCommandPalette"
      icon="command"
      variant="soft"
      size="s"
      class="ws-shell-controls__palette-btn"
      :label="`${t('nav.commandPalette')} (${shortcutLabel('spotlight')})`"
      :aria-keyshortcuts="shortcutAria('spotlight')"
      data-testid="command-palette-trigger"
      @click="operations.commandPaletteOpen = true"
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
        :size="18"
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
      v-if="showNotifications && notifications.scope"
      aria-haspopup="dialog"
      class="ws-shell-controls__icon-btn"
      :label="t('nav.notifications') + ': ' + notifications.unreadCount"
      :variant="notificationsVariant"
      round
      size="s"
      data-testid="shell-notifications-link"
      @click="notifications.panelOpen = true"
    >
      <Bell
        :size="18"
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
      :to="{ name: 'workspace' }"
      class="ws-shell-controls__icon-link ws-shell-controls__desktop-only"
      :label="t('nav.workspace')"
      size="s"
      data-testid="shell-workspace-link"
    >
      <Layers
        :size="18"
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
        :size="18"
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

.ws-shell-controls__search {
  display: none;
  width: 210px;
  min-width: 0;
}

@media (min-width: 1024px) {
  .ws-shell-controls__search {
    display: block;
  }
}

.ws-shell-controls__icon-btn {
  position: relative;
}

@media (min-width: 1024px) {
  .ws-shell-controls--has-search-input .ws-shell-controls__search-link {
    display: none;
  }
}

.ws-shell-controls__badge {
  position: absolute;
  top: 2px;
  right: 2px;
  min-width: 16px;
  height: 16px;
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
  .ws-shell-controls--compact .ws-shell-controls__palette-btn,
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
