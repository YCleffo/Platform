<script setup lang="ts">
import { computed } from 'vue';
import { RouterView, useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import AppWorkspaceShell from '@/app/layouts/AppWorkspaceShell.vue';
import type { WorkspaceSidebar } from '@/app/layouts/AppWorkspaceSidebar.vue';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { LayoutGrid, Tag } from '@/shared/ui/icons';
import { activeNavigationRoute } from '@/shared/navigation/activeRoute';
import WorkspaceShellControls from '@/modules/workspace/WorkspaceShellControls.vue';
import { logoutOperator, operatorIdentity } from './session';
import { useOperatorPreference } from './useOperatorPreference';

const { t } = useI18n();
const route = useRoute();
const router = useRouter();
const toast = useToast();
const { value: sidebarCollapsed } = useOperatorPreference(
  () => 'shell.operator.sidebar.collapsed',
  (value) => value === true,
);
const active = computed(() => activeNavigationRoute(route));
const items = computed(() => [
  { label: t('operator.registryTitle'), routeName: 'operator-console', icon: LayoutGrid },
  ...(operatorIdentity.value?.catalog
    ? [{ label: t('operator.catalog'), routeName: 'operator-catalog', icon: Tag }]
    : []),
]);
const sidebar = computed<WorkspaceSidebar | undefined>(() =>
  operatorIdentity.value
    ? {
        id: 'operator',
        label: t('operator.title'),
        home: { name: 'operator-console' },
        groups: [{ key: 'operator', title: t('operator.title'), links: items.value }],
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
  <AppWorkspaceShell
    v-model:sidebar-collapsed="sidebarCollapsed"
    :items="items"
    :navigation-owner="operatorIdentity?.user.id"
    :active-route="active"
    :sidebar="sidebar"
    :page-label="pageLabel"
    :compact-content="!!sidebar"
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
        v-if="!desktop && operatorIdentity?.catalog && route.name === 'operator-catalog'"
        :show-operations="false"
      />
    </template>
    <RouterView />
  </AppWorkspaceShell>
</template>
