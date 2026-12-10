<script setup lang="ts">
import AppWorkspaceShell from '@/app/layouts/AppWorkspaceShell.vue';
import type { MenuGroup } from '@/app/layouts/appNavigationLinks';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import { computed, onBeforeUnmount, onMounted, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { Calendar, Home, People, Message, LayoutGrid, Book } from '@/shared/ui/icons';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import { useEducationWorkspace } from './workspace';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { useEducationI18n } from './i18n';
import EducationState from './EducationState.vue';
import { educationApi } from './api';
import { calendarWeek } from '@/shared/formatting/calendar';
import WorkspaceShellControls from '@/modules/workspace/WorkspaceShellControls.vue';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { teacherCourseLinks, teacherWorkspaceLinks } from './secondaryNavigation';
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
const sectionLabel = computed(() =>
  route.path.startsWith('/programs')
    ? t('education.programs')
    : t(`education.${String(route.meta.educationTab ?? 'today')}`),
);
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
      ...teacherWorkspaceLinks.map((link) => ({
        label: t(link.label),
        routeName: link.route,
        icon: LayoutGrid,
      })),
      { label: t('education.changeContext'), routeName: 'education-contexts', icon: People },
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
async function prefetch(path: string): Promise<void> {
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
watch(studentPortal, (student) => {
  if (student) workspace.cancelRequests();
  else void workspace.loadContext();
});
onMounted(() => {
  if (!studentPortal.value) void workspace.loadContext();
  timer = setInterval(syncVisibleHeader, 60_000);
  document.addEventListener('visibilitychange', syncVisibleHeader);
  window.addEventListener('pageshow', syncVisibleHeader);
});
let unsubLayoutRealtime: (() => void) | null = null;
watch(
  () => [workspace.organizationId, workspace.header?.personId] as const,
  ([org, pid]) => {
    unsubLayoutRealtime?.();
    if (!org || !pid) return;
    unsubLayoutRealtime = realtimeClient.subscribe(`user:${pid}`, (ev) => {
      if (
        ev.eventType === 'notification.created' ||
        ev.eventType === 'chat.room.updated' ||
        ev.eventType === 'notification.read'
      ) {
        void workspace.refreshHeader();
      }
    });
  },
  { immediate: true },
);
onBeforeUnmount(() => {
  unsubLayoutRealtime?.();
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
    :show-workspace-actions="true"
    wrap-actions
    @command="operations.commandPaletteOpen = true"
    @operations="operations.drawerOpen = true"
  >
    <template #sidebar>
      <aside class="edu-sidebar">
        <RouterLink
          to="/today"
          class="edu-sidebar__brand"
        >
          <Book
            :size="25"
            aria-hidden="true"
          />
          <span>
            {{ $t('app.name') }}
            <strong>{{ $t('moduleNames.education') }}</strong>
          </span>
        </RouterLink>
        <span class="edu-sidebar__caption">{{ t('education.workspace') }}</span>
        <nav
          :aria-label="t('education.workspace')"
          class="edu-sidebar__nav"
        >
          <RouterLink
            :to="{ name: teacherCourseLinks[0].route }"
            :aria-current="route.meta.educationTab === 'homework' ? 'page' : undefined"
          >
            <Book
              :size="21"
              aria-hidden="true"
            />
            <span>{{ t(teacherCourseLinks[0].label) }}</span>
          </RouterLink>
          <RouterLink
            v-for="item in navigation.slice(0, 3)"
            :key="item.key"
            :to="item.path"
            :aria-current="route.meta.educationTab === item.key ? 'page' : undefined"
            @pointerenter="prefetch(item.path)"
            @focus="prefetch(item.path)"
          >
            <component
              :is="item.icon"
              :size="21"
              aria-hidden="true"
            />
            <span>{{ t(`education.${item.key}`) }}</span>
          </RouterLink>
          <RouterLink
            :to="{ name: teacherCourseLinks[1].route }"
            :aria-current="route.path.startsWith('/programs') ? 'page' : undefined"
            @pointerenter="prefetch('/programs')"
            @focus="prefetch('/programs')"
          >
            <Book
              :size="21"
              aria-hidden="true"
            />
            <span>{{ t(teacherCourseLinks[1].label) }}</span>
          </RouterLink>
          <RouterLink
            v-for="item in navigation.slice(3)"
            :key="item.key"
            :to="item.path"
            :aria-current="
              route.meta.educationTab === item.key && !route.path.startsWith('/programs')
                ? 'page'
                : undefined
            "
          >
            <component
              :is="item.icon"
              :size="21"
              aria-hidden="true"
            />
            <span>{{ t(`education.${item.key}`) }}</span>
          </RouterLink>
        </nav>
        <div class="edu-sidebar__footer">
          <RouterLink
            v-for="link in teacherWorkspaceLinks"
            :key="link.route"
            :to="{ name: link.route }"
            class="edu-link"
          >
            {{ t(link.label) }}
          </RouterLink>
          <RouterLink
            to="/education/contexts"
            class="edu-link"
          >
            {{ t('education.changeContext') }}
          </RouterLink>
          <strong>{{ workspace.header?.displayName ?? workspace.context?.displayName }}</strong>
          <AppButton
            type="button"
            variant="ghost"
            size="s"
            data-testid="logout"
            @click="auth.logout()"
          >
            {{ t('education.signOut') }}
          </AppButton>
        </div>
      </aside>
    </template>
    <template #brand>
      <RouterLink
        to="/today"
        class="edu-shell-brand"
      >
        <Book
          :size="20"
          aria-hidden="true"
        />
        {{ $t('moduleNames.education') }}
      </RouterLink>
    </template>
    <template #header-context>
      <div class="edu-topbar__context">
        <RouterLink
          to="/education/contexts"
          class="edu-link"
        >
          {{ t('education.changeContext') }}
        </RouterLink>
        <strong>{{ sectionLabel }}</strong>
      </div>
    </template>
    <template #header-actions>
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
        :show-search-link="true"
        :show-back="true"
        compact
      />
    </template>
    <template #menu-footer="{ close }">
      <AppButton
        block
        leading-icon="logout"
        variant="secondary"
        @click="
          close();
          auth.logout();
        "
      >
        {{ t('education.signOut') }}
      </AppButton>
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
      >
        <AppButton
          type="button"
          data-testid="logout"
          @click="auth.logout()"
          variant="soft"
        >
          {{ t('education.signOut') }}
        </AppButton>
      </AppEmptyState>
      <EducationState
        v-else-if="!workspace.organizationId"
        :empty="t('education.chooseOrganization')"
      />
      <EducationState
        v-else-if="!workspace.header"
        :loading="!workspace.headerError"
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

<style scoped>
.edu-shell-brand {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  color: var(--text-1);
}
</style>
