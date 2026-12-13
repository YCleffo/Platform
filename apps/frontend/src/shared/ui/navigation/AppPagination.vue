<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { ChevronLeft, ChevronRight } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppPaginationPosition from './AppPaginationPosition.vue';
import { paginationState, type PaginationOptions } from './pagination';
import { useOverflowMotion } from '@/shared/composables/useOverflowMotion';

interface Props extends PaginationOptions {
  label: string;
  nextLabel?: string;
  loading?: boolean;
  showPageSizeLabel?: boolean;
  stretchControls?: boolean;
  size?: 's' | 'm';
  variant?: 'footer' | 'toolbar';
  showNavigation?: boolean;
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
  loading: false,
  pageSize: undefined,
  pageSizeOptions: undefined,
  size: 'm',
  variant: 'footer',
  showNavigation: true,
});

const emit = defineEmits<{
  next: [];
  'update:offset': [value: number];
  'update:page': [value: number];
  'update:pageSize': [value: number];
}>();

const { t, n } = useI18n();
const toolbar = computed(() => props.variant === 'toolbar');
const regions = computed(() => (toolbar.value ? ['controls', 'meta'] : ['meta', 'controls']));
const root = ref<HTMLElement | null>(null);
useOverflowMotion(
  () => root.value,
  () => !toolbar.value,
);

type PageToken = number | 'gap-left' | 'gap-right';

const pagination = computed(() => paginationState(props));
const totalPages = computed(() => pagination.value.totalPages);
const currentPage = computed(() => pagination.value.currentPage);
const outOfRange = computed(() => totalPages.value > 0 && currentPage.value > totalPages.value);
const rangeText = computed(() => {
  if (props.total == null || props.total <= 0 || outOfRange.value || !pagination.value.showControls)
    return '';
  const { safeOffset, safeLimit } = pagination.value;
  const from = Math.min(props.total, safeOffset + 1);
  const to = Math.min(props.total, safeOffset + safeLimit);
  return t('common.paginationRange', { from: n(from), to: n(to), total: n(props.total) });
});
const pageText = computed(() =>
  t('common.paginationPage', { page: n(currentPage.value), pages: n(totalPages.value) }),
);
const canJump = computed(() => props.showNavigation && totalPages.value > 1);
const positionText = computed(() => {
  if (outOfRange.value) return '—';
  if (!toolbar.value) return rangeText.value || pageText.value;
  if (!totalPages.value) return n(currentPage.value);
  return `${n(currentPage.value)} / ${n(totalPages.value)}`;
});
const selectablePageSize = computed(() => pagination.value.selectablePageSize);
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
  if (
    props.loading ||
    !props.showNavigation ||
    !Number.isSafeInteger(page) ||
    page < 1 ||
    page > totalPages.value ||
    page === currentPage.value
  )
    return;
  if (props.mode === 'pages') emit('update:page', page);
  else {
    const offset = (page - 1) * pagination.value.safeLimit;
    if (Number.isSafeInteger(offset)) emit('update:offset', offset);
  }
}

function step(direction: -1 | 1): void {
  const { canPrev, canNext, safeOffset, safeLimit, nextPageOffset } = pagination.value;
  if (props.loading || !props.showNavigation || !(direction < 0 ? canPrev : canNext)) {
    return;
  }
  if (outOfRange.value && direction < 0) {
    goTo(totalPages.value);
    return;
  }
  if (props.mode === 'pages') {
    goTo(currentPage.value + direction);
    return;
  }
  const offset = direction < 0 ? Math.max(0, safeOffset - safeLimit) : nextPageOffset;
  if (offset !== null) emit('update:offset', offset);
}

function selectPageSize(value: string | string[] | number): void {
  if (props.loading || !selectablePageSize.value) return;
  const parsed = Number(Array.isArray(value) ? value[0] : value);
  if (
    Number.isSafeInteger(parsed) &&
    parsed > 0 &&
    parsed !== props.pageSize &&
    props.pageSizeOptions?.includes(parsed)
  )
    emit('update:pageSize', parsed);
}
</script>

<template>
  <nav
    v-if="pagination.visible"
    ref="root"
    class="app-pagination"
    :class="[
      `app-pagination--${size}`,
      { 'app-pagination--toolbar': toolbar, 'app-pagination--stretch': stretchControls },
    ]"
    :aria-label="label"
    :aria-busy="loading ? 'true' : undefined"
  >
    <template
      v-for="region in regions"
      :key="region"
    >
      <div
        v-if="region === 'meta' && (selectablePageSize || (!toolbar && rangeText) || $slots.start)"
        class="app-pagination__meta"
      >
        <slot name="start" />
        <span
          v-if="selectablePageSize && showPageSizeLabel"
          class="app-pagination__size-label"
          aria-hidden="true"
        >
          {{ t('common.pageSize') }}
        </span>
        <AppDropdown
          v-if="selectablePageSize"
          :model-value="String(pageSize)"
          :label="t('common.pageSize')"
          :tooltip="t('common.pageSize')"
          :options="pageSizeOptions"
          :size="toolbar ? 'm' : 's'"
          fit="content"
          :disabled="loading"
          @update:model-value="selectPageSize"
        />
        <AppPaginationPosition
          v-if="rangeText && !toolbar"
          :text="rangeText"
          :page="currentPage"
          :page-count="canJump ? totalPages : undefined"
          :loading="loading"
          @jump="goTo"
        />
      </div>

      <div
        v-else-if="region === 'controls' && pagination.showControls"
        class="app-pagination__controls"
      >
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
            :variant="toolbar ? 'secondary' : 'ghost'"
            :disabled="loading || !pagination.canPrev"
            @click="step(-1)"
          >
            <ChevronLeft
              size="var(--icon-control)"
              aria-hidden="true"
            />
          </AppIconButton>

          <AppPaginationPosition
            v-if="toolbar || (canJump && !rangeText)"
            :class="{ 'app-pagination__position--stretch': stretchControls }"
            :text="positionText"
            :description="toolbar && totalPages > 0 && !outOfRange ? pageText : undefined"
            :numeric="toolbar"
            :page="currentPage"
            :page-count="canJump ? totalPages : undefined"
            :loading="loading"
            @jump="goTo"
          />
          <div
            v-if="!toolbar && pageTokens.length > 0"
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
                block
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
            v-if="!toolbar && rangeText && pageTokens.length > 0"
            class="app-pagination__compact"
          >
            {{ pageText }}
          </span>

          <AppIconButton
            :label="t('common.next')"
            :variant="toolbar ? 'secondary' : 'ghost'"
            :disabled="loading || !pagination.canNext"
            @click="step(1)"
          >
            <ChevronRight
              size="var(--icon-control)"
              aria-hidden="true"
            />
          </AppIconButton>
        </template>
      </div>
    </template>
  </nav>
</template>

<style scoped>
.app-pagination {
  position: relative;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  align-content: start;
  justify-content: space-between;
  gap: var(--space-12);
  min-width: 0;
  margin-top: var(--space-16);
  animation-duration: var(--motion-enter-duration);
  animation-timing-function: var(--motion-ease);
}

.app-pagination__meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-10);
  min-width: 0;
}

.app-pagination__compact,
.app-pagination__size-label {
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
  min-inline-size: 0;
}

.app-pagination--toolbar {
  justify-content: flex-start;
  gap: var(--space-8);
  margin-top: 0;
}

.app-pagination--toolbar .app-pagination__controls {
  margin-left: 0;
}

.app-pagination--toolbar .app-pagination__meta {
  margin-inline-start: auto;
}

.app-pagination--stretch .app-pagination__controls {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  flex: 1 1 auto;
}

.app-pagination__position--stretch {
  inline-size: 100%;
}

.app-pagination__pages {
  display: grid;
  grid-auto-flow: column;
  grid-auto-columns: minmax(var(--control-size-s), 1fr);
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
