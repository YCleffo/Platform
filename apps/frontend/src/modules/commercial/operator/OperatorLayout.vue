<script setup lang="ts">
import { computed } from 'vue';
import { RouterView, useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import AppWorkspaceShell from '@/app/layouts/AppWorkspaceShell.vue';
import type { WorkspaceSidebar } from '@/app/layouts/AppWorkspaceSidebar.vue';
import AppShellPreferences from '@/app/layouts/AppShellPreferences.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { LayoutGrid, Tag } from '@/shared/ui/icons';
import { activeNavigationRoute } from '@/shared/navigation/activeRoute';
import { logoutOperator, operatorIdentity } from './session';

const { t } = useI18n();
const route = useRoute();
const router = useRouter();
const toast = useToast();
const active = computed(() => activeNavigationRoute(route));
const items = computed(() => [
  { label: t('operator.title'), routeName: 'operator-console', icon: LayoutGrid },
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
    : t(route.name === 'operator-catalog' ? 'operator.catalogEditor.title' : 'operator.title'),
);

async function signOut(): Promise<void> {
  try {
    await logoutOperator();
  } catch (error) {
    toast.error(resolveErrorMessage(error));
  } finally {
    if (route.name === 'operator-catalog') await router.replace({ name: 'operator-console' });
  }
}
</script>

<template>
  <AppWorkspaceShell
    :items="items"
    :active-route="active"
    :sidebar="sidebar"
    :page-label="pageLabel"
    :compact-content="!!sidebar"
    :fill-page="!operatorIdentity && route.name === 'operator-console'"
  >
    <template #header-actions="{ desktop }">
      <template v-if="desktop">
        <AppShellPreferences />
        <AppIconButton
          v-if="operatorIdentity"
          icon="logout"
          :label="$t('operator.signOut')"
          @click="signOut"
        />
      </template>
    </template>
    <template
      v-if="operatorIdentity"
      #menu-footer="{ close }"
    >
      <AppButton
        block
        variant="secondary"
        leading-icon="logout"
        @click="
          close();
          signOut();
        "
      >
        {{ $t('operator.signOut') }}
      </AppButton>
    </template>
    <RouterView />
  </AppWorkspaceShell>
</template>
