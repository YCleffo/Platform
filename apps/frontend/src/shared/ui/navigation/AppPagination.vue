<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { ChevronLeft, ChevronRight } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppPaginationPosition from './AppPaginationPosition.vue';
import { useOverflowMotion } from '@/shared/composables/useOverflowMotion';

interface Props {
  label: string;
  mode?: 'offset' | 'pages' | 'cursor';
  nextLabel?: string;
  offset?: number;
  limit?: number;
  total?: number | null;
  hasMore?: boolean;
  /** An explicit null marks the final offset page. When omitted, total or hasMore applies. */
  nextOffset?: number | null;
  page?: number;
  pageCount?: number;
  hasPrev?: boolean;
  hasNext?: boolean;
  loading?: boolean;
  pageSize?: number;
  pageSizeOptions?: readonly number[];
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

const safeLimit = computed(() =>
  Number.isSafeInteger(props.limit) && props.limit > 0 ? props.limit : 20,
);
const safeOffset = computed(() =>
  Number.isSafeInteger(props.offset) && props.offset > 0 ? props.offset : 0,
);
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
const nextPageOffset = computed(() => {
  const next =
    props.nextOffset === undefined ? safeOffset.value + safeLimit.value : props.nextOffset;
  if (next === null || !Number.isSafeInteger(next) || next <= safeOffset.value) return null;
  return props.nextOffset !== undefined ||
    props.hasMore ||
    (props.total !== null && next < props.total)
    ? next
    : null;
});
const canPrev = computed(() =>
  props.mode === 'pages' ? props.hasPrev && currentPage.value > 1 : safeOffset.value > 0,
);
const canNext = computed(() =>
  props.mode === 'pages'
    ? props.hasNext && currentPage.value < totalPages.value
    : nextPageOffset.value !== null,
);
const rangeText = computed(() => {
  if (props.total === null || props.total === undefined || props.total <= 0) return '';
  const from = Math.min(props.total, safeOffset.value + 1);
  const to = Math.min(props.total, safeOffset.value + safeLimit.value);
  return t('common.paginationRange', { from: n(from), to: n(to), total: n(props.total) });
});
const pageText = computed(() =>
  t('common.paginationPage', { page: n(currentPage.value), pages: n(totalPages.value) }),
);
const jumpOpen = ref(false);
const jumpValue = ref<string | number>('');
const jumpInvalid = ref(false);
const jumpId = `pagination-jump-${useId()}`;
const canJump = computed(() => props.showNavigation && totalPages.value > 1);
const jumpLabel = computed(() => (canJump.value ? t('common.paginationJump') : undefined));
const positionText = computed(
  () => rangeText.value || (totalPages.value > 0 ? pageText.value : '—'),
);
const toolbarPageText = computed(() =>
  totalPages.value > 0 && (props.mode === 'pages' || (props.total ?? 0) > 0)
    ? `${n(currentPage.value)} / ${n(totalPages.value)}`
    : props.total === null
      ? n(currentPage.value)
      : '—',
);
watch(canJump, (value) => {
  if (!value) jumpOpen.value = false;
});
const selectablePageSize = computed(
  () =>
    props.pageSize !== undefined &&
    props.mode !== 'cursor' &&
    pageSizeOptions.value.length > 1 &&
    (toolbar.value ||
      props.total == null ||
      props.total > Math.min(...(props.pageSizeOptions ?? []))),
);
const showControls = computed(
  () =>
    props.showNavigation &&
    (props.mode === 'cursor'
      ? props.hasMore
      : toolbar.value ||
        canPrev.value ||
        canNext.value ||
        totalPages.value > 1 ||
        selectablePageSize.value),
);
const visible = computed(() => showControls.value || selectablePageSize.value);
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
    !canJump.value ||
    !Number.isSafeInteger(page) ||
    page < 1 ||
    page > totalPages.value ||
    page === currentPage.value
  )
    return;
  if (props.mode === 'pages') emit('update:page', page);
  else {
    const offset = (page - 1) * safeLimit.value;
    if (Number.isSafeInteger(offset)) emit('update:offset', offset);
  }
}

function step(direction: -1 | 1): void {
  if (props.loading || !props.showNavigation || !(direction < 0 ? canPrev.value : canNext.value)) {
    return;
  }
  if (props.mode === 'pages') {
    goTo(currentPage.value + direction);
    return;
  }
  const offset =
    direction < 0 ? Math.max(0, safeOffset.value - safeLimit.value) : nextPageOffset.value;
  if (offset !== null) emit('update:offset', offset);
}

function showJump(): void {
  if (!canJump.value || props.loading) return;
  jumpValue.value = String(currentPage.value);
  jumpInvalid.value = false;
  jumpOpen.value = true;
}

async function submitJump(): Promise<void> {
  if (!jumpOpen.value || !canJump.value || props.loading) return;
  const raw = String(jumpValue.value).trim();
  const target = Number(raw);
  if (
    !/^\d+$/.test(raw) ||
    !Number.isSafeInteger(target) ||
    target < 1 ||
    target > totalPages.value
  ) {
    jumpInvalid.value = true;
    return;
  }
  jumpOpen.value = false;
  await nextTick();
  goTo(target);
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
    v-if="visible"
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
          :jump-label="jumpLabel"
          :loading="loading"
          @jump="showJump"
        />
      </div>

      <div
        v-else-if="region === 'controls' && showControls"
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
            :disabled="loading || !canPrev"
            @click="step(-1)"
          >
            <ChevronLeft
              :size="18"
              aria-hidden="true"
            />
          </AppIconButton>

          <AppPaginationPosition
            v-if="toolbar || (canJump && !rangeText)"
            :class="{ 'app-pagination__position--stretch': stretchControls }"
            :text="toolbar ? toolbarPageText : positionText"
            :description="
              toolbar && totalPages > 0 && toolbarPageText !== '—' ? pageText : undefined
            "
            :numeric="toolbar"
            :jump-label="jumpLabel"
            :loading="loading"
            @jump="showJump"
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
          <span
            v-else-if="mode === 'pages' && !toolbar && !canJump"
            class="app-pagination__count"
          >
            {{ pageText }}
          </span>

          <AppIconButton
            :label="t('common.next')"
            :variant="toolbar ? 'secondary' : 'ghost'"
            :disabled="loading || !canNext"
            @click="step(1)"
          >
            <ChevronRight
              :size="18"
              aria-hidden="true"
            />
          </AppIconButton>
        </template>
      </div>
    </template>
    <AppDialog
      v-if="canJump"
      v-model="jumpOpen"
      :title="t('common.paginationJump')"
      size="s"
      centered
    >
      <form
        class="app-pagination__jump-form"
        novalidate
        @submit.prevent="submitJump"
      >
        <AppInput
          :id="jumpId"
          v-model="jumpValue"
          :label="t('common.paginationJumpLabel')"
          :hint="t('common.paginationJumpHint', { pages: n(totalPages) })"
          :error="
            jumpInvalid ? t('common.paginationJumpInvalid', { pages: n(totalPages) }) : undefined
          "
          inputmode="numeric"
          autocomplete="off"
          :maxlength="16"
          autofocus
          @focus="($event.target as HTMLInputElement).select()"
          @update:model-value="jumpInvalid = false"
        />
        <AppButton
          type="submit"
          :disabled="loading"
        >
          {{ t('common.paginationJumpSubmit') }}
        </AppButton>
      </form>
    </AppDialog>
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
.app-pagination__count,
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

.app-pagination__jump-form {
  display: grid;
  gap: var(--space-12);
  justify-items: end;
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
