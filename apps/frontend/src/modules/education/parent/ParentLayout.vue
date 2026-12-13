<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import {
  Bell,
  Book,
  Calendar,
  CircleCheck,
  Home,
  LayoutGrid,
  Message,
  TransferHorizontal,
} from '@/shared/ui/icons';
import { computed, onBeforeUnmount, onMounted, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import type { MenuGroup, MenuLink } from '@/app/layouts/appNavigationLinks';
import { useEducationI18n } from '../i18n';
import EducationPortalLayout from '../EducationPortalLayout.vue';
import { parentChildKey, useParentWorkspace } from './workspace';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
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
  <EducationPortalLayout
    class="education-parent"
    main-id="parent-main"
    :items="navigation"
    :active-route="String(activeSection ?? '')"
    :groups="groups"
    :tabs="tabItems"
    :label="t('education.parentCabinet')"
    :identity="workspace.context?.displayName"
    :loading="workspace.loading"
    :error="workspace.error"
    :selector="{
      id: 'education-parent-child',
      value: workspace.selectedKey,
      label: t('education.selectedChild'),
      options: choices,
    }"
    @select="chooseChild"
    @retry="refreshContext"
  >
    <template #actions>
      <RouterLink
        to="/parent/activate"
        class="app-compact-link"
      >
        {{ t('education.activateParentInvitation') }}
      </RouterLink>
    </template>
    <template
      v-if="workspace.context"
      #notices
    >
      <AppCard
        v-if="workspace.context.notices?.length"
        :aria-label="t('education.familyHistory')"
        as="aside"
      >
        <details>
          <summary>{{ t('education.parentAccessNotices') }}</summary>
          <AppItemList>
            <li
              v-for="notice in workspace.context.notices"
              :key="notice.id"
            >
              {{ t(`education.parentNotice_${notice.kind}`) }}
            </li>
          </AppItemList>
        </details>
      </AppCard>
    </template>
    <template
      v-if="workspace.child?.groups.length"
      #context
    >
      <p class="app-secondary-text">
        {{ workspace.child.groups.map((group) => group.name).join(', ') }}
      </p>
    </template>
    <template v-if="workspace.context">
      <RouterView
        v-if="workspace.child"
        :key="workspace.revision"
      />
      <AppContentState
        v-else
        :empty="
          t(choices.length ? 'education.parentChildUnavailable' : 'education.noParentChildren')
        "
      />
    </template>
  </EducationPortalLayout>
</template>
