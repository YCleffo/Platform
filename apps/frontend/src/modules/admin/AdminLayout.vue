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
import AppSkipLink from '@/shared/ui/navigation/AppSkipLink.vue';
import { breadcrumbs } from '@/shared/navigation/breadcrumbs';
import { cachedAdminGet } from './adminCache';
import AdminSidebar from './AdminSidebar.vue';
import AdminTopbar from './AdminTopbar.vue';
import AdminNavigationDrawer from './AdminNavigationDrawer.vue';
import {
  createAdminSections,
  filterAdminSections,
  normalizeAdminRouteName,
} from './adminNavigation';
import { useAdminSidebar } from './useAdminSidebar';
import { useAdminDrawer } from './useAdminDrawer';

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
const { menuOpen, openMenu, closeMenu, setDrawerElement } = useAdminDrawer();

const sections = computed(() => createAdminSections((key) => t(key)));
const visibleSections = computed(() =>
  filterAdminSections(sections.value, (permission) => auth.can(permission)),
);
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
  <div
    class="admin"
    :class="{ 'admin--collapsed': collapsed, 'admin--resizing': resizing }"
    :style="sidebarStyle"
  >
    <AppSkipLink target="admin-main" />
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

    <div class="admin__body">
      <AdminTopbar
        :menu-open="menuOpen"
        :identity-title="identityTitle"
        :identity-text="identityText"
        :crumbs="headerCrumbs"
        @menu-open="openMenu"
        @logout="logout"
      />

      <main
        id="admin-main"
        class="admin__main"
        tabindex="-1"
        data-route-focus
      >
        <RouterView
          v-if="auth.isAuthenticated"
          :key="coreAdminSessionEpoch"
        />
      </main>
    </div>

    <Transition name="admin-drawer">
      <AdminNavigationDrawer
        v-if="menuOpen"
        :open="menuOpen"
        :active-route="activeRoute"
        :sections="visibleSections"
        :register-root="setDrawerElement"
        @close="closeMenu"
      />
    </Transition>
  </div>
</template>

<style scoped>
.admin {
  --admin-sidebar-width: 260px;
  --admin-topbar-height: 68px;
  --admin-sidebar-gap: var(--space-20);
  display: grid;
  grid-template-columns: var(--admin-sidebar-width) minmax(0, 1fr);
  min-height: 100dvh;
  background: var(--bg);
  color: var(--text-1);
  transition:
    grid-template-columns var(--motion-control-duration) var(--motion-ease),
    var(--theme-transition);
}
.admin--collapsed {
  --admin-sidebar-width: var(--admin-topbar-height);
  --admin-sidebar-gap: var(--space-4);
}
.admin--resizing {
  transition: none;
}
.admin__body {
  display: flex;
  flex-direction: column;
  min-width: 0;
}
.admin__main {
  min-width: 0;
  width: 100%;
  max-width: 1440px;
  margin: 0 auto;
  padding: var(--space-20);
}

.admin__main:focus {
  outline: none;
}

@media (max-width: 960px) {
  .admin {
    grid-template-columns: minmax(0, 1fr);
  }
  .admin__main {
    padding: var(--space-16);
  }
}
@media (prefers-reduced-motion: reduce) {
  .admin {
    transition: none;
  }
}
</style>
