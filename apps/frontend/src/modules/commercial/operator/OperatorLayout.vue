<script setup lang="ts">
import { interfaceRouteName } from '@/modules/settings/interfaceRoutes';
import { computed, onBeforeUnmount, provide, ref } from 'vue';
import { usePlatformSession } from '@/core/auth/platformSession';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { getSessionPrincipal } from '@/core/auth/session';
import { commercialAuth } from '@/core/api';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppWorkspaceSection from '@/app/layouts/AppWorkspaceSection.vue';
import { RouterView, useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import AppWorkspaceShell from '@/app/layouts/AppWorkspaceShell.vue';
import type { WorkspaceSidebar } from '@/app/layouts/AppWorkspaceSidebar.vue';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { LayoutGrid, Tag, Wallet, Monitor, Settings } from '@/shared/ui/icons';
import { useInterfaceSettingsLink } from '@/app/layouts/appNavigationLinks';
import { activeNavigationRoute } from '@/shared/navigation/activeRoute';
import WorkspaceShellControls from '@/modules/workspace/WorkspaceShellControls.vue';
import { clearOperator, logoutOperator, openOperatorWorkspace, operatorIdentity } from './session';
import { useOperatorPreference, workspaceAccountKey } from './useOperatorPreference';

const { t } = useI18n();
const route = useRoute();
const router = useRouter();
const toast = useToast();
const session = usePlatformSession();
const core = useAdminAuthStore();
const signedIn = computed(() => session.hasPersonalAccount || core.isAuthenticated);
const userId = session.hasOperatorAccess ? getSessionPrincipal() : null;
const connecting = ref(false);
const accessError = ref('');
const controller = new AbortController();
async function connect(): Promise<void> {
  if (!userId || connecting.value || controller.signal.aborted) return;
  connecting.value = true;
  accessError.value = '';
  try {
    await openOperatorWorkspace({
      userId,
      issue: () => commercialAuth.operatorAccess(controller.signal),
    });
  } catch (error) {
    if (!controller.signal.aborted) accessError.value = resolveErrorMessage(error);
  } finally {
    connecting.value = false;
  }
}
if (userId) {
  provide(workspaceAccountKey, commercialAuth);
  void connect();
  onBeforeUnmount(() => {
    controller.abort();
    clearOperator();
  });
}
const { value: sidebarCollapsed } = useOperatorPreference(
  () => (signedIn.value ? undefined : 'shell.operator.sidebar.collapsed'),
  (value) => value === true,
);
const active = computed(() =>
  !operatorIdentity.value && route.meta.interfaceSettings
    ? interfaceRouteName('operator')
    : activeNavigationRoute(route),
);
const interfaceLink = useInterfaceSettingsLink();
const items = computed(() => [
  { label: t('operator.registryTitle'), routeName: 'operator-console', icon: LayoutGrid },
  ...(!operatorIdentity.value
    ? [
        {
          icon: Settings,
          routeName: interfaceRouteName('operator'),
          label: t('nav.settings'),
        },
      ]
    : []),
  ...(operatorIdentity.value?.catalog
    ? [{ label: t('operator.catalog'), routeName: 'operator-catalog', icon: Tag }]
    : []),
  ...(operatorIdentity.value?.finance
    ? [{ label: t('operator.payments.title'), routeName: 'operator-payments', icon: Wallet }]
    : []),
  ...(operatorIdentity.value?.privacy
    ? [{ label: t('analytics.site.title'), routeName: 'operator-analytics', icon: Monitor }]
    : []),
]);
const sidebar = computed<WorkspaceSidebar | undefined>(() =>
  operatorIdentity.value
    ? {
        id: 'operator',
        label: t('operator.title'),
        home: { name: 'operator-console' },
        activeRoute: route.meta.interfaceSettings ? interfaceLink.value.routeName : active.value,
        groups: [
          { key: 'operator', title: t('operator.title'), links: items.value },
          ...(!userId
            ? [
                {
                  key: 'settings',
                  title: t('nav.settings'),
                  links: [interfaceLink.value],
                },
              ]
            : []),
        ],
      }
    : undefined,
);
const pageLabel = computed(() =>
  !operatorIdentity.value
    ? undefined
    : t(
        route.meta.interfaceSettings
          ? 'nav.interfaceSettings'
          : route.name === 'operator-catalog'
            ? 'operator.catalogEditor.title'
            : route.name === 'operator-payments'
              ? 'operator.payments.title'
              : route.name === 'operator-analytics'
                ? 'analytics.site.title'
                : 'operator.registryTitle',
      ),
);

async function signOut(): Promise<void> {
  try {
    await logoutOperator();
  } catch (error) {
    toast.error(resolveErrorMessage(error));
  } finally {
    if (route.name !== 'operator-console') await router.replace({ name: 'operator-console' });
  }
}
</script>

<template>
  <AppPage
    v-if="!userId && signedIn"
    error-kind="access-denied"
  >
    <template #header>
      <AppPageHeader :title="t('operator.title')" />
    </template>
  </AppPage>
  <AppWorkspaceSection
    v-else-if="userId && !connecting && operatorIdentity?.user.id === userId && sidebar"
    main-id="operator-main"
    :items="items"
    :groups="[]"
    :active-route="active"
    :sidebar="sidebar"
    :page-label="pageLabel"
  >
    <RouterView />
  </AppWorkspaceSection>
  <AppContentState
    v-else-if="userId"
    :loading="connecting"
    :error="connecting ? '' : accessError || t('auth.sessionRestoreFailed')"
    retry
    @retry="connect"
  />
  <AppWorkspaceShell
    v-else
    v-model:sidebar-collapsed="sidebarCollapsed"
    :items="items"
    :navigation-owner="operatorIdentity?.user.id"
    :active-route="active"
    :sidebar="sidebar"
    :page-label="pageLabel"
    :fill-page="!operatorIdentity && route.name === 'operator-console'"
    :profile-menu="
      operatorIdentity
        ? {
            label: t('operator.title'),
            identity: operatorIdentity.user.email,
            items: [
              {
                id: 'operator',
                label: t('operator.registryTitle'),
                icon: 'user',
                to: { name: 'operator-console' },
              },
            ],
          }
        : undefined
    "
    :session-action="
      operatorIdentity ? { kind: 'signOut', label: $t('operator.signOut') } : undefined
    "
    @sign-out="signOut"
  >
    <template #header-actions="{ desktop }">
      <WorkspaceShellControls
        v-if="!desktop && operatorIdentity && route.name !== 'operator-console'"
        :show-operations="false"
      />
    </template>
    <RouterView />
  </AppWorkspaceShell>
</template>
