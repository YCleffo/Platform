<script setup lang="ts">
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import { personLabel } from '@/shared/formatting/person';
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
import type { MenuGroup, MenuLink } from '@/app/layouts/appNavigationLinks';
import { useEducationI18n } from '../i18n';
import { useEducationNavigation } from '../secondaryNavigation';
import EducationPortalLayout from '../EducationPortalLayout.vue';
import { parentChildKey, useParentWorkspace } from './workspace';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { familyNoticeLabels } from '@/modules/notifications/notificationI18n';
const workspace = useParentWorkspace();
const operations = useOperationsCenter();
watch(
  () => workspace.child?.organizationId ?? null,
  (orgId) => {
    operations.setOrganizationId(orgId);
  },
  { immediate: true },
);
const route = useRoute();
const router = useRouter();
const { t } = useEducationI18n();
const { canOpen } = useEducationNavigation();
const sections = [
  'home',
  'schedule',
  'diary',
  'homework',
  'progress',
  'messages',
  'notifications',
] as const;
const activeSection = computed(() => route.meta.parentSection);
const sectionIcons = {
  home: Home,
  schedule: Calendar,
  diary: Book,
  homework: LayoutGrid,
  progress: CircleCheck,
  messages: Message,
  notifications: Bell,
};
const navItems = computed<MenuLink[]>(() => {
  const child = workspace.child;
  if (!child) return [];
  return sections
    .filter((section) => canOpen(`education-parent-${section}`))
    .map((section) => ({
      label: t(`education.parent${section}`),
      routeName: section,
      icon: sectionIcons[section],
      to: {
        path: `/parent/${section}`,
        query: { child: child.id, organization: child.organizationId },
      },
    }));
});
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
      label: `${personLabel(child.name)} · ${child.organizationName}`,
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
async function chooseChild(value: string): Promise<void> {
  const child = workspace.context?.children.find((item) => parentChildKey(item) === value);
  if (!child) return;
  const revision = workspace.revision;
  const query = { ...route.query };
  delete query.thread;
  delete query.messageId;
  query.child = child.id;
  query.organization = child.organizationId;
  const failure = await router.push({ path: route.path, query });
  if (!failure && workspace.revision === revision) workspace.chooseChild(value);
}
let timer: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
  refreshContext();
  timer = setInterval(() => {
    if (!document.hidden) refreshContext();
  }, 60000);
});
onBeforeUnmount(() => {
  if (timer) clearInterval(timer);
  workspace.leave();
});
</script>
<template>
  <EducationPortalLayout
    main-id="parent-main"
    sidebar-id="parent"
    :home="navItems[0]?.to ?? { name: 'education-parent-home' }"
    :items="navigation"
    :active-route="String(activeSection ?? '')"
    :groups="groups"
    :label="t('education.parentCabinet')"
    :identity="workspace.context ? personLabel(workspace.context.displayName) : null"
    :context-ready="Boolean(workspace.child && workspace.context)"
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
        <AppDisclosure :label="t('education.parentAccessNotices')">
          <AppItemList>
            <li
              v-for="notice in workspace.context.notices"
              :key="notice.id"
            >
              {{ t(familyNoticeLabels[notice.kind] ?? 'education.parentAccessNotices') }}
            </li>
          </AppItemList>
        </AppDisclosure>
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
