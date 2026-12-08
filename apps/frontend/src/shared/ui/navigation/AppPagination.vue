<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { ChevronLeft, ChevronRight } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';

interface Props {
  label: string;
  mode?: 'offset' | 'pages' | 'cursor';
  nextLabel?: string;
  offset?: number;
  limit?: number;
  total?: number | null;
  hasMore?: boolean;
  page?: number;
  pageCount?: number;
  hasPrev?: boolean;
  hasNext?: boolean;
  rangeLabel?: string;
  loading?: boolean;
  pageSize?: number;
  pageSizeOptions?: readonly number[];
  size?: 's' | 'm';
}

const props = withDefaults(defineProps<Props>(), {
  mode: 'offset',
  nextLabel: undefined,
  offset: 0,
  limit: 20,
  total: null,
  hasMore: false,
  page: 1,
  pageCount: 1,
  hasPrev: false,
  hasNext: false,
  rangeLabel: '',
  loading: false,
  pageSize: undefined,
  pageSizeOptions: undefined,
  size: 'm',
});

const emit = defineEmits<{
  prev: [];
  next: [];
  'update:offset': [value: number];
  'update:page': [value: number];
  'update:pageSize': [value: number];
}>();

const { t } = useI18n();

type PageToken = number | 'gap-left' | 'gap-right';

const safeLimit = computed(() => (props.limit > 0 ? props.limit : 20));
const safeOffset = computed(() => (props.offset > 0 ? props.offset : 0));
const totalPages = computed(() => {
  if (props.mode === 'cursor') return 0;
  if (props.mode === 'pages') return Math.max(1, Math.ceil(props.pageCount));
  if (props.total === null || props.total === undefined) return 0;
  return Math.max(1, Math.ceil(props.total / safeLimit.value));
});
const currentPage = computed(() => {
  if (props.mode === 'pages') return Math.max(1, Math.ceil(props.page));
  return Math.floor(safeOffset.value / safeLimit.value) + 1;
});
const canPrev = computed(() => (props.mode === 'pages' ? props.hasPrev : safeOffset.value > 0));
const canNext = computed(() => {
  if (props.mode === 'pages') return props.hasNext;
  if (props.hasMore) return true;
  return props.total !== null && props.total !== undefined
    ? safeOffset.value + safeLimit.value < props.total
    : false;
});
const rangeText = computed(() => {
  if (props.rangeLabel) return props.rangeLabel;
  if (props.total === null || props.total === undefined || props.total <= 0) return '';
  const from = Math.min(props.total, safeOffset.value + 1);
  const to = Math.min(props.total, safeOffset.value + safeLimit.value);
  return t('common.paginationRange', { from, to, total: props.total });
});
const pageText = computed(() =>
  t('common.paginationPage', { page: currentPage.value, pages: totalPages.value }),
);
const selectablePageSize = computed(
  () =>
    props.pageSize !== undefined &&
    props.mode !== 'cursor' &&
    pageSizeOptions.value.length > 1 &&
    (props.total == null || props.total > Math.min(...(props.pageSizeOptions ?? []))),
);
const visible = computed(() =>
  props.mode === 'cursor'
    ? props.hasMore
    : canPrev.value || canNext.value || totalPages.value > 1 || selectablePageSize.value,
);
const pageTokens = computed<PageToken[]>(() => {
  const count = totalPages.value;
  if (count <= 1) return [];
  if (count <= 7) return Array.from({ length: count }, (_, index) => index + 1);
  const current = currentPage.value;
  const tokens: PageToken[] = [1];
  if (current > 3) tokens.push('gap-left');
  const start = Math.max(2, Math.min(current - 1, count - 4));
  const end = Math.min(count - 1, Math.max(current + 1, 5));
  for (let page = start; page <= end; page += 1) tokens.push(page);
  if (current < count - 2) tokens.push('gap-right');
  tokens.push(count);
  return tokens;
});
const pageSizeOptions = computed(() =>
  (props.pageSizeOptions ?? []).map((value) => ({ value: String(value), label: String(value) })),
);

function goTo(page: number): void {
  const next = Math.max(1, Math.min(totalPages.value || page, page));
  if (next === currentPage.value) return;
  if (props.mode === 'pages') emit('update:page', next);
  else emit('update:offset', (next - 1) * safeLimit.value);
}

function selectPageSize(value: string | string[] | number): void {
  const parsed = Number(Array.isArray(value) ? value[0] : value);
  if (Number.isFinite(parsed) && parsed > 0) emit('update:pageSize', parsed);
}
</script>

<template>
  <nav
    v-if="visible"
    class="app-pagination"
    :class="`app-pagination--${size}`"
    :aria-label="label"
    :aria-busy="loading ? 'true' : undefined"
  >
    <div class="app-pagination__meta">
      <slot name="start" />
      <AppDropdown
        v-if="selectablePageSize"
        class="app-pagination__page-size"
        :model-value="String(pageSize)"
        :label="t('common.pageSize')"
        :options="pageSizeOptions"
        size="s"
        :disabled="loading"
        @update:model-value="selectPageSize"
      />
      <span
        v-if="rangeText"
        class="app-pagination__range"
      >
        {{ rangeText }}
      </span>
    </div>

    <div class="app-pagination__controls">
      <AppButton
        v-if="mode === 'cursor'"
        variant="secondary"
        :loading="loading"
        @click="emit('next')"
      >
        {{ nextLabel ?? t('common.next') }}
      </AppButton>
      <template v-else>
        <AppIconButton
          :label="t('common.previous')"
          :disabled="loading || !canPrev"
          @click="emit('prev')"
        >
          <ChevronLeft
            :size="18"
            aria-hidden="true"
          />
        </AppIconButton>

        <div
          v-if="pageTokens.length > 0"
          class="app-pagination__pages"
        >
          <template
            v-for="token in pageTokens"
            :key="String(token)"
          >
            <span
              v-if="token === 'gap-left' || token === 'gap-right'"
              class="app-pagination__gap"
              aria-hidden="true"
            >
              …
            </span>
            <AppButton
              v-else
              size="xs"
              :variant="token === currentPage ? 'soft' : 'ghost'"
              :aria-current="token === currentPage ? 'page' : undefined"
              :disabled="loading"
              @click="goTo(Number(token))"
            >
              {{ token }}
            </AppButton>
          </template>
        </div>

        <span
          v-if="pageTokens.length > 0"
          class="app-pagination__compact"
        >
          {{ pageText }}
        </span>
        <span
          v-else-if="mode === 'pages'"
          class="app-pagination__count"
        >
          {{ pageText }}
        </span>

        <AppIconButton
          :label="t('common.next')"
          :disabled="loading || !canNext"
          @click="emit('next')"
        >
          <ChevronRight
            :size="18"
            aria-hidden="true"
          />
        </AppIconButton>
      </template>
    </div>
  </nav>
</template>

<style scoped>
.app-pagination {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-12);
  min-width: 0;
  margin-top: var(--space-16);
}

.app-pagination__meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-10);
  min-width: 0;
}

.app-pagination__page-size {
  width: auto;
  min-width: 108px;
}

.app-pagination__range,
.app-pagination__compact,
.app-pagination__count {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  transition: var(--theme-transition);
}

.app-pagination__controls {
  display: flex;
  align-items: center;
  gap: var(--space-4);
  margin-left: auto;
}

.app-pagination__pages {
  display: flex;
  align-items: center;
  gap: var(--space-2);
}

.app-pagination__gap {
  display: inline-grid;
  place-items: center;
  min-width: var(--space-20);
  color: var(--text-3);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.app-pagination__compact {
  display: none;
  padding: 0 var(--space-4);
  white-space: nowrap;
}

@media (max-width: 520px) {
  .app-pagination {
    justify-content: flex-start;
  }

  .app-pagination__controls {
    margin-left: 0;
  }

  .app-pagination__pages {
    display: none;
  }

  .app-pagination__compact {
    display: inline;
  }
}
</style>
