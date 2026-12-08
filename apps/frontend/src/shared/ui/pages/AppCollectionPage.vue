<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import type { AppPageWidth } from '@/shared/ui/pages/AppPage.vue';
import type { Breadcrumb } from '@/shared/navigation/breadcrumbs';

interface Props {
  title: string;
  description?: string;
  width?: AppPageWidth;
  icon?: string;
  headingLevel?: 1 | 2;
  titleClass?: string;
  backTo?: RouteLocationRaw;
  breadcrumbs?: readonly Breadcrumb[];
  loading?: boolean;
  loadingVariant?: 'text' | 'card' | 'list' | 'table';
  loadingLines?: number;
  loadingRows?: number;
  loadingColumns?: number;
  error?: string | null;
  accessDenied?: boolean;
  accessDeniedMessage?: string;
  empty?: string | null;
  emptyDescription?: string;
  searchActive?: boolean;
  searchEmpty?: string | null;
  mode?: 'offset' | 'pages';
  offset?: number;
  limit?: number;
  total?: number | null;
  hasMore?: boolean;
  page?: number;
  pageCount?: number;
  hasPrev?: boolean;
  hasNext?: boolean;
  pageSize?: number;
  pageSizeOptions?: readonly number[];
  rangeLabel?: string;
  paginationLabel?: string;
  showPagination?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
  description: undefined,
  width: 'standard',
  icon: undefined,
  headingLevel: 1,
  titleClass: undefined,
  backTo: undefined,
  breadcrumbs: undefined,
  loading: false,
  loadingVariant: 'list',
  loadingLines: 5,
  loadingRows: 5,
  loadingColumns: 4,
  error: null,
  accessDenied: false,
  accessDeniedMessage: undefined,
  empty: null,
  emptyDescription: undefined,
  searchActive: false,
  searchEmpty: null,
  mode: 'offset',
  offset: 0,
  limit: 20,
  total: null,
  hasMore: false,
  page: 1,
  pageCount: 1,
  hasPrev: false,
  hasNext: false,
  pageSize: undefined,
  pageSizeOptions: undefined,
  rangeLabel: '',
  paginationLabel: undefined,
  showPagination: true,
});

const emit = defineEmits<{
  retry: [];
  'clear-search': [];
  prev: [];
  next: [];
  'update:offset': [value: number];
  'update:page': [value: number];
  'update:pageSize': [value: number];
}>();

const { t } = useI18n();
const isSearchEmpty = computed(
  () => props.searchActive && props.searchEmpty !== null && props.searchEmpty !== '',
);
const emptyTitle = computed(() => (isSearchEmpty.value ? props.searchEmpty : props.empty));
</script>

<template>
  <AppPage
    class="app-collection-page"
    :width="props.width"
  >
    <template #header>
      <AppPageHeader
        :title="props.title"
        :description="props.description"
        :icon="props.icon"
        :heading-level="props.headingLevel"
        :title-class="props.titleClass"
        :back-to="props.backTo"
        :breadcrumbs="props.breadcrumbs"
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
          v-if="$slots['header-actions']"
          #actions
        >
          <slot name="header-actions" />
        </template>
      </AppPageHeader>
    </template>

    <div
      v-if="$slots.toolbar"
      class="app-collection-page__toolbar"
    >
      <slot name="toolbar" />
    </div>
    <div
      v-if="$slots.bulk"
      class="app-collection-page__bulk"
    >
      <slot name="bulk" />
    </div>

    <div
      v-if="props.loading"
      class="app-collection-page__state"
      role="status"
      :aria-label="t('common.loading')"
    >
      <slot name="loading">
        <AppSkeleton
          :variant="props.loadingVariant"
          :lines="props.loadingLines"
          :rows="props.loadingRows"
          :columns="props.loadingColumns"
        />
      </slot>
    </div>
    <AppErrorState
      v-else-if="props.accessDenied"
      :title="t('common.accessDeniedTitle')"
      :message="props.accessDeniedMessage"
    />
    <AppErrorState
      v-else-if="props.error"
      :message="props.error"
    >
      <slot name="error">
        <AppButton
          variant="secondary"
          @click="emit('retry')"
        >
          {{ t('common.retry') }}
        </AppButton>
      </slot>
    </AppErrorState>
    <AppEmptyState
      v-else-if="emptyTitle"
      :title="emptyTitle"
      :description="isSearchEmpty ? undefined : props.emptyDescription"
    >
      <slot
        v-if="isSearchEmpty"
        name="search-empty-action"
      >
        <AppButton
          variant="soft"
          @click="emit('clear-search')"
        >
          {{ t('common.clear') }}
        </AppButton>
      </slot>
      <slot
        v-else
        name="empty-action"
      />
    </AppEmptyState>
    <div
      v-else
      class="app-collection-page__content"
    >
      <slot />
    </div>

    <AppPagination
      v-if="props.showPagination"
      :mode="props.mode"
      :offset="props.offset"
      :limit="props.limit"
      :total="props.total"
      :has-more="props.hasMore"
      :page="props.page"
      :page-count="props.pageCount"
      :has-prev="props.hasPrev"
      :has-next="props.hasNext"
      :page-size="props.pageSize"
      :page-size-options="props.pageSizeOptions"
      :range-label="props.rangeLabel"
      :loading="props.loading"
      :label="props.paginationLabel ?? t('common.pagination')"
      @prev="emit('prev')"
      @next="emit('next')"
      @update:offset="emit('update:offset', $event)"
      @update:page="emit('update:page', $event)"
      @update:page-size="emit('update:pageSize', $event)"
    >
      <template
        v-if="$slots['pagination-start']"
        #start
      >
        <slot name="pagination-start" />
      </template>
    </AppPagination>
  </AppPage>
</template>

<style scoped>
.app-collection-page__toolbar,
.app-collection-page__bulk,
.app-collection-page__state,
.app-collection-page__content {
  min-width: 0;
}

.app-collection-page__bulk {
  position: sticky;
  top: 0;
  z-index: 2;
}
</style>
