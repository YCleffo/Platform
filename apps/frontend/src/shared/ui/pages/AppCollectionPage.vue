<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import type { AppErrorKind } from '@/shared/ui/feedback/AppErrorState.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import type { AppPageWidth } from '@/shared/ui/pages/AppPage.vue';
import type { Breadcrumb } from '@/shared/navigation/breadcrumbs';

interface Props {
  title: string;
  width?: AppPageWidth;
  icon?: string;
  headingLevel?: 1 | 2;
  headerSize?: 'm' | 'l';
  headerVisuallyHidden?: boolean;
  titleVisuallyHidden?: boolean;
  titleClass?: string;
  backTo?: RouteLocationRaw;
  backLabel?: string;
  breadcrumbs?: readonly Breadcrumb[];
  loading?: boolean;
  loadingVariant?: 'text' | 'card' | 'list' | 'table';
  loadingLines?: number;
  loadingRows?: number;
  loadingColumns?: number;
  error?: string | null;
  errorKind?: AppErrorKind;
  accessDenied?: boolean;
  accessDeniedMessage?: string;
  empty?: string | null;
  emptyDescription?: string;
  searchActive?: boolean;
  searchEmpty?: string | null;
  mode?: 'offset' | 'pages' | 'cursor';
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
  paginationNextLabel?: string;
  paginationLoading?: boolean;
  showPagination?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
  width: 'standard',
  icon: undefined,
  headingLevel: 1,
  headerSize: 'l',
  headerVisuallyHidden: false,
  titleVisuallyHidden: false,
  titleClass: undefined,
  backTo: undefined,
  backLabel: undefined,
  breadcrumbs: undefined,
  loading: false,
  loadingVariant: 'list',
  loadingLines: 5,
  loadingRows: 5,
  loadingColumns: 4,
  error: null,
  errorKind: undefined,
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
  paginationNextLabel: undefined,
  paginationLoading: false,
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
const isSearchEmpty = computed(() => props.searchActive && Boolean(props.searchEmpty));
const emptyTitle = computed(() => (isSearchEmpty.value ? props.searchEmpty : props.empty));
const errorKind = computed(() => (props.accessDenied ? 'access-denied' : props.errorKind));
</script>

<template>
  <AppPage
    class="app-collection-page"
    :width="props.width"
    :header-visually-hidden="props.headerVisuallyHidden"
    :loading="props.loading"
    :loading-variant="props.loadingVariant"
    :loading-lines="props.loadingLines"
    :loading-rows="props.loadingRows"
    :loading-columns="props.loadingColumns"
    :error="props.accessDenied ? props.accessDeniedMessage : props.error"
    :error-kind="errorKind"
    :empty="emptyTitle"
    :empty-description="isSearchEmpty ? undefined : props.emptyDescription"
    @retry="emit('retry')"
  >
    <template #header="{ blocked }">
      <AppPageHeader
        :title="props.title"
        :icon="props.icon"
        :heading-level="props.headingLevel"
        :size="props.headerSize"
        :title-class="props.titleClass"
        :title-visually-hidden="props.titleVisuallyHidden"
        :back-to="props.backTo"
        :back-label="props.backLabel"
        :breadcrumbs="props.breadcrumbs"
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
          v-if="$slots['header-actions'] && !blocked"
          #actions
        >
          <slot name="header-actions" />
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
      v-if="$slots.navigation"
      #navigation
    >
      <slot name="navigation" />
    </template>
    <template
      v-if="$slots.toolbar"
      #toolbar
    >
      <slot name="toolbar" />
    </template>
    <template
      v-if="$slots.loading"
      #loading
    >
      <slot name="loading" />
    </template>
    <template
      v-if="$slots.error"
      #error
    >
      <slot name="error" />
    </template>
    <template #empty-action>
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
    </template>
    <div
      v-if="$slots.bulk"
      class="app-collection-page__bulk"
    >
      <slot name="bulk" />
    </div>
    <slot />
    <template
      v-if="$slots.overlays"
      #overlays
    >
      <slot name="overlays" />
    </template>

    <template
      v-if="props.showPagination && !props.error && !errorKind"
      #footer
    >
      <AppPagination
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
        :loading="props.loading || props.paginationLoading"
        :label="props.paginationLabel ?? t('common.pagination')"
        :next-label="props.paginationNextLabel"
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
    </template>
  </AppPage>
</template>

<style scoped>
.app-collection-page__bulk {
  min-width: 0;
  position: sticky;
  top: 0;
  z-index: 2;
}
</style>
