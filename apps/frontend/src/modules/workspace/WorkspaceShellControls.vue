<script setup lang="ts">
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { computed, getCurrentInstance, ref } from 'vue';
import type { Router } from 'vue-router';
import { Bell, ChevronLeft, Clock, Command, Layers, Search, Trash2 } from '@/shared/ui/icons';
import { i18n } from '@/shared/i18n';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { useNotifications } from '@/modules/notifications/useNotifications';
import { useOperationsCenter } from './useOperationsCenter';

const props = withDefaults(
  defineProps<{
    showSearchInput?: boolean;
    showSearchLink?: boolean;
    showNotifications?: boolean;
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
      <Search
        :size="15"
        class="ws-shell-controls__search-icon"
        aria-hidden="true"
      />
      <input
        v-model="quickQuery"
        type="search"
        class="ws-shell-controls__search-input"
        :placeholder="t('workspace.searchPlaceholder')"
        :aria-label="t('nav.search')"
        data-testid="shell-search-input"
      />
    </form>

    <RouterLink
      v-tooltip="true"
      v-if="showSearchLink"
      :to="{ name: 'search' }"
      class="ws-shell-controls__icon-link ws-shell-controls__search-link"
      :aria-label="t('nav.search')"
      data-testid="shell-search-link"
    >
      <Search
        :size="18"
        aria-hidden="true"
      />
    </RouterLink>

    <button
      v-if="showCommandPalette"
      v-tooltip="`${t('nav.commandPalette')} (${t('workspace.shortcutHint')})`"
      type="button"
      class="ws-shell-controls__palette-btn"
      aria-keyshortcuts="Control+K Meta+K"
      data-testid="command-palette-trigger"
      @click="operations.commandPaletteOpen = true"
    >
      <Command
        :size="16"
        aria-hidden="true"
      />
      <span class="visually-hidden">{{ t('nav.commandPalette') }}</span>
      <span class="ws-shell-controls__kbd">{{ t('workspace.shortcutHint') }}</span>
    </button>

    <button
      v-if="showOperations"
      v-tooltip="true"
      type="button"
      class="ws-shell-controls__icon-btn ws-shell-controls__operations-btn"
      :aria-label="`${t('nav.operations')}: ${operations.activeBadgeCount}`"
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
      >
        {{ Math.min(operations.activeBadgeCount, 99) }}
      </span>
    </button>

    <button
      v-tooltip="true"
      v-if="showNotifications && notifications.scope"
      type="button"
      aria-haspopup="dialog"
      @click="notifications.panelOpen = true"
      class="ws-shell-controls__icon-btn"
      :aria-label="`${t('nav.notifications')}: ${notifications.unreadCount}`"
      data-testid="shell-notifications-link"
    >
      <Bell
        :size="18"
        aria-hidden="true"
      />
      <span
        v-if="notifications.unreadCount > 0"
        class="ws-shell-controls__badge"
      >
        {{ Math.min(notifications.unreadCount, 99) }}
      </span>
    </button>

    <RouterLink
      v-tooltip="true"
      v-if="showWorkspaceLinks"
      :to="{ name: 'workspace' }"
      class="ws-shell-controls__icon-link ws-shell-controls__desktop-only"
      :aria-label="t('nav.workspace')"
      data-testid="shell-workspace-link"
    >
      <Layers
        :size="18"
        aria-hidden="true"
      />
    </RouterLink>

    <RouterLink
      v-tooltip="true"
      v-if="showWorkspaceLinks"
      :to="{ name: 'trash' }"
      class="ws-shell-controls__icon-link ws-shell-controls__desktop-only"
      :aria-label="t('nav.trash')"
      data-testid="shell-trash-link"
    >
      <Trash2
        :size="18"
        aria-hidden="true"
      />
    </RouterLink>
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
  align-items: center;
  gap: var(--space-6);
  padding: 0 var(--space-10);
  min-height: 36px;
  width: 210px;
  border-radius: var(--radius-control-m);
  border: 1px solid var(--border);
  background: var(--surface-2);
  transition: var(--theme-transition);
}

.ws-shell-controls__search:focus-within {
  border-color: var(--focus-border);
  background: var(--surface);
}

.ws-shell-controls__search-icon {
  color: var(--text-2);
  flex: 0 0 auto;
}

.ws-shell-controls__search-input {
  width: 100%;
  min-width: 0;
  border: none;
  background: transparent;
  color: var(--text-1);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

@media (min-width: 1024px) {
  .ws-shell-controls__search {
    display: inline-flex;
  }
}

.ws-shell-controls__icon-link,
.ws-shell-controls__icon-btn {
  position: relative;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  border-radius: var(--radius-control-m);
  color: var(--text-2);
  background: transparent;
  border: 1px solid transparent;
  cursor: pointer;
  flex: 0 0 auto;
  transition: var(--theme-transition);
}

.ws-shell-controls__icon-link:hover,
.ws-shell-controls__icon-btn:hover {
  color: var(--text-1);
  background: var(--surface-hover);
  border-color: var(--border);
}

.ws-shell-controls__icon-link:focus-visible,
.ws-shell-controls__icon-btn:focus-visible,
.ws-shell-controls__palette-btn:focus-visible {
  outline: 2px solid var(--focus-border);
  outline-offset: 2px;
}

.ws-shell-controls__palette-btn {
  display: inline-flex;
  align-items: center;
  gap: var(--space-6);
  min-height: 36px;
  padding: 0 var(--space-8);
  border-radius: var(--radius-control-m);
  border: 1px solid var(--border);
  background: var(--surface-2);
  color: var(--text-2);
  cursor: pointer;
  flex: 0 0 auto;
  transition: var(--theme-transition);
}

.ws-shell-controls__palette-btn:hover {
  color: var(--text-1);
  background: var(--surface-hover);
  border-color: var(--accent);
}

.ws-shell-controls__kbd {
  display: none;
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
}

@media (min-width: 1024px) {
  .ws-shell-controls__kbd {
    display: inline;
  }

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
