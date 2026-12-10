<script setup lang="ts">
import { computed } from 'vue';
import type { AppErrorKind } from '@/shared/ui/feedback/AppErrorState.vue';
import type { RouteLocationRaw } from 'vue-router';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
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
  width?: AppPageWidth;
  icon?: string;
  headingLevel?: 1 | 2;
  headerSize?: 'm' | 'l';
  backTo?: RouteLocationRaw;
  backLabel?: string;
  breadcrumbs?: readonly Breadcrumb[];
  loading?: boolean;
  error?: string | null;
  errorKind?: AppErrorKind;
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
  width: 'standard',
  icon: undefined,
  headingLevel: 1,
  headerSize: 'l',
  backTo: undefined,
  backLabel: undefined,
  breadcrumbs: undefined,
  loading: false,
  error: null,
  errorKind: undefined,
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

const emit = defineEmits<{ retry: []; 'update:active-tab': [value: string] }>();
const { t } = useI18n();
const errorKind = computed(() =>
  props.accessDenied ? 'access-denied' : props.notFound ? 'not-found' : props.errorKind,
);
const message = computed(() =>
  props.accessDenied
    ? props.accessDeniedMessage
    : props.notFound
      ? props.notFoundMessage
      : props.error,
);
</script>

<template>
  <AppPage
    class="app-entity-page"
    :width="props.width"
    :loading="props.loading"
    :loading-lines="4"
    :error="message"
    :error-kind="errorKind"
    @retry="emit('retry')"
  >
    <template #header="{ blocked }">
      <AppPageHeader
        :title="props.title"
        :icon="props.icon"
        :heading-level="props.headingLevel"
        :size="props.headerSize"
        :back-to="props.backTo"
        :back-label="props.backLabel"
        :breadcrumbs="props.breadcrumbs"
        :title-class="props.titleClass"
      >
        <template
          v-if="$slots.description && !blocked"
          #description
        >
          <slot name="description" />
        </template>
        <template
          v-if="$slots.status && !blocked"
          #status
        >
          <slot name="status" />
        </template>
        <template
          v-if="$slots.meta && !blocked"
          #meta
        >
          <slot name="meta" />
        </template>
        <template
          v-if="$slots.actions && !blocked"
          #actions
        >
          <slot name="actions" />
        </template>
        <template
          v-if="$slots.menu && !blocked"
          #menu
        >
          <slot name="menu" />
        </template>
      </AppPageHeader>
    </template>

    <template
      v-if="props.tabs?.length || $slots.tabs"
      #navigation
    >
      <AppTabs
        v-if="props.tabs?.length"
        :model-value="props.activeTab"
        :items="props.tabs"
        :label="props.tabsLabel ?? props.title"
        @update:model-value="emit('update:active-tab', $event)"
      />
      <slot
        v-else
        name="tabs"
      />
    </template>
    <template
      v-if="$slots.toolbar"
      #toolbar
    >
      <slot name="toolbar" />
    </template>
    <template
      v-if="$slots.overlays"
      #overlays
    >
      <slot name="overlays" />
    </template>
    <template
      v-if="$slots.loading"
      #loading
    >
      <slot name="loading" />
    </template>
    <template
      v-if="errorKind === 'not-found' && ($slots['not-found-action'] || props.backTo)"
      #error
    >
      <slot name="not-found-action">
        <AppButton
          v-if="props.backTo"
          variant="secondary"
          :to="props.backTo"
        >
          {{ props.backLabel ?? t('common.back') }}
        </AppButton>
      </slot>
    </template>
    <div class="app-entity-page__layout">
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
.app-entity-page__layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--gap-blocks);
  align-items: start;
  min-width: 0;
}

.app-entity-page__main,
.app-entity-page__aside {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--gap-blocks);
  min-width: 0;
}

@media (min-width: 1024px) {
  .app-entity-page__layout:has(.app-entity-page__aside) {
    grid-template-columns: minmax(0, 1.6fr) minmax(280px, 1fr);
  }
}
</style>
