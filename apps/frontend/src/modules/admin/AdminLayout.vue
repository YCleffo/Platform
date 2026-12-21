<script setup lang="ts">
import { computed, onMounted, provide, shallowRef, type Ref } from 'vue';
import { RouterView, useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { useAdminOperation } from './useAdminOperation';
import { breadcrumbs } from '@/shared/navigation/breadcrumbs';
import { cachedAdminGet } from './adminCache';
import AppWorkspaceSection from '@/app/layouts/AppWorkspaceSection.vue';
import type { WorkspaceSidebar } from '@/app/layouts/AppWorkspaceSidebar.vue';
import { useWorkspaceAccess, workspaceDestinations } from '@/modules/workspace/workspaceNavigation';
import {
  canOpenWorkspacePage,
  workspaceNotificationAccess,
} from '@/modules/workspace/workspaceAccess';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { resolveErrorMessage, resolvePageErrorKind } from '@/shared/errors/humanize';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import type { MenuGroup, MenuLink } from '@/app/layouts/appNavigationLinks';
import { activeNavigationRoute } from '@/shared/navigation/activeRoute';
import { resourceHeaderTotal } from './workbench/resourceHeader';
import { organizationResource } from './workbench/catalog';

import {
  createAdminSections,
  filterAdminSections,
  normalizeAdminRouteName,
} from './adminNavigation';

const auth = useAdminAuthStore();
const prefetchGuard = useAdminOperation();
const route = useRoute();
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
const access = useWorkspaceAccess();
const operations = useOperationsCenter();
const pendingContext = computed(() => route.meta.workspaceTool && !operations.contextLoaded);
const notificationsUnavailable = computed(
  () =>
    route.name === 'universal-notifications' &&
    workspaceNotificationAccess(access.value) === 'unavailable',
);
const toolBlocked = computed(
  () =>
    pendingContext.value ||
    ((route.meta.workspaceTool || route.name === 'admin-dashboard') &&
      !canOpenWorkspacePage(String(route.name), access.value)),
);
async function retryContext() {
  await operations.ensureOrganization(true).catch(() => undefined);
}
const groups = computed<MenuGroup[]>(() => {
  if (
    !String(route.name).startsWith('admin-') ||
    activeRoute.value === 'admin-profile' ||
    activeRoute.value === 'admin-security' ||
    route.meta.interfaceSettings
  )
    return [];
  return visibleSections.value.map((section) => ({
    key: section.key,
    title: section.title,
    links: section.items.map((item): MenuLink => ({
      routeName: item.name,
      icon: item.icon,
      label: item.label,
    })),
  }));
});
const sidebar = computed<WorkspaceSidebar>(() => ({
  id: 'admin',
  label: t('admin.navigation'),
  home: { name: 'workspace' },
  groups: groups.value,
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
  if (activeRoute.value === 'admin-profile') return t('coreProfile.title');
  if (activeRoute.value === 'admin-security') return t('admin.security');
  const workspaceLink = workspaceDestinations.find((link) => link.routeName === activeRoute.value);
  if (workspaceLink) return t(workspaceLink.labelKey);
  if (route.name === 'admin-superadmin') return t('platformAdmin.title');
  return (
    breadcrumbs(route.name, route.params, (key) => t(key), currentLabel.value).at(-1)?.label ??
    currentLabel.value
  );
});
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
  <AppWorkspaceSection
    main-id="admin-main"
    :items="[]"
    :active-route="activeRoute"
    :groups="groups"
    :sidebar="sidebar"
    :defer-sidebar-preference="
      route.meta.adminResource === organizationResource.key &&
      auth.can(organizationResource.permission)
    "
    :page-label="pageLabel"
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
    <AppPage
      v-if="auth.isAuthenticated && toolBlocked"
      :loading="pendingContext && !operations.contextError"
      :error-kind="
        pendingContext
          ? resolvePageErrorKind(operations.contextError)
          : notificationsUnavailable
            ? undefined
            : 'access-denied'
      "
      :error="
        pendingContext && operations.contextError
          ? resolveErrorMessage(operations.contextError)
          : notificationsUnavailable
            ? t('workspace.notificationServiceUnavailable')
            : null
      "
      @retry="retryContext"
    >
      <template #header>
        <AppPageHeader :title="pageLabel" />
      </template>
    </AppPage>
    <RouterView
      v-else-if="auth.isAuthenticated"
      :key="coreAdminSessionEpoch"
    />
  </AppWorkspaceSection>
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
