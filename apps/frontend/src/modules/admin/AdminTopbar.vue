<script setup lang="ts">
import { computed } from 'vue';
import AppBreadcrumbs from '@/shared/ui/navigation/AppBreadcrumbs.vue';
import WorkspaceShellControls from '@/modules/workspace/WorkspaceShellControls.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { LogOut, Moon, Sun } from '@/shared/ui/icons';
import type { Breadcrumb } from '@/shared/navigation/breadcrumbs';

const props = defineProps<{
  menuOpen: boolean;
  isDark: boolean;
  localeLabel: string;
  identityTitle?: string;
  identityText: string;
  crumbs: Breadcrumb[];
  currentLabel: string;
}>();

const emit = defineEmits<{
  'menu-open': [];
  'toggle-theme': [];
  'toggle-locale': [];
  logout: [];
}>();

const heading = computed(() => props.crumbs.at(-1)?.label || props.currentLabel);

function onMenuOpen(): void {
  emit('menu-open');
}

function onToggleTheme(): void {
  emit('toggle-theme');
}

function onToggleLocale(): void {
  emit('toggle-locale');
}

function onLogout(): void {
  emit('logout');
}
</script>

<template>
  <header class="admin__topbar">
    <div class="admin__topbar-start">
      <AppIconButton
        class="admin__menu-button"
        :label="$t('nav.menu')"
        aria-haspopup="dialog"
        :aria-controls="menuOpen ? 'admin-navigation-drawer' : undefined"
        :aria-expanded="menuOpen"
        @click="onMenuOpen"
      >
        <span
          class="admin__hamburger"
          aria-hidden="true"
        >
          <span />
          <span />
          <span />
        </span>
      </AppIconButton>
      <h1 class="visually-hidden">{{ heading }}</h1>
      <AppBreadcrumbs
        class="admin__breadcrumbs"
        :items="crumbs"
      />
    </div>
    <div class="admin__topbar-actions">
      <WorkspaceShellControls
        :show-search-link="true"
        :show-notifications="true"
        :show-back="true"
        compact
      />
      <span
        class="admin__identity"
        :title="identityTitle"
      >
        {{ identityText }}
      </span>
      <AppIconButton
        :label="isDark ? $t('theme.light') : $t('theme.dark')"
        @click="onToggleTheme"
      >
        <Sun
          v-if="isDark"
          :size="20"
          aria-hidden="true"
        />
        <Moon
          v-else
          :size="20"
          aria-hidden="true"
        />
      </AppIconButton>
      <AppIconButton
        :label="`${localeLabel}: ${$t('theme.locale')}`"
        @click="onToggleLocale"
      >
        <span class="admin__locale">{{ localeLabel }}</span>
      </AppIconButton>
      <AppIconButton
        :label="$t('nav.logout')"
        data-testid="logout"
        @click="onLogout"
      >
        <LogOut
          :size="20"
          aria-hidden="true"
        />
      </AppIconButton>
    </div>
  </header>
</template>

<style scoped>
.admin__topbar {
  position: sticky;
  top: 0;
  z-index: 10;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-12);
  min-height: 68px;
  padding: calc(var(--space-8) + env(safe-area-inset-top)) var(--space-20) var(--space-8);
  border-bottom: 1px solid var(--border);
  background: var(--bg);
}
.admin__topbar-start {
  display: flex;
  align-items: center;
  gap: var(--space-12);
  min-width: 0;
  flex: 1;
}
.admin__breadcrumbs {
  flex: 1;
  width: auto;
}
.admin__topbar-actions {
  flex: none;
  display: flex;
  align-items: center;
  gap: var(--space-6);
}
.admin__identity {
  max-width: 240px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  color: var(--text-2);
}
.admin__locale {
  font-size: var(--type-body-small-emphasis-size);
  letter-spacing: var(--type-body-small-emphasis-tracking);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
}
.admin__menu-button {
  flex: none;
  display: inline-flex;
}
.admin__hamburger {
  display: inline-flex;
  flex-direction: column;
  gap: var(--space-4);
  width: 18px;
}
.admin__hamburger span {
  display: block;
  height: 2px;
  border-radius: 2px;
  background: currentColor;
}
@media (max-width: 960px) {
  .admin__identity {
    display: none;
  }
}
@media (max-width: 600px) {
  .admin__topbar {
    gap: var(--space-8);
    padding-inline: var(--space-10);
  }
  .admin__topbar-start,
  .admin__topbar-actions {
    gap: var(--space-4);
  }
}
@media (min-width: 961px) {
  .admin__menu-button {
    display: none;
  }
}
</style>
