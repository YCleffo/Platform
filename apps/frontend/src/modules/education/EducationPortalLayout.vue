<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { useEducationFeedback } from './resources';
import { RouterView, useRoute } from 'vue-router';
import AppWorkspaceShell from '@/app/layouts/AppWorkspaceShell.vue';
import type { MenuGroup, MenuLink } from '@/app/layouts/appNavigationLinks';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import WorkspaceShellControls from '@/modules/workspace/WorkspaceShellControls.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import { useEducationI18n } from './i18n';
const { stateError } = useEducationFeedback();

defineProps<{
  mainId: string;
  items: MenuLink[];
  groups: MenuGroup[];
  activeRoute: string;
  tabs: AppTabItem[];
  label: string;
  identity?: string | null;
  loading?: boolean;
  error?: unknown;
  selector?: {
    id: string;
    label: string;
    value: string;
    options: { value: string; label: string }[];
  };
  shortcuts?: AppTabItem[];
}>();

defineEmits<{ select: [value: string]; retry: [] }>();

const { t } = useEducationI18n();
const auth = useAdminAuthStore();
const route = useRoute();
</script>

<template>
  <AppWorkspaceShell
    class="education-shell"
    :main-id="mainId"
    :items="items"
    :active-route="activeRoute"
    :groups="groups"
    :session-action="{ kind: 'signOut' }"
    show-core-profile
    wrap-actions
    @sign-out="auth.logout()"
  >
    <template #header-context="{ desktop }">
      <AppTabs
        v-if="desktop && tabs.length"
        class="education-portal-tabs"
        :model-value="activeRoute"
        :items="tabs"
        :label="label"
        size="s"
      />
    </template>
    <template #header-actions="{ desktop }">
      <WorkspaceShellControls
        :show-operations="false"
        compact
      />
      <slot name="header-actions" />
      <AppIconButton
        v-if="desktop"
        icon="transfer-horizontal"
        :label="t('education.changeContext')"
        :to="{ name: 'education-contexts' }"
      />
    </template>
    <template #default="{ desktop }">
      <RouterView v-if="route.meta.interfaceSettings" />
      <AppPage
        v-else
        as="div"
        width="full"
        :contained-body="
          route.meta.parentSection === 'messages' ||
          route.meta.parentSection === 'notifications' ||
          route.meta.studentNavigation === 'education-student-messages' ||
          route.name === 'education-student-notifications'
        "
      >
        <template #header>
          <AppPageHeader
            :title="label"
            :heading-level="2"
            size="m"
          >
            <template
              v-if="identity"
              #meta
            >
              <p class="app-secondary-text">{{ identity }}</p>
            </template>
            <template
              v-if="$slots.actions"
              #actions
            >
              <slot name="actions" />
            </template>
          </AppPageHeader>
        </template>
        <AppContentState
          :loading="loading"
          v-bind="stateError(error)"
          retry
          @retry="$emit('retry')"
        />
        <slot name="notices" />
        <AppDropdown
          v-if="selector?.options.length"
          :id="selector.id"
          class="education-portal-selector"
          :model-value="selector.value"
          :options="selector.options"
          :label="selector.label"
          @update:model-value="(value) => $emit('select', String(value))"
        />
        <slot name="context" />
        <AppTabs
          v-if="!desktop && shortcuts?.length"
          class="education-portal-shortcuts"
          :model-value="activeRoute"
          :items="shortcuts"
          :label="label"
          size="s"
        />
        <slot />
      </AppPage>
    </template>
  </AppWorkspaceShell>
</template>

<style scoped>
.education-portal-tabs {
  min-inline-size: 0;
  max-inline-size: 100%;
}
.education-portal-selector {
  max-inline-size: 560px;
}
</style>
