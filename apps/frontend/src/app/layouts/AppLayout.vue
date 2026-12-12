<script setup lang="ts">
import { computed } from 'vue';
import { RouterView, useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Building2, Inbox, LayoutGrid, Settings } from '@/shared/ui/icons';
import { useAuthStore } from '@/core/auth/authStore';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import WorkspaceShellControls from '@/modules/workspace/WorkspaceShellControls.vue';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { activeNavigationRoute } from '@/shared/navigation/activeRoute';
import AppWorkspaceShell from './AppWorkspaceShell.vue';
import AppMobileMenuAccount from './AppMobileMenuAccount.vue';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useMobileMenuLinks, type MenuGroup, type MenuLink } from './appNavigationLinks';

const route = useRoute();
const router = useRouter();
const { t } = useI18n();
const auth = useAuthStore();
const toast = useToast();
const adminAuth = useAdminAuthStore();
const operations = useOperationsCenter();
const active = computed(() => activeNavigationRoute(route));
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
  if (auth.status === 'signing_out') return;
  if (!auth.isAuthenticated && adminAuth.isAuthenticated) {
    await adminAuth.logout();
    await router.push({ name: 'admin-login' });
    return;
  }
  try {
    await auth.logout();
    await router.push({ name: 'login' });
  } catch (error) {
    toast.show(resolveErrorMessage(error), 'error');
  }
}
</script>

<template>
  <AppWorkspaceShell
    :items="nav"
    :navigation-owner="auth.currentUser?.id"
    :active-route="active"
    :groups="groups"
    :session-action="
      auth.isAuthenticated || adminAuth.isAuthenticated
        ? { kind: 'signOut' }
        : { kind: 'signIn', to: { name: 'login' } }
    "
    :show-workspace-actions="adminAuth.isAuthenticated"
    :show-core-profile="!auth.isAuthenticated && route.meta.requiresAuth !== true"
    :profile-menu="
      auth.isAuthenticated
        ? {
            identity: auth.currentUser?.email,
            label: t('nav.cabinet'),
            items: [
              { id: 'cabinet', label: t('nav.cabinet'), icon: 'user', to: { name: 'cabinet' } },
              {
                id: 'security',
                label: t('nav.security'),
                icon: 'shield-check',
                to: { name: 'security' },
              },
              { id: 'privacy', label: t('privacy.title'), icon: 'eye', to: { name: 'privacy' } },
            ],
          }
        : undefined
    "
    @command="operations.commandPaletteOpen = true"
    @operations="operations.drawerOpen = true"
    @sign-out="logout"
  >
    <template #header-actions>
      <WorkspaceShellControls
        :show-notifications="adminAuth.isAuthenticated"
        :show-workspace-links="adminAuth.isAuthenticated"
        :show-operations="adminAuth.isAuthenticated"
        compact
      />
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
    <RouterView />
  </AppWorkspaceShell>
</template>
