<script setup lang="ts">
import { computed } from 'vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { useEducationFeedback } from './resources';
import { useEducationNavigation } from './secondaryNavigation';
import { RouterView, useRoute, type RouteLocationRaw } from 'vue-router';
import AppWorkspaceSection from '@/app/layouts/AppWorkspaceSection.vue';
import type { WorkspaceSidebar } from '@/app/layouts/AppWorkspaceSidebar.vue';
import { type MenuGroup, type MenuLink } from '@/app/layouts/appNavigationLinks';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
const { stateError } = useEducationFeedback();

const props = defineProps<{
  mainId: string;
  sidebarId: 'parent' | 'student';
  home: RouteLocationRaw;
  items: MenuLink[];
  groups: MenuGroup[];
  activeRoute: string;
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
  contextReady: boolean;
}>();

defineEmits<{ select: [value: string]; retry: [] }>();

const route = useRoute();
const { blockedPage, retryContext } = useEducationNavigation();
const sidebar = computed<WorkspaceSidebar>(() => {
  return {
    id: props.sidebarId,
    label: props.label,
    home: props.home,
    activeRoute: props.activeRoute,
    groups: [{ key: 'main', title: props.label, links: props.items }, ...props.groups].filter(
      (group) => group.links.length,
    ),
  };
});
</script>

<template>
  <AppWorkspaceSection
    :main-id="mainId"
    :items="items"
    :active-route="activeRoute"
    :groups="groups"
    :sidebar="sidebar"
  >
    <template #header-actions>
      <slot name="header-actions" />
    </template>
    <template
      v-if="!route.meta.interfaceSettings && (identity || selector?.options.length || contextReady)"
      #page-context
    >
      <AppToolbar
        v-if="identity || selector?.options.length || $slots.actions"
        :label="label"
      >
        <template
          v-if="identity"
          #start
        >
          <span class="app-secondary-text">{{ identity }}</span>
        </template>
        <template
          v-if="selector?.options.length"
          #filters
        >
          <AppDropdown
            :id="selector.id"
            class="education-portal-selector"
            :model-value="selector.value"
            :options="selector.options"
            :label="selector.label"
            @update:model-value="(value) => $emit('select', String(value))"
          />
        </template>
        <template
          v-if="$slots.actions"
          #actions
        >
          <slot name="actions" />
        </template>
      </AppToolbar>
      <AppContentState
        v-if="contextReady && (loading || error)"
        :loading="loading"
        v-bind="stateError(error)"
        compact
        retry
        @retry="$emit('retry')"
      />
      <slot name="notices" />
      <slot name="context" />
    </template>
    <RouterView v-if="route.meta.interfaceSettings" />
    <AppPage
      v-else-if="contextReady && blockedPage"
      v-bind="blockedPage"
      @retry="retryContext"
    >
      <template #header>
        <AppPageHeader :title="label" />
      </template>
    </AppPage>
    <slot v-else-if="contextReady" />
    <AppPage v-else>
      <template #header>
        <AppPageHeader :title="label">
          <template
            v-if="!identity && !selector?.options.length && $slots.actions"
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
      >
        <slot />
      </AppContentState>
    </AppPage>
  </AppWorkspaceSection>
</template>

<style scoped>
.education-portal-selector {
  max-inline-size: 560px;
}
</style>
