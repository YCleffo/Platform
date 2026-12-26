<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { useEducationFeedback } from './resources';
import AppWorkspaceSection from '@/app/layouts/AppWorkspaceSection.vue';
import { type MenuGroup, type MenuLink } from '@/app/layouts/appNavigationLinks';
import type { WorkspaceSidebar } from '@/app/layouts/AppWorkspaceSidebar.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { computed, onBeforeUnmount, onMounted, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute, useRouter } from 'vue-router';
import { Calendar, Home, People, Message, LayoutGrid } from '@/shared/ui/icons';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { useEducationWorkspace } from './workspace';
import { useEducationI18n } from './i18n';
import { educationApi } from './api';
import { calendarWeek } from '@/shared/formatting/calendar';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { linkedOrganization, switchLinkedOrganization } from '@/modules/workspace/workspaceLinks';
import { useEducationNavigation } from './secondaryNavigation';
import { provideTeacherActivityCatalog } from './activityCatalog';
const { stateError } = useEducationFeedback();

const workspace = useEducationWorkspace();
const operations = useOperationsCenter();
const route = useRoute();
const router = useRouter();
const requestedOrganization = computed(() => linkedOrganization(route));
const initialOrganization = operations.organizationId;
function selectOrganization(id: string) {
  if (!switchLinkedOrganization(router, id)) workspace.chooseOrganization(id);
}
const { t } = useEducationI18n();
const { t: translate } = useI18n();
const studentPortal = computed(
  () => route.path === '/student' || route.path.startsWith('/student/'),
);
const catalog = provideTeacherActivityCatalog(computed(() => !studentPortal.value));
const { canOpen, secondaryLinks, blockedPage, retryContext } = useEducationNavigation(catalog);
const navigation = computed(() =>
  [
    { path: '/today', key: 'today', icon: Home, routeName: 'education-today' },
    { path: '/calendar', key: 'calendar', icon: Calendar, routeName: 'education-calendar' },
    { path: '/people', key: 'people', icon: People, routeName: 'education-people' },
    { path: '/messages', key: 'messages', icon: Message, routeName: 'education-messages' },
    { path: '/more', key: 'more', icon: LayoutGrid, routeName: 'education-more' },
  ].filter((item) => canOpen(item.routeName)),
);
const currentOrganization = computed(() =>
  workspace.context?.organizations.find((item) => item.id === workspace.organizationId),
);
const workspaceOrganizations = computed(
  () => workspace.context?.organizations.filter((item) => item.teacher || item.student) ?? [],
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
  if (route.meta.interfaceSettings) return translate('nav.interfaceSettings');
  if (route.name === 'education-profile') return translate('navigation.profile');
  if (route.name === 'education-devices') return t('education.computers');
  if (route.path.startsWith('/programs')) return t('education.programs');
  const resource = secondarySection.value;
  return t(resource?.label ?? `education.${String(route.meta.educationTab ?? 'today')}`);
});
const secondarySection = computed(() =>
  secondaryLinks.value.find(
    (link) => route.path === link.path || route.path.startsWith(`${link.path}/`),
  ),
);
const mobileSection = computed(
  () => secondarySection.value?.route ?? String(route.meta.educationTab ?? ''),
);
const bottomNavigation = computed(() =>
  navigation.value.map((item) => ({
    label: t(`education.${item.key}`),
    icon: item.icon,
    routeName: item.key,
    to: item.path,
    badge: item.key === 'messages' ? (workspace.header?.unreadCount ?? 0) : 0,
  })),
);
const desktopNavigation = computed(() => [
  ...navigation.value
    .filter((item) => item.key !== 'more')
    .map((item) => ({
      route: item.routeName,
      label: `education.${item.key}`,
      icon: item.icon,
      active: !secondarySection.value && route.meta.educationTab === item.key,
      prefetchPath: item.path,
    })),
  ...secondaryLinks.value.map((link) => ({
    ...link,
    active: secondarySection.value?.route === link.route,
    prefetchPath: link.path,
  })),
]);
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
const menuGroups = computed<MenuGroup[]>(() => [
  {
    key: 'education-workspace',
    title: t('education.workspace'),
    links: [
      ...secondaryLinks.value.map((link) => ({
        label: t(link.label),
        routeName: link.route,
        icon: link.icon,
      })),
    ],
  },
]);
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
  [studentPortal, requestedOrganization],
  ([student, requested], previous) => {
    if (student) workspace.cancelRequests();
    else {
      const org =
        requested ?? (previous[0] === undefined ? initialOrganization : operations.organizationId);
      void workspace.loadContext(org ?? undefined, requested !== undefined);
    }
  },
  { immediate: true },
);
watch(
  [() => workspace.organizationId, () => workspace.loading, studentPortal],
  ([id, loading, student]) => {
    if (!loading && !student) operations.setOrganizationId(id || null);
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
  <AppWorkspaceSection
    v-else
    main-id="education-main"
    :items="bottomNavigation"
    :active-route="mobileSection"
    :parent-route="secondarySection ? 'more' : undefined"
    :groups="menuGroups"
    :sidebar="sidebar"
    :page-label="sectionLabel"
    @prefetch="prefetch"
  >
    <template #header-meta="{ desktop }">
      <AppDropdown
        v-if="workspaceOrganizations.length > 1"
        id="education-organization"
        :class="{ 'edu-topbar__picker': desktop }"
        :label="t('education.organization')"
        :model-value="workspace.organizationId"
        :options="workspaceOrganizations.map((item) => ({ value: item.id, label: item.name }))"
        @update:model-value="(value) => selectOrganization(String(value))"
      />
      <span
        v-else
        v-tooltip.bottom.overflow="currentOrganization?.name"
        :class="desktop ? 'edu-topbar__organization' : 'app-secondary-text'"
      >
        {{ currentOrganization?.name }}
      </span>
    </template>
    <RouterView v-if="route.meta.interfaceSettings" />
    <AppPage
      v-else-if="
        workspace.loading ||
        workspace.error ||
        !workspace.context ||
        !workspace.organizationId ||
        !workspace.header
      "
    >
      <template #header>
        <AppPageHeader :title="sectionLabel" />
      </template>
      <AppContentState
        v-if="workspace.loading || workspace.error || !workspace.context"
        :loading="workspace.loading || !workspace.error"
        v-bind="stateError(workspace.error)"
        retry
        @retry="workspace.loadContext(requestedOrganization, !!requestedOrganization)"
      />
      <AppContentState
        v-else-if="requestedOrganization && workspace.organizationId !== requestedOrganization"
        error-kind="access-denied"
      />
      <AppEmptyState
        v-else-if="!workspace.context.organizations.length"
        :title="t('education.noOrganizations')"
        :description="t('education.noOrganizationsHint')"
      />
      <AppContentState
        v-else-if="!workspace.organizationId"
        :empty="t('education.chooseOrganization')"
      />
      <AppContentState
        v-else-if="!workspace.header"
        :loading="workspace.headerLoading"
        v-bind="stateError(workspace.headerError)"
        retry
        @retry="workspace.refreshHeader()"
      />
    </AppPage>
    <AppPage
      v-else-if="blockedPage"
      v-bind="blockedPage"
      @retry="retryContext"
    >
      <template #header>
        <AppPageHeader :title="sectionLabel" />
      </template>
    </AppPage>
    <template v-else>
      <p
        v-if="workspace.headerError"
        class="app-feedback-error"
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
  </AppWorkspaceSection>
</template>

<style scoped>
.edu-topbar__organization {
  max-inline-size: min(260px, 100%);
  min-inline-size: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--text-2);
}
.edu-topbar__picker {
  inline-size: min(260px, 100%);
  min-inline-size: 0;
}
</style>
