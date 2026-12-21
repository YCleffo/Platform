<script setup lang="ts">
import { computed, ref, type Slot } from 'vue';
import { RouterView, useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { LayoutGrid, Settings } from '@/shared/ui/icons';
import { useAuthStore } from '@/core/auth/authStore';
import { sessionEpoch } from '@/core/auth/session';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { usePlatformSession } from '@/core/auth/platformSession';
import { usePresenceHeartbeat } from '@/core/admin/usePresenceHeartbeat';
import WorkspaceShellControls from '@/modules/workspace/WorkspaceShellControls.vue';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { linkedOrganization } from '@/modules/workspace/workspaceLinks';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { activeNavigationRoute } from '@/shared/navigation/activeRoute';
import AppWorkspaceShell from './AppWorkspaceShell.vue';
import { provideWorkspaceSection } from './AppWorkspaceSection.vue';
import type { WorkspaceSidebar } from './AppWorkspaceSidebar.vue';
import type { WorkspaceProfileMenu } from './AppShellProfile.vue';
import AccountCard from '@/modules/commercial/account/AccountCard.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useSiteNavigationLinks, type MenuGroup, type MenuLink } from './appNavigationLinks';

const route = useRoute();
const router = useRouter();
const { t } = useI18n();
const auth = useAuthStore();
const toast = useToast();
const adminAuth = useAdminAuthStore();
const operations = useOperationsCenter();
const requestedOrganization = computed(() => linkedOrganization(route));
const organizationBlocked = computed(() => {
  const id = requestedOrganization.value;
  return (
    adminAuth.isAuthenticated &&
    id !== undefined &&
    (!id || !operations.contextLoaded || !operations.organizations.some((org) => org.id === id))
  );
});
async function retryLinkedOrganization() {
  const requested = requestedOrganization.value;
  await operations.ensureOrganization(true).catch(() => undefined);
  if (
    requested &&
    requestedOrganization.value === requested &&
    operations.organizations.some((org) => org.id === requested)
  )
    operations.setOrganizationId(requested);
}
const session = usePlatformSession();
const section = provideWorkspaceSection();
// Dynamic Vue slots get new function identities as their owner updates. Treat the slot
// as data so a refresh keeps the controls, focus and pending menu selection mounted.
const SectionRegion = ({ content, desktop }: { content: Slot; desktop?: boolean }) =>
  content({ desktop });
usePresenceHeartbeat();
const { detail, workspaceLinks, personalLinks } = useSiteNavigationLinks();
const active = computed(() =>
  route.meta.interfaceSection
    ? 'settings'
    : (section.value?.props.activeRoute ?? activeNavigationRoute(route)),
);
const authenticated = computed(() => session.hasPersonalAccount || adminAuth.isAuthenticated);

const catalog = computed<MenuLink>(() => ({
  label: t('nav.catalog'),
  icon: LayoutGrid,
  routeName: 'catalog',
}));
const mainLinks = computed<MenuLink[]>(() => {
  const primary = adminAuth.isAuthenticated
    ? [
        session.linked ? 'cabinet' : 'workspace',
        'drive',
        'universal-chat',
        'universal-notifications',
      ]
    : ['catalog', 'cabinet'];
  const destinations = [...workspaceLinks.value, catalog.value];
  return [
    ...primary.flatMap((name) => destinations.filter((item) => item.routeName === name)),
    { label: t('nav.settings'), icon: Settings, routeName: 'settings' },
  ];
});

function uniqueGroups(groups: readonly MenuGroup[]): MenuGroup[] {
  const seen = new Set(mainLinks.value.map((link) => link.routeName));
  return groups
    .map((group) => ({
      ...group,
      links: group.links.filter(({ routeName }) => {
        if (seen.has(routeName)) return false;
        seen.add(routeName);
        return true;
      }),
    }))
    .filter((group) => group.links.length);
}

const sharedGroups = computed<MenuGroup[]>(() => [
  { key: 'workspace', title: t('nav.workspace'), links: workspaceLinks.value },
  { key: 'site', title: t('nav.main'), links: [catalog.value] },
]);
const groups = computed<MenuGroup[]>(() =>
  uniqueGroups([
    ...sharedGroups.value,
    {
      key: 'section',
      title: section.value?.props.sidebar.label ?? '',
      links: section.value?.props.items ?? [],
    },
    ...(section.value?.props.groups ?? []),
    { key: 'personal', title: t('nav.personal'), links: personalLinks.value },
  ]),
);
const sidebar = computed<WorkspaceSidebar>(() => ({
  id: adminAuth.isAuthenticated ? 'admin' : 'site',
  label: t('nav.primary'),
  home: {
    name: session.hasPersonalAccount
      ? 'cabinet'
      : adminAuth.isAuthenticated
        ? 'workspace-modules'
        : 'catalog',
  },
  activeRoute: route.meta.interfaceSection ? 'settings' : section.value?.props.sidebar.activeRoute,
  groups: [
    { key: 'primary', title: t('nav.main'), links: mainLinks.value },
    ...uniqueGroups([...sharedGroups.value, ...(section.value?.props.sidebar.groups ?? [])]),
  ],
}));

const profile = computed<WorkspaceProfileMenu | undefined>(() => {
  if (!session.hasPersonalAccount) return undefined;
  return {
    label: t('coreProfile.title'),
    identity: auth.currentUser?.email,
    items: [
      { id: 'cabinet', label: t('nav.cabinet'), icon: 'briefcase', to: { name: 'cabinet' } },
      { id: 'security', label: t('nav.security'), icon: 'shield-check', to: { name: 'security' } },
      { id: 'privacy', label: t('privacy.title'), icon: 'eye', to: { name: 'privacy' } },
    ],
  };
});

const retrying = ref(false);
const showWorkspaceError = computed(
  () =>
    session.hasPersonalAccount &&
    (session.workspaceUnavailable || adminAuth.restoreUnavailable || retrying.value),
);
async function retryWorkspace(): Promise<void> {
  if (retrying.value) return;
  retrying.value = true;
  try {
    await session.restore(true, true);
    if (session.hasChallenge)
      await router.push({ name: 'admin-login', query: { redirect: '/workspace' } });
  } finally {
    retrying.value = false;
  }
}

async function logout(): Promise<void> {
  if (session.signingOut) return;
  const name = session.hasPersonalAccount
    ? 'login'
    : route.meta.requiresEducationAuth
      ? 'education-login'
      : 'admin-login';
  try {
    await session.logout();
    await router.replace({ name });
  } catch (error) {
    toast.show(resolveErrorMessage(error), 'error');
  }
}
</script>

<template>
  <RouterView v-if="route.meta.interfaceScope === 'operator' && !authenticated" />
  <AppWorkspaceShell
    v-else
    :items="mainLinks"
    :bottom-defaults="section?.props.items.map((item) => item.routeName)"
    :navigation-owner="adminAuth.identity?.account.id ?? auth.currentUser?.id"
    :navigation-scope="adminAuth.isAuthenticated ? 'admin' : 'site'"
    :main-id="section?.props.mainId"
    :active-route="active"
    :page-key="String(route.meta.interfaceScope ?? activeNavigationRoute(route))"
    :parent-route="section?.props.parentRoute"
    :page-label="section?.props.pageLabel"
    :groups="groups"
    :sidebar="sidebar"
    :defer-sidebar-preference="section?.props.deferSidebarPreference"
    :session-action="
      authenticated ? { kind: 'signOut' } : { kind: 'signIn', to: { name: 'login' } }
    "
    :show-workspace-actions="operations.historyAllowed"
    :show-core-profile="adminAuth.isAuthenticated"
    :profile-menu="profile"
    @command="operations.commandPaletteOpen = true"
    @operations="operations.drawerOpen = true"
    @prefetch="section?.prefetch($event)"
    @sign-out="logout"
  >
    <template
      v-if="section?.slots['header-meta']"
      #header-meta="{ desktop }"
    >
      <SectionRegion
        :key="section.id"
        :content="section.slots['header-meta']"
        :desktop="desktop"
      />
    </template>
    <template #header-actions="{ desktop }">
      <WorkspaceShellControls
        :show-notifications="adminAuth.isAuthenticated && route.name !== 'universal-notifications'"
        :show-operations="
          adminAuth.isAuthenticated &&
          (operations.historyAllowed || operations.clientUploads.length > 0)
        "
        :show-back="desktop && adminAuth.isAuthenticated"
        compact
      />
      <SectionRegion
        v-if="section?.slots['header-actions']"
        :key="section.id"
        :content="section.slots['header-actions']"
        :desktop="desktop"
      />
    </template>
    <template
      v-if="showWorkspaceError || section?.slots['page-context']"
      #page-context
    >
      <AppContentState
        v-if="showWorkspaceError"
        :loading="retrying"
        loading-variant="text"
        :error="
          $t(
            session.workspaceFailure === 'rate-limited'
              ? 'errors.rate_limited'
              : 'auth.toolsUnavailable',
          )
        "
        compact
        retry
        @retry="retryWorkspace"
      />
      <SectionRegion
        v-if="section?.slots['page-context']"
        :key="section.id"
        :content="section.slots['page-context']"
      />
    </template>
    <template #menu-account="{ close }">
      <AccountCard
        v-if="detail"
        :account="detail"
        compact
        :current="route.name === 'account-overview'"
        @activate="close"
      />
    </template>
    <AppPage
      v-if="organizationBlocked"
      :loading="!operations.contextLoaded && !operations.contextError"
      :error="operations.contextError ? resolveErrorMessage(operations.contextError) : null"
      :error-kind="operations.contextLoaded ? 'access-denied' : undefined"
      @retry="retryLinkedOrganization"
    >
      <template #header>
        <AppPageHeader :title="$t('nav.workspace')" />
      </template>
    </AppPage>
    <RouterView
      v-else
      :key="
        route.meta.interfaceScope === 'operator' && session.hasOperatorAccess
          ? sessionEpoch
          : undefined
      "
    />
  </AppWorkspaceShell>
</template>
