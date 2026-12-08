<script setup lang="ts">
import AppBreadcrumbs from '@/shared/ui/navigation/AppBreadcrumbs.vue';
import AppHeader from '@/shared/ui/navigation/AppHeader.vue';
import AppShellPreferences from '@/app/layouts/AppShellPreferences.vue';
import WorkspaceShellControls from '@/modules/workspace/WorkspaceShellControls.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { LogOut } from '@/shared/ui/icons';
import type { Breadcrumb } from '@/shared/navigation/breadcrumbs';

defineProps<{
  menuOpen: boolean;
  identityTitle?: string;
  identityText: string;
  crumbs: Breadcrumb[];
}>();

const emit = defineEmits<{
  'menu-open': [];
  logout: [];
}>();

function onMenuOpen(): void {
  emit('menu-open');
}

function onLogout(): void {
  emit('logout');
}
</script>

<template>
  <AppHeader
    class="admin__topbar"
    wrap-actions
  >
    <template #leading>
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
    </template>
    <template #center>
      <AppBreadcrumbs
        class="admin__breadcrumbs"
        :items="crumbs"
      />
    </template>
    <template #actions>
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
        <AppShellPreferences />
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
    </template>
  </AppHeader>
</template>

<style scoped>
.admin__topbar-actions {
  display: flex;
  flex-wrap: wrap;
  min-width: 0;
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
@media (min-width: 961px) {
  .admin__menu-button {
    display: none;
  }
}
</style>
