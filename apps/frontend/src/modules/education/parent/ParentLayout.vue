<script setup lang="ts">
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import {
  Bell,
  Book,
  Calendar,
  CircleCheck,
  Home,
  LayoutGrid,
  LogOut,
  Message,
  TransferHorizontal,
} from '@/shared/ui/icons';
import { computed, onBeforeUnmount, onMounted, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppShellPreferences from '@/app/layouts/AppShellPreferences.vue';
import AppWorkspaceShell from '@/app/layouts/AppWorkspaceShell.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import type { MenuGroup, MenuLink } from '@/app/layouts/appNavigationLinks';
import { useEducationI18n } from '../i18n';
import EducationState from '../EducationState.vue';
import { parentChildKey, useParentWorkspace } from './workspace';
import WorkspaceShellControls from '@/modules/workspace/WorkspaceShellControls.vue';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import '../education.css';
import './parent.css';
const workspace = useParentWorkspace();
const operations = useOperationsCenter();
watch(
  () => workspace.child?.organizationId ?? null,
  (orgId) => {
    operations.setOrganizationId(orgId);
  },
  { immediate: true },
);
const auth = useAdminAuthStore();
const route = useRoute();
const router = useRouter();
const { t } = useEducationI18n();
const tabs = [
  'home',
  'schedule',
  'diary',
  'homework',
  'progress',
  'messages',
  'notifications',
] as const;
const activeSection = computed(() => route.meta.parentSection);
const tabItems = computed<AppTabItem[]>(() => {
  const child = workspace.child;
  if (!child) return [];
  return tabs.map((tab) => ({
    value: tab,
    label: t(`education.parent${tab}`),
    to: {
      path: `/parent/${tab}`,
      query: { child: child.id, organization: child.organizationId },
    },
  }));
});
const sectionIcons = {
  home: Home,
  schedule: Calendar,
  diary: Book,
  homework: LayoutGrid,
  progress: CircleCheck,
  messages: Message,
  notifications: Bell,
};
const navItems = computed<MenuLink[]>(() =>
  tabItems.value.map((tab) => ({
    label: tab.label,
    routeName: tab.value,
    to: tab.to,
    icon: sectionIcons[tab.value as keyof typeof sectionIcons],
  })),
);
const primaryNames = ['home', 'schedule', 'diary', 'messages'];
const navigation = computed(() =>
  navItems.value.filter((item) => primaryNames.includes(item.routeName)),
);
const groups = computed<MenuGroup[]>(() => [
  {
    key: 'parent',
    title: t('education.parentCabinet'),
    links: [
      ...navItems.value.filter((item) => !primaryNames.includes(item.routeName)),
      {
        label: t('education.changeContext'),
        routeName: 'education-contexts',
        icon: TransferHorizontal,
      },
    ],
  },
]);
const choices = computed(
  () =>
    workspace.context?.children.map((child) => ({
      value: parentChildKey(child),
      label: `${child.name} · ${child.organizationName}`,
    })) ?? [],
);
watch(
  [() => workspace.context, () => route.query.child, () => route.query.organization],
  () => {
    const child = typeof route.query.child === 'string' ? route.query.child : '';
    const organization =
      typeof route.query.organization === 'string' ? route.query.organization : '';
    if (child && organization && workspace.context) {
      const key = `${organization}:${child}`;
      if (workspace.context.children.some((item) => parentChildKey(item) === key))
        workspace.chooseChild(key);
      else workspace.clearSelection();
    }
  },
  { immediate: true, flush: 'sync' },
);
function refreshContext(): void {
  const child = typeof route.query.child === 'string' ? route.query.child : '';
  const organization = typeof route.query.organization === 'string' ? route.query.organization : '';
  void workspace.loadContext(child && organization ? `${organization}:${child}` : undefined);
}
function chooseChild(value: string): void {
  const child = workspace.context?.children.find((item) => parentChildKey(item) === value);
  if (!child) return;
  workspace.chooseChild(value);
  void router.push({
    path: route.path,
    query: { ...route.query, child: child.id, organization: child.organizationId },
  });
}
watch(
  () => auth.isAuthenticated,
  (value) => {
    if (!value)
      void router.replace({ name: 'education-login', query: { redirect: route.fullPath } });
  },
);
let timer: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
  refreshContext();
  timer = setInterval(() => {
    if (!document.hidden) refreshContext();
  }, 60000);
});
onBeforeUnmount(() => {
  if (timer) clearInterval(timer);
  workspace.reset();
});
</script>
<template>
  <AppWorkspaceShell
    class="education-shell education-parent"
    main-id="parent-main"
    :items="navigation"
    :active-route="String(activeSection ?? '')"
    :groups="groups"
    wrap-actions
  >
    <template #header-context="{ desktop }">
      <AppTabs
        v-if="desktop && tabItems.length"
        class="edu-parent-nav"
        :model-value="String(activeSection)"
        :items="tabItems"
        :label="t('education.parentCabinet')"
        size="s"
      />
    </template>
    <template #header-actions="{ desktop }">
      <WorkspaceShellControls
        :show-search-link="true"
        :show-command-palette="false"
        :show-operations="false"
        compact
      />
      <template v-if="desktop">
        <AppIconButton
          :label="t('education.changeContext')"
          to="/education/contexts"
        >
          <TransferHorizontal
            :size="18"
            aria-hidden="true"
          />
        </AppIconButton>
        <AppShellPreferences />
        <AppIconButton
          :label="t('education.signOut')"
          variant="soft"
          @click="auth.logout()"
        >
          <LogOut
            :size="18"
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
          auth.logout();
        "
      >
        {{ t('education.signOut') }}
      </AppButton>
    </template>
    <AppPageHeader
      class="edu-page-title"
      :title="t('education.parentCabinet')"
    >
      <template #meta>
        <p class="edu-subtle">{{ workspace.context?.displayName }}</p>
      </template>
      <template #actions>
        <RouterLink
          to="/parent/activate"
          class="edu-link"
        >
          {{ t('education.activateParentInvitation') }}
        </RouterLink>
      </template>
    </AppPageHeader>
    <EducationState
      :loading="workspace.loading"
      :error="workspace.error"
      @retry="refreshContext"
    />
    <template v-if="workspace.context">
      <AppCard
        v-if="workspace.context.notices?.length"
        :aria-label="t('education.familyHistory')"
        as="aside"
      >
        <details>
          <summary>{{ t('education.parentAccessNotices') }}</summary>
          <ul class="edu-list">
            <li
              v-for="notice in workspace.context.notices"
              :key="notice.id"
            >
              {{ t(`education.parentNotice_${notice.kind}`) }}
            </li>
          </ul>
        </details>
      </AppCard>
      <AppDropdown
        v-if="choices.length"
        id="education-parent-child"
        class="edu-parent-child"
        :model-value="workspace.selectedKey"
        :options="choices"
        :label="t('education.selectedChild')"
        @update:model-value="(value) => chooseChild(String(value))"
      />
      <template v-if="workspace.child">
        <p class="edu-subtle">
          {{ workspace.child.organizationName }}
          <span v-if="workspace.child.groups.length">
            · {{ workspace.child.groups.map((group) => group.name).join(', ') }}
          </span>
        </p>
        <RouterView :key="workspace.revision" />
      </template>
      <EducationState
        v-else
        :empty="
          t(choices.length ? 'education.parentChildUnavailable' : 'education.noParentChildren')
        "
      />
    </template>
  </AppWorkspaceShell>
</template>
