<script setup lang="ts">
import AppWorkspaceShell from '@/app/layouts/AppWorkspaceShell.vue';
import type { MenuGroup, MenuLink } from '@/app/layouts/appNavigationLinks';
import type { WorkspaceSidebar } from '@/app/layouts/AppWorkspaceSidebar.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppMenu from '@/shared/ui/menus/AppMenu.vue';
import type { MenuItem } from '@/shared/ui/menus/types';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import { computed, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute, useRouter } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import {
  Calendar,
  AppIcon,
  Home,
  People,
  Message,
  LayoutGrid,
  Book,
  Layers,
  Trash2,
  LogOut,
  User,
} from '@/shared/ui/icons';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import { useEducationWorkspace } from './workspace';
import { useEducationI18n } from './i18n';
import EducationState from './EducationState.vue';
import { educationApi } from './api';
import { calendarWeek } from '@/shared/formatting/calendar';
import WorkspaceShellControls from '@/modules/workspace/WorkspaceShellControls.vue';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { teacherCourseLinks, teacherResourceLinks } from './secondaryNavigation';
import { educationContexts } from './contexts';
import './education.css';
const workspace = useEducationWorkspace();
const operations = useOperationsCenter();
watch(
  () => workspace.organizationId,
  (orgId) => {
    operations.setOrganizationId(orgId || null);
  },
  { immediate: true },
);
const auth = useAdminAuthStore();
const route = useRoute();
const router = useRouter();
const { t } = useEducationI18n();
const { t: translate } = useI18n();
const profileMenuId = `education-profile-${useId()}`;
const profileOpen = ref(false);
const profileAnchor = ref<HTMLElement | null>(null);
const navigation = [
  { path: '/today', key: 'today', icon: Home, routeName: 'education-today' },
  { path: '/calendar', key: 'calendar', icon: Calendar, routeName: 'education-calendar' },
  { path: '/people', key: 'people', icon: People, routeName: 'education-people' },
  { path: '/messages', key: 'messages', icon: Message, routeName: 'education-messages' },
  { path: '/more', key: 'more', icon: LayoutGrid, routeName: 'education-more' },
];
const currentOrganization = computed(() =>
  workspace.context?.organizations.find((item) => item.id === workspace.organizationId),
);
const workspaceOrganizations = computed(
  () => workspace.context?.organizations.filter((item) => item.teacher || item.student) ?? [],
);
const studentPortal = computed(
  () => route.path === '/student' || route.path.startsWith('/student/'),
);
watch(
  () => workspace.context,
  (context) => {
    if (
      !studentPortal.value &&
      context &&
      !context.organizations.some((item) => item.teacher || item.student) &&
      context.organizations.some((item) => item.parent)
    )
      void router.replace('/parent/home');
  },
);
const sectionLabel = computed(() => {
  if (route.name === 'education-profile') return translate('navigation.profile');
  if (route.name === 'education-devices') return t('education.computers');
  if (route.path.startsWith('/programs')) return t('education.programs');
  const resource = teacherResourceLinks.find((link) => link.route === route.name);
  return t(resource?.label ?? `education.${String(route.meta.educationTab ?? 'today')}`);
});
const mobileSection = computed(() =>
  route.meta.educationTab === 'homework' ? 'more' : route.meta.educationTab,
);
const bottomNavigation = computed(() =>
  navigation.map((item) => ({
    label: t(`education.${item.key}`),
    icon: item.icon,
    routeName: item.key,
    to: item.path,
    badge: item.key === 'messages' ? (workspace.header?.unreadCount ?? 0) : 0,
  })),
);
const desktopNavigation = computed(() => {
  const programs = route.path.startsWith('/programs');
  const primary = navigation.map((item) => ({
    route: item.routeName,
    label: `education.${item.key}`,
    icon: item.icon,
    active: route.meta.educationTab === item.key && !programs,
    prefetchPath: item.path,
  }));
  return [
    {
      ...teacherCourseLinks[0],
      icon: Book,
      active: route.meta.educationTab === 'homework',
      prefetchPath: '',
    },
    ...primary.slice(0, 3),
    { ...teacherCourseLinks[1], icon: Book, active: programs, prefetchPath: '/programs' },
    ...primary.slice(3),
  ];
});
const sidebar = computed<WorkspaceSidebar>(() => ({
  id: 'education',
  label: t('education.workspace'),
  home: { name: 'education-today' },
  activeRoute: desktopNavigation.value.find((item) => item.active)?.route,
  groups: [
    {
      key: 'main',
      title: t('education.workspace'),
      links: desktopNavigation.value.map((item) => ({
        routeName: item.route,
        icon: item.icon,
        label: t(item.label),
      })),
    },
  ],
}));
const profileItems = computed<MenuItem[]>(() => [
  { id: 'education-profile', label: translate('navigation.profile'), icon: User },
  { id: 'workspace', label: translate('nav.workspace'), icon: Layers },
  { id: 'trash', label: translate('nav.trash'), icon: Trash2 },
  ...(workspace.context && educationContexts(workspace.context).length > 1
    ? [{ id: 'education-contexts', label: t('education.changeContext'), icon: People }]
    : []),
  { id: 'profile-divider', label: '', kind: 'separator' },
  { id: 'logout', label: t('education.signOut'), icon: LogOut },
]);

function openProfile(event: MouseEvent): void {
  if (!(event.currentTarget instanceof HTMLElement)) return;
  profileAnchor.value = event.currentTarget;
  profileOpen.value = !profileOpen.value;
}

function selectProfile(item: MenuItem): void {
  if (item.id === 'logout') void auth.logout();
  else void router.push({ name: item.id });
}
const menuGroups = computed<MenuGroup[]>(() => [
  {
    key: 'education-workspace',
    title: t('education.workspace'),
    activeRoute: String(route.name ?? ''),
    links: [
      ...teacherCourseLinks.map((link) => ({
        label: t(link.label),
        routeName: link.route,
        icon: Book,
      })),
    ],
  },
]);
watch(
  () => auth.isAuthenticated,
  (value) => {
    if (!value)
      void router.replace({ name: 'education-login', query: { redirect: route.fullPath } });
  },
);
async function prefetch(link: MenuLink): Promise<void> {
  const path = desktopNavigation.value.find((item) => item.route === link.routeName)?.prefetchPath;
  if (!path) return;
  const org = workspace.organizationId;
  const date = workspace.header?.date;
  if (!org || !date) return;
  const week = calendarWeek(date);
  try {
    if (path === '/calendar') await educationApi.schedule(org, week[0]!, week[6]!);
    if (path === '/people')
      await Promise.all([educationApi.students(org), educationApi.groups(org)]);
    if (path === '/programs') await educationApi.programs(org);
  } catch {
    /* The destination displays and retries its own request errors. */
  }
}
let timer: ReturnType<typeof setInterval> | undefined;
function syncVisibleHeader(): void {
  if (!studentPortal.value && !document.hidden) void workspace.refreshHeader();
}
watch(
  studentPortal,
  (student) => {
    if (student) workspace.cancelRequests();
    else void workspace.loadContext();
  },
  { immediate: true },
);
onMounted(() => {
  timer = setInterval(syncVisibleHeader, 60_000);
  document.addEventListener('visibilitychange', syncVisibleHeader);
  window.addEventListener('pageshow', syncVisibleHeader);
});
onBeforeUnmount(() => {
  if (timer) clearInterval(timer);
  document.removeEventListener('visibilitychange', syncVisibleHeader);
  window.removeEventListener('pageshow', syncVisibleHeader);
  workspace.cancelRequests();
});
</script>
<template>
  <RouterView v-if="studentPortal" />
  <AppWorkspaceShell
    v-else
    class="education-shell education-shell--workbench"
    main-id="education-main"
    :items="bottomNavigation"
    :active-route="String(mobileSection || 'today')"
    :groups="menuGroups"
    :sidebar="sidebar"
    :page-label="sectionLabel"
    compact-content
    wrap-actions
    @command="operations.commandPaletteOpen = true"
    @operations="operations.drawerOpen = true"
    @prefetch="prefetch"
  >
    <template #header-actions="{ desktop }">
      <AppDropdown
        class="edu-topbar__picker"
        v-if="workspaceOrganizations.length > 1"
        id="education-organization"
        :label="t('education.organization')"
        :model-value="workspace.organizationId"
        :options="workspaceOrganizations.map((item) => ({ value: item.id, label: item.name }))"
        @update:model-value="(value) => workspace.chooseOrganization(String(value))"
      />
      <span
        v-else
        class="edu-topbar__organization"
      >
        {{ currentOrganization?.name }}
      </span>
      <WorkspaceShellControls
        show-notifications
        :show-back="desktop"
        compact
      />
      <AppIconButton
        size="s"
        :label="translate('navigation.profile')"
        data-testid="education-account-menu"
        aria-haspopup="menu"
        :aria-expanded="profileOpen"
        :aria-controls="profileOpen ? profileMenuId : undefined"
        @click="openProfile"
      >
        <AppIcon
          name="user"
          :size="18"
          aria-hidden="true"
        />
      </AppIconButton>
      <AppMenu
        :id="profileMenuId"
        v-model="profileOpen"
        :label="translate('navigation.profile')"
        :anchor="profileAnchor"
        :items="profileItems"
        size="s"
        @select="selectProfile"
      />
    </template>
    <EducationState
      v-if="workspace.loading || workspace.error"
      :loading="workspace.loading"
      :error="workspace.error"
      @retry="workspace.loadContext"
    />
    <template v-else-if="workspace.context">
      <AppEmptyState
        v-if="!workspace.context.organizations.length"
        :title="t('education.noOrganizations')"
        :description="t('education.noOrganizationsHint')"
      />
      <EducationState
        v-else-if="!workspace.organizationId"
        :empty="t('education.chooseOrganization')"
      />
      <EducationState
        v-else-if="!workspace.header"
        :loading="workspace.headerLoading"
        :error="workspace.headerError"
        @retry="workspace.refreshHeader()"
      />
      <template v-else>
        <p
          v-if="workspace.headerError"
          class="edu-error"
          role="status"
        >
          {{ t('education.refreshFailed') }}
          <AppButton
            type="button"
            variant="secondary"
            size="s"
            @click="workspace.refreshHeader()"
          >
            {{ t('education.retry') }}
          </AppButton>
        </p>
        <RouterView :key="workspace.revision" />
      </template>
    </template>
  </AppWorkspaceShell>
</template>
