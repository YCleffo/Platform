<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import type { AppPageWidth } from '@/shared/ui/pages/AppPage.vue';
import AppMetadataList from '@/shared/ui/surfaces/AppMetadataList.vue';
import type { AppMetadataItem } from '@/shared/ui/surfaces/AppMetadataList.vue';
import type { Breadcrumb } from '@/shared/navigation/breadcrumbs';

interface Props {
  title: string;
  description?: string;
  width?: AppPageWidth;
  icon?: string;
  headingLevel?: 1 | 2;
  backTo?: RouteLocationRaw;
  breadcrumbs?: readonly Breadcrumb[];
  loading?: boolean;
  error?: string | null;
  notFound?: boolean;
  notFoundMessage?: string;
  accessDenied?: boolean;
  accessDeniedMessage?: string;
  metadata?: readonly AppMetadataItem[];
  metadataTitle?: string;
  tabs?: readonly AppTabItem[];
  activeTab?: string;
  tabsLabel?: string;
  titleClass?: string;
}

const props = withDefaults(defineProps<Props>(), {
  description: undefined,
  width: 'standard',
  icon: undefined,
  headingLevel: 1,
  backTo: undefined,
  breadcrumbs: undefined,
  loading: false,
  error: null,
  notFound: false,
  notFoundMessage: undefined,
  accessDenied: false,
  accessDeniedMessage: undefined,
  metadata: undefined,
  metadataTitle: undefined,
  tabs: undefined,
  activeTab: '',
  tabsLabel: undefined,
  titleClass: undefined,
});

const emit = defineEmits<{ retry: [] }>();
const { t } = useI18n();
</script>

<template>
  <AppPage
    class="app-entity-page"
    :width="props.width"
  >
    <template #header>
      <AppPageHeader
        :title="props.title"
        :description="props.description"
        :icon="props.icon"
        :heading-level="props.headingLevel"
        :back-to="props.backTo"
        :breadcrumbs="props.breadcrumbs"
        :title-class="props.titleClass"
      >
        <template
          v-if="$slots.status"
          #status
        >
          <slot name="status" />
        </template>
        <template
          v-if="$slots.meta"
          #meta
        >
          <slot name="meta" />
        </template>
        <template
          v-if="$slots.actions"
          #actions
        >
          <slot name="actions" />
        </template>
        <template
          v-if="$slots.menu"
          #menu
        >
          <slot name="menu" />
        </template>
      </AppPageHeader>
    </template>

    <AppTabs
      v-if="props.tabs && props.tabs.length > 0"
      :model-value="props.activeTab"
      :items="props.tabs"
      :label="props.tabsLabel ?? props.title"
      class="app-entity-page__tabs"
    />
    <slot
      v-else-if="$slots.tabs"
      name="tabs"
    />

    <div
      v-if="props.loading"
      class="app-entity-page__state"
      role="status"
      :aria-label="t('common.loading')"
    >
      <slot name="loading">
        <AppSkeleton
          variant="card"
          :lines="4"
        />
      </slot>
    </div>
    <AppErrorState
      v-else-if="props.notFound"
      :title="t('common.notFoundTitle')"
      :message="props.notFoundMessage"
    >
      <AppButton
        v-if="props.backTo"
        variant="secondary"
        :to="props.backTo"
      >
        {{ t('common.back') }}
      </AppButton>
    </AppErrorState>
    <AppErrorState
      v-else-if="props.accessDenied"
      :title="t('common.accessDeniedTitle')"
      :message="props.accessDeniedMessage"
    />
    <AppErrorState
      v-else-if="props.error"
      :message="props.error"
    >
      <AppButton
        variant="secondary"
        @click="emit('retry')"
      >
        {{ t('common.retry') }}
      </AppButton>
    </AppErrorState>
    <div
      v-else
      class="app-entity-page__layout"
    >
      <div class="app-entity-page__main">
        <AppPageSection
          v-if="props.metadata && props.metadata.length > 0"
          :title="props.metadataTitle"
        >
          <AppMetadataList :items="props.metadata" />
        </AppPageSection>
        <slot />
      </div>
      <aside
        v-if="$slots.aside"
        class="app-entity-page__aside"
      >
        <slot name="aside" />
      </aside>
    </div>
  </AppPage>
</template>

<style scoped>
.app-entity-page__tabs {
  min-width: 0;
}

.app-entity-page__state {
  min-width: 0;
}

.app-entity-page__layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-20);
  align-items: start;
  min-width: 0;
}

.app-entity-page__main,
.app-entity-page__aside {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-20);
  min-width: 0;
}

@media (min-width: 1024px) {
  .app-entity-page__layout:has(.app-entity-page__aside) {
    grid-template-columns: minmax(0, 1.6fr) minmax(280px, 1fr);
  }
}
</style>
