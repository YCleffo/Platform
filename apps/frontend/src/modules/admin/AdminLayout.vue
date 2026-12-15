<script setup lang="ts">
import { computed, onMounted, provide, shallowRef, watch, type Ref } from 'vue';
import { RouterView, useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { useAdminOperation } from './useAdminOperation';
import { usePresenceHeartbeat } from '@/core/admin/usePresenceHeartbeat';
import { breadcrumbs } from '@/shared/navigation/breadcrumbs';
import { cachedAdminGet } from './adminCache';
import AppWorkspaceShell from '@/app/layouts/AppWorkspaceShell.vue';
import type { WorkspaceSidebar } from '@/app/layouts/AppWorkspaceSidebar.vue';
import {
  isWorkspaceDestination,
  workspaceChatDestination,
  workspaceDestinations,
} from '@/modules/workspace/workspaceNavigation';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import WorkspaceShellControls from '@/modules/workspace/WorkspaceShellControls.vue';
import { ExternalLink, FolderOpen, Monitor } from '@/shared/ui/icons';
import type { MenuGroup, MenuLink } from '@/app/layouts/appNavigationLinks';
import { activeNavigationRoute } from '@/shared/navigation/activeRoute';
import { resourceHeaderTotal } from './workbench/resourceHeader';
import { organizationResource } from './workbench/catalog';

import {
  adminInterfaceRoute,
  createAdminSections,
  filterAdminSections,
  normalizeAdminRouteName,
} from './adminNavigation';

const auth = useAdminAuthStore();
const operations = useOperationsCenter();
usePresenceHeartbeat();
const prefetchGuard = useAdminOperation();
const route = useRoute();
const router = useRouter();
const { t, n } = useI18n();
const resourceTotal = shallowRef<{ key: string; source: Readonly<Ref<number | null>> } | null>(
  null,
);
provide(resourceHeaderTotal, (key, source) => {
  const registration = { key, source };
  resourceTotal.value = registration;
  return () => {
    if (resourceTotal.value === registration) resourceTotal.value = null;
  };
});
const currentResourceTotal = computed(() => {
  const resource = resourceTotal.value;
  if (!resource) return null;
  const matches =
    route.meta.adminResource === resource.key ||
    (route.name === 'admin-rbac' && ['roles', 'permissions'].includes(resource.key));
  return matches ? resource.source.value : null;
});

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
const workspaceLinks = computed<MenuLink[]>(() => {
  const destinations = workspaceDestinations
    .filter(
      ({ routeName }) =>
        routeName !== 'universal-notifications' ||
        (auth.can('notifications.use') && operations.availableModules.includes('notifications')),
    )
    .map(({ routeName, menuLabelKey, labelKey, icon }) => ({
      routeName,
      label: t(menuLabelKey ?? labelKey),
      icon,
    }));
  if (auth.can('chat.use') && operations.availableModules.includes('chat')) {
    const { routeName, labelKey, icon } = workspaceChatDestination;
    destinations.push({ routeName, label: t(labelKey), icon });
  }
  return destinations;
});
const workspaceGroups = computed<MenuGroup[]>(() => [
  ...visibleSections.value.map((section) => ({
    key: section.key,
    title: section.title,
    links: menuLinks(section.items),
  })),
  {
    key: 'site',
    title: t('nav.main'),
    links: [
      ...workspaceLinks.value,
      { routeName: 'drive', label: t('nav.drive'), icon: FolderOpen },
      { routeName: 'catalog', label: t('admin.customerSite'), icon: ExternalLink },
    ],
  },
]);
const hasWorkspaceTabs = computed(() => isWorkspaceDestination(route.name));
const groups = computed(() =>
  workspaceGroups.value
    .map((group) => ({
      ...group,
      links: group.links.filter(
        (link) =>
          !mobileDestinations.includes(link.routeName) &&
          !(hasWorkspaceTabs.value && isWorkspaceDestination(link.routeName)),
      ),
    }))
    .filter((group) => group.links.length),
);
const sidebar = computed<WorkspaceSidebar>(() => ({
  id: 'admin',
  label: t('admin.navigation'),
  home: { name: 'admin-dashboard' },
  groups: workspaceGroups.value.map((group) =>
    group.key === 'operations'
      ? {
          ...group,
          links: [
            ...group.links,
            { routeName: adminInterfaceRoute, label: t('nav.interfaceSettings'), icon: Monitor },
          ],
        }
      : group,
  ),
}));
const activeRoute = computed(() => normalizeAdminRouteName(activeNavigationRoute(route)));
const currentLabel = computed(
  () =>
    sections.value
      .flatMap((section) => section.items)
      .find((item) => item.name === activeRoute.value)?.label ?? t('admin.title'),
);
const pageLabel = computed(() => {
  if (route.meta.interfaceSettings) return t('nav.interfaceSettings');
  if (route.name === 'admin-dashboard') return t('admin.dashboardTitle');
  if (route.name === 'admin-superadmin') return t('platformAdmin.title');
  if (activeRoute.value === 'admin-security' || activeRoute.value === 'admin-profile')
    return currentLabel.value;
  return (
    breadcrumbs(route.name, route.params, (key) => t(key), currentLabel.value).at(-1)?.label ??
    currentLabel.value
  );
});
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
  if (!String(route.name).startsWith('admin-')) return;
  const guard = prefetchGuard.begin();
  const paths: Array<[string, string]> = [
    ['core.modules.read', '/core/modules'],
    ['core.settings.read', '/core/settings/system?limit=25&offset=0'],
    ['core.settings.read', '/core/feature-flags'],
    ['core.privacy.requests.read', '/core/privacy/requests?limit=25&offset=0'],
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
    :items="navigation"
    :navigation-groups="workspaceGroups"
    :session-action="{ kind: 'signOut' }"
    show-core-profile
    @sign-out="logout"
    :active-route="activeRoute"
    :groups="groups"
    :sidebar="sidebar"
    :defer-sidebar-preference="
      route.meta.adminResource === organizationResource.key &&
      auth.can(organizationResource.permission)
    "
    :page-label="pageLabel"
    compact-content
    wrap-actions
  >
    <template
      v-if="currentResourceTotal !== null"
      #header-meta="{ desktop }"
    >
      <i18n-t
        v-if="desktop"
        keypath="admin.recordsTotal"
        scope="global"
        tag="span"
        class="admin__record-total"
        role="status"
        data-testid="resource-total"
      >
        <template #total>
          <span class="admin__record-number">{{ n(currentResourceTotal) }}</span>
        </template>
      </i18n-t>
    </template>
    <template #header-actions="{ desktop }">
      <WorkspaceShellControls
        :show-notifications="!hasWorkspaceTabs"
        :show-back="desktop"
        compact
      />
    </template>
    <RouterView
      v-if="auth.isAuthenticated"
      :key="coreAdminSessionEpoch"
    />
  </AppWorkspaceShell>
</template>

<style scoped>
.admin__record-total {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-variant-numeric: tabular-nums;
  overflow-wrap: anywhere;
}

.admin__record-number {
  display: inline-block;
  min-inline-size: 4ch;
}
</style>
