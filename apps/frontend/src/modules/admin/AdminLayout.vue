<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, watch } from 'vue';
import { RouterView, useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { useAdminOperation } from './useAdminOperation';
import { setAccountInterfacePolicy } from '@/app/appearance';
import { useCoreAccountSettings } from '@/core/admin/accountSettingsStore';
import { usePresenceHeartbeat } from '@/core/admin/usePresenceHeartbeat';
import { breadcrumbs } from '@/shared/navigation/breadcrumbs';
import { cachedAdminGet } from './adminCache';
import AdminSidebar from './AdminSidebar.vue';
import AppWorkspaceShell from '@/app/layouts/AppWorkspaceShell.vue';
import AppShellPreferences from '@/app/layouts/AppShellPreferences.vue';
import AppBreadcrumbs from '@/shared/ui/navigation/AppBreadcrumbs.vue';
import WorkspaceShellControls from '@/modules/workspace/WorkspaceShellControls.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { LayoutGrid, LogOut, ShieldCheck } from '@/shared/ui/icons';
import type { MenuGroup, MenuLink } from '@/app/layouts/appNavigationLinks';

import {
  createAdminSections,
  filterAdminSections,
  normalizeAdminRouteName,
} from './adminNavigation';
import { useAdminSidebar } from './useAdminSidebar';

const auth = useAdminAuthStore();
usePresenceHeartbeat();
const accountSettings = useCoreAccountSettings();
watch(
  () => accountSettings.value,
  (value) => setAccountInterfacePolicy(value?.settings.interface ?? null),
  { immediate: true, flush: 'sync' },
);
onMounted(() => {
  void accountSettings.load().catch(() => undefined);
});
onBeforeUnmount(() => setAccountInterfacePolicy(null));
const prefetchGuard = useAdminOperation();
const route = useRoute();
const router = useRouter();
const { t } = useI18n();
const { collapsed, resizing, sidebarWidth, sidebarStyle, toggleSidebar, startResize, resizeBy } =
  useAdminSidebar();

const sections = computed(() => createAdminSections((key) => t(key)));
const visibleSections = computed(() =>
  filterAdminSections(sections.value, (permission) => auth.can(permission)),
);
const mobileDestinations = [
  'admin-dashboard',
  'admin-organizations',
  'admin-accounts',
  'admin-modules',
  'admin-settings',
];
const menuLinks = (items: { name: string; icon: MenuLink['icon']; label: string }[]): MenuLink[] =>
  items.map((item) => ({ routeName: item.name, icon: item.icon, label: item.label }));
const navigation = computed(() =>
  menuLinks(
    mobileDestinations.flatMap((name) =>
      visibleSections.value
        .flatMap((section) => section.items)
        .filter((item) => item.name === name),
    ),
  ),
);
const groups = computed<MenuGroup[]>(() => [
  ...visibleSections.value
    .map((section) => ({
      key: section.key,
      title: section.title,
      links: menuLinks(section.items.filter((item) => !mobileDestinations.includes(item.name))),
    }))
    .filter((group) => group.links.length),
  {
    key: 'site',
    title: t('nav.main'),
    links: [{ routeName: 'catalog', label: t('admin.customerSite'), icon: LayoutGrid }],
  },
]);
const activeRoute = computed(() => normalizeAdminRouteName(route.name));
const currentLabel = computed(
  () =>
    sections.value
      .flatMap((section) => section.items)
      .find((item) => item.name === activeRoute.value)?.label ?? t('admin.title'),
);
const headerCrumbs = computed(() =>
  breadcrumbs(route.name, route.params, (key) => t(key), currentLabel.value),
);
const identityTitle = computed(() => auth.identity?.account.id);
const identityText = computed(
  () => auth.displayName || auth.identity?.roles.join(' · ') || t('admin.operator'),
);

async function logout(): Promise<void> {
  await auth.logout();
  await router.replace({ name: 'admin-login' });
}

watch(
  () => auth.isAuthenticated,
  (authenticated) => {
    if (!authenticated && route.name !== 'admin-login') {
      void router.replace({ name: 'admin-login', query: { redirect: route.fullPath } });
    }
  },
);

onMounted(() => {
  const guard = prefetchGuard.begin();
  const paths: Array<[string, string]> = [
    ['core.organizations.read', '/core/organizations'],
    ['core.persons.read', '/core/persons?limit=25&offset=0'],
    ['core.persons.read', '/core/persons?limit=100&offset=0'],
    ['core.accounts.read', '/core/accounts?limit=25&offset=0'],
    ['core.rbac.read', '/core/roles?limit=25&offset=0'],
    ['core.rbac.read', '/core/permissions?limit=25&offset=0'],
    ['core.modules.read', '/core/modules'],
    ['core.settings.read', '/core/settings/system?limit=25&offset=0'],
    ['core.settings.read', '/core/feature-flags'],
    ['core.privacy.requests.read', '/core/privacy/requests?limit=25&offset=0'],
    ['core.privacy.legal_holds.read', '/core/privacy/legal-holds'],
    ['core.superadmin', '/core/audit-events?limit=25&offset=0'],
  ];
  void (async () => {
    for (const [permission, requestPath] of paths) {
      if (!prefetchGuard.current(guard)) return;
      if (!auth.can(permission)) continue;
      try {
        await cachedAdminGet(requestPath);
      } catch {
        // Per-resource errors stay visible on the page that uses the resource.
      }
    }
  })();
});
</script>

<template>
  <AppWorkspaceShell
    class="admin"
    main-id="admin-main"
    :desktop-min="961"
    :items="navigation"
    :active-route="activeRoute"
    :groups="groups"
    :sidebar-width="sidebarStyle['--admin-sidebar-width']"
    :sidebar-resizing="resizing"
    wrap-actions
  >
    <template #sidebar>
      <AdminSidebar
        :collapsed="collapsed"
        :resizing="resizing"
        :sidebar-width="sidebarWidth"
        :active-route="activeRoute"
        :sections="visibleSections"
        @toggle="toggleSidebar"
        @resize-start="startResize"
        @resize-by="resizeBy"
      />
    </template>
    <template #brand>
      <span class="admin__mobile-brand">
        <ShieldCheck
          :size="20"
          aria-hidden="true"
        />
        {{ $t('admin.title') }}
      </span>
    </template>
    <template #header-context><AppBreadcrumbs :items="headerCrumbs" /></template>
    <template #header-actions="{ desktop }">
      <WorkspaceShellControls
        show-search-link
        show-notifications
        show-back
        compact
      />
      <template v-if="desktop">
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
          @click="logout"
        >
          <LogOut
            :size="20"
            aria-hidden="true"
          />
        </AppIconButton>
      </template>
    </template>
    <template #menu-footer="{ close }">
      <AppButton
        block
        variant="secondary"
        leading-icon="logout"
        @click="
          close();
          logout();
        "
      >
        {{ $t('nav.logout') }}
      </AppButton>
    </template>
    <RouterView
      v-if="auth.isAuthenticated"
      :key="coreAdminSessionEpoch"
    />
  </AppWorkspaceShell>
</template>

<style scoped>
.admin {
  --admin-topbar-height: 68px;
  --admin-sidebar-gap: var(--space-20);
}
.admin__mobile-brand {
  display: inline-flex;
  align-items: center;
  gap: var(--space-8);
  color: var(--text-1);
}
.admin__identity {
  max-width: 240px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
  color: var(--text-2);
}
</style>
