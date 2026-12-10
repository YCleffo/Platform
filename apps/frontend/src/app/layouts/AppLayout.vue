<script setup lang="ts">
import { computed } from 'vue';
import { RouterView, useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Building2, Inbox, LayoutGrid, LogIn, LogOut, Settings } from '@/shared/ui/icons';
import { useAuthStore } from '@/core/auth/authStore';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import WorkspaceShellControls from '@/modules/workspace/WorkspaceShellControls.vue';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { isWorkspaceDestination } from '@/modules/workspace/workspaceNavigation';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { activeNavigationRoute } from '@/shared/navigation/activeRoute';
import AppWorkspaceShell from './AppWorkspaceShell.vue';
import AppMobileMenuAccount from './AppMobileMenuAccount.vue';
import AppShellPreferences from './AppShellPreferences.vue';
import { useMobileMenuLinks, type MenuGroup, type MenuLink } from './appNavigationLinks';

const route = useRoute();
const router = useRouter();
const { t } = useI18n();
const auth = useAuthStore();
const adminAuth = useAdminAuthStore();
const operations = useOperationsCenter();
const active = computed(() => activeNavigationRoute(route));
const hasWorkspaceNavigation = computed(() => isWorkspaceDestination(route.name));
const nav = computed<MenuLink[]>(() => [
  { label: t('nav.catalog'), icon: LayoutGrid, routeName: 'catalog' },
  { label: t('nav.cabinet'), icon: Building2, routeName: 'cabinet' },
  { label: t('nav.drive'), icon: Inbox, routeName: 'drive' },
  { label: t('nav.settings'), icon: Settings, routeName: 'settings' },
]);
const { accountId, detail, accountInitials, workspaceLinks, accountLinks, personalLinks } =
  useMobileMenuLinks();
const groups = computed<MenuGroup[]>(() =>
  [
    { key: 'workspace', title: t('nav.workspace'), links: workspaceLinks.value },
    { key: 'account', title: t('nav.account'), links: accountLinks.value },
    { key: 'personal', title: t('nav.personal'), links: personalLinks.value },
  ].filter((group) => group.links.length),
);

async function logout(): Promise<void> {
  if (!auth.isAuthenticated && adminAuth.isAuthenticated) {
    await adminAuth.logout();
    await router.push({ name: 'admin-login' });
    return;
  }
  try {
    await auth.logout();
  } finally {
    await router.push({ name: 'login' });
  }
}
</script>

<template>
  <AppWorkspaceShell
    :items="nav"
    :active-route="active"
    :groups="groups"
    :show-workspace-actions="adminAuth.isAuthenticated"
    @command="operations.commandPaletteOpen = true"
    @operations="operations.drawerOpen = true"
  >
    <template #header-actions="{ desktop }">
      <WorkspaceShellControls
        :show-notifications="adminAuth.isAuthenticated && !hasWorkspaceNavigation"
        :show-workspace-links="adminAuth.isAuthenticated && !hasWorkspaceNavigation"
        :show-operations="adminAuth.isAuthenticated"
        compact
      />
      <template v-if="desktop">
        <AppShellPreferences />
        <AppIconButton
          v-if="auth.isAuthenticated || adminAuth.isAuthenticated"
          :label="$t('nav.logout')"
          data-testid="logout"
          @click="logout"
        >
          <LogOut
            :size="20"
            aria-hidden="true"
          />
        </AppIconButton>
        <AppIconButton
          v-else
          :label="$t('nav.login')"
          :to="{ name: 'login' }"
        >
          <LogIn
            :size="20"
            aria-hidden="true"
          />
        </AppIconButton>
      </template>
    </template>
    <template #menu-account="{ close }">
      <AppMobileMenuAccount
        v-if="accountId !== null && detail !== null"
        :account-id="accountId"
        :name="detail.display_name"
        :initials="accountInitials"
        :role="detail.role"
        :status="detail.status"
        @select="close"
      />
    </template>
    <template #menu-footer="{ close }">
      <AppButton
        v-if="auth.isAuthenticated || adminAuth.isAuthenticated"
        variant="secondary"
        leading-icon="logout"
        block
        @click="
          close();
          logout();
        "
      >
        {{ $t('nav.logout') }}
      </AppButton>
      <AppButton
        v-else
        leading-icon="login"
        block
        @click="
          close();
          router.push({ name: 'login' });
        "
      >
        {{ $t('nav.login') }}
      </AppButton>
    </template>
    <RouterView />
  </AppWorkspaceShell>
</template>
