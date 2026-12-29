<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { computed, nextTick, ref, useId, useSlots, watch, type ComponentPublicInstance } from 'vue';
import { useTableLayout } from './useTableLayout';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import { ArrowDown, ArrowUp, Reorder } from '@/shared/ui/icons';
import type { DropdownOption } from '@/shared/ui/menus/types';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import { paginationState } from '@/shared/ui/navigation/pagination';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import { collectionPageSizes } from './collectionPreferences';

export interface AppTablePagination {
  label?: string;
  offset: number;
  limit: number;
  total: number | null;
  hasMore?: boolean;
  nextOffset?: number | null;
  loading?: boolean;
  selectPageSize?: boolean;
  showNavigation?: boolean;
}

export interface AppTableSelection {
  active: boolean;
  count: number;
  disabled?: boolean;
  options: readonly DropdownOption[];
}

export interface AppTableSort {
  key: string;
  direction: 'asc' | 'desc';
}

export interface AppTableSortOption {
  value: AppTableSort | null;
  label: string;
}

const props = withDefaults(
  defineProps<{
    compact?: boolean;
    label?: string;
    pagination?: AppTablePagination;
    selection?: AppTableSelection;
    selectAll?: { checked: boolean; indeterminate: boolean; disabled: boolean };
    sortColumns?: readonly { key: string; label: string; sortable?: boolean }[];
    /** A collection without a neutral order needs a column picker on desktop too. */
    sortRequired?: boolean;
    sortOptions?: readonly AppTableSortOption[];
    sort?: AppTableSort | null;
    sortDescription?: string;
    advancedActive?: boolean;
  }>(),
  { compact: undefined },
);
const emit = defineEmits<{
  'update:offset': [offset: number];
  'update:pageSize': [size: number];
  'update:selection': [active: boolean];
  'update:sort': [value: AppTableSort | null];
  'select-all': [];
  'bulk-action': [action: string];
}>();
const { t, n } = useI18n();
const slots = useSlots();
const { measure, compactControls } = useTableLayout();
const narrow = computed(() => props.compact ?? compactControls.value);
let toolbar: HTMLElement | null = null;
function trackToolbar(target: Element | ComponentPublicInstance | null): void {
  const root = target instanceof Element ? target : target?.$el;
  toolbar = root instanceof HTMLElement ? root : null;
  measure(props.compact === undefined ? toolbar : null);
}
const pager = computed(() => {
  if (!props.pagination) return;
  const { label, selectPageSize, ...options } = props.pagination;
  const controls = {
    ...options,
    label: label ?? t('common.pagination'),
    pageSize: selectPageSize ? options.limit : undefined,
    pageSizeOptions: selectPageSize ? collectionPageSizes : undefined,
  };
  return paginationState(controls).visible ? controls : undefined;
});
const id = `table-toolbar-${useId()}`;
const selectionButton = ref<InstanceType<typeof AppButton> | null>(null);
const moreButton = ref<InstanceType<typeof AppButton> | null>(null);
const expanded = ref(false);
const sortChoices = computed(() =>
  props.sortOptions?.length
    ? props.sortOptions.map(({ value, label }, index) => ({
        id: String(index),
        label,
        icon: value ? (value.direction === 'asc' ? ArrowUp : ArrowDown) : Reorder,
        sort: value,
        checked:
          (props.sort?.key ?? null) === (value?.key ?? null) &&
          (props.sort?.direction ?? null) === (value?.direction ?? null),
      }))
    : [
        ...(props.sortRequired
          ? []
          : [
              {
                id: 'default',
                label: t('dataTable.sortDefault'),
                icon: Reorder,
                sort: null,
                checked: !props.sort,
              },
            ]),
        ...(props.sortColumns ?? [])
          .filter((column) => column.sortable)
          .flatMap((column) =>
            (['asc', 'desc'] as const).map((direction) => ({
              id: `${column.key}:${direction}`,
              label: t(direction === 'asc' ? 'dataTable.sortAsc' : 'dataTable.sortDesc', {
                column: column.label,
              }),
              icon: direction === 'asc' ? ArrowUp : ArrowDown,
              sort: { key: column.key, direction },
              checked: props.sort?.key === column.key && props.sort.direction === direction,
            })),
          ),
      ],
);
const hasSort = computed(() => narrow.value && sortChoices.value.length > 1);
const desktopSort = computed(
  () => !narrow.value && Boolean(props.sortOptions?.length || props.sortRequired),
);
const selectedColumn = computed(() =>
  props.sortRequired
    ? props.sortColumns?.find((column) => column.key === props.sort?.key)
    : undefined,
);
const sortItems = computed(() =>
  sortChoices.value.map(({ id, label, icon }) => ({ value: id, label, icon })),
);
const selectedSort = computed(() => sortChoices.value.find((choice) => choice.checked));
const sortLabel = computed(() =>
  [selectedSort.value?.label, props.sortDescription].filter(Boolean).join('. '),
);
const selectionLabel = computed(() =>
  t(props.selection?.active ? 'dataTable.exitSelection' : 'common.select'),
);

function hasActions(): boolean {
  return Boolean(props.selection || (narrow.value && props.selectAll) || slots.actions);
}

function isCompact(): boolean {
  return narrow.value && Boolean(hasActions() || pager.value || slots.filters || slots.advanced);
}

function showDetails(): boolean {
  return !isCompact() || expanded.value;
}

function showBulk(): boolean {
  return showDetails() && Boolean(props.selection?.count);
}

function hasFilters(): boolean {
  return Boolean(
    slots.search ||
    slots.filters ||
    desktopSort.value ||
    hasSort.value ||
    isCompact() ||
    showBulk(),
  );
}

function deactivateSelectAll(control: Element): void {
  control.setAttribute('inert', '');
}

function selectSort(id: string): void {
  const choice = sortChoices.value.find((entry) => entry.id === id);
  if (choice) emit('update:sort', choice.sort);
}

watch(narrow, async (compact) => {
  const active = document.activeElement;
  if (!(active instanceof HTMLElement) || !toolbar?.contains(active)) return;
  const sorting = active.id === `${id}-sort`;
  const more = active === moreButton.value?.$el;
  if (compact && !sorting && !more && !active.closest('.app-table-toolbar__search'))
    expanded.value = true;
  await nextTick();
  if (active.isConnected && active.getClientRects().length) return;
  if (document.activeElement !== document.body && document.activeElement !== active) return;
  const replacement = sorting ? document.getElementById(`${id}-sort`) : moreButton.value?.$el;
  (
    replacement ??
    toolbar?.querySelector<HTMLElement>('button:not(:disabled), input:not(:disabled)')
  )?.focus({ preventScroll: true });
});

function closeDetails(event: KeyboardEvent): void {
  if (!expanded.value || event.defaultPrevented) return;
  event.preventDefault();
  event.stopPropagation();
  expanded.value = false;
  moreButton.value?.$el.focus();
}

defineExpose({
  focusSelection: () => (selectionButton.value ?? moreButton.value)?.$el.focus(),
});
</script>

<template>
  <AppToolbar
    :ref="trackToolbar"
    v-if="hasFilters() || hasActions() || $slots.advanced || pager"
    :label="label"
    :navigation-below="narrow"
    :animate-overflow="Boolean(pager || selection)"
    :inline-filters="
      !narrow && (desktopSort || ($slots.filters && $slots.search)) ? 'grouped' : !narrow
    "
    @keydown.esc="closeDetails"
  >
    <template
      v-if="hasFilters()"
      #filters
    >
      <div
        class="app-table-toolbar__filters"
        :class="{
          'app-table-toolbar__filters--split':
            !narrow && ($slots.search || $slots.filters || desktopSort) && showBulk(),
          'app-table-toolbar__filters--compact': narrow,
        }"
      >
        <div
          v-if="$slots.search || hasSort || isCompact()"
          class="app-table-toolbar__primary"
        >
          <div
            v-if="$slots.search"
            class="app-table-toolbar__search"
          >
            <slot name="search" />
          </div>
          <AppDropdown
            v-if="hasSort"
            :id="`${id}-sort`"
            fit="content"
            trigger-icon="reorder"
            :label="t('dataTable.sort')"
            :tooltip="sortLabel"
            :model-value="selectedSort?.id ?? ''"
            :options="sortItems"
            :searchable="false"
            @update:model-value="typeof $event === 'string' && selectSort($event)"
          />
          <AppButton
            v-if="isCompact()"
            ref="moreButton"
            class="app-table-toolbar__more"
            icon="more-horizontal"
            :show-label="!hasSort"
            :tooltip="true"
            :label="t('dataTable.moreControls')"
            :variant="expanded || selection?.active || advancedActive ? 'soft' : 'secondary'"
            :aria-expanded="expanded"
            :aria-controls="
              expanded
                ? [
                    $slots.filters && `${id}-options`,
                    hasActions() && `${id}-details`,
                    pager && `${id}-pagination`,
                    $slots.advanced && `${id}-advanced`,
                  ]
                    .filter(Boolean)
                    .join(' ')
                : undefined
            "
            @click="expanded = !expanded"
          >
            <span class="app-table-toolbar__caption">{{ t('dataTable.controls') }}</span>
          </AppButton>
        </div>
        <div
          v-if="$slots.filters || desktopSort"
          v-show="showDetails()"
          :id="isCompact() ? `${id}-options` : undefined"
          class="app-table-toolbar__options"
        >
          <slot name="filters" />
          <AppDropdown
            v-if="desktopSort"
            :id="`${id}-sort`"
            fit="content"
            :label="t('dataTable.sort')"
            :tooltip="selectedColumn ? sortLabel : undefined"
            :model-value="selectedSort?.id ?? ''"
            :options="sortItems"
            :searchable="false"
            @update:model-value="typeof $event === 'string' && selectSort($event)"
          >
            <template
              v-if="selectedColumn"
              #value="{ option }"
            >
              <span class="app-table-toolbar__sort-label">{{ option.label }}</span>
              <span class="app-table-toolbar__sort-short">
                <component
                  :is="sort?.direction === 'asc' ? ArrowUp : ArrowDown"
                  size="var(--icon-control)"
                />
                {{ selectedColumn.label }}
              </span>
            </template>
          </AppDropdown>
        </div>
        <AppDropdown
          v-if="selection && showBulk()"
          :fit="narrow ? 'full' : 'content'"
          :model-value="''"
          :label="t('dataTable.bulkActions')"
          :placeholder="t('dataTable.bulkActionsCount', { count: n(selection.count) })"
          :options="selection.options"
          :disabled="selection.disabled || !selection.options.length"
          :searchable="false"
          @update:model-value="typeof $event === 'string' && emit('bulk-action', $event)"
        />
      </div>
    </template>
    <template
      v-if="pager && showDetails()"
      #navigation
    >
      <AppPagination
        v-bind="pager"
        :id="isCompact() ? `${id}-pagination` : undefined"
        variant="toolbar"
        :show-page-size-label="isCompact()"
        :stretch-controls="isCompact()"
        @update:offset="emit('update:offset', $event)"
        @update:page-size="emit('update:pageSize', $event)"
      />
    </template>
    <template
      v-if="(hasActions() && showDetails()) || (!narrow && $slots.advanced)"
      #actions
    >
      <div
        class="app-table-toolbar__actions"
        :class="{ 'app-table-toolbar__actions--compact': isCompact() }"
        :id="isCompact() ? `${id}-details` : undefined"
      >
        <AppButton
          v-if="selection"
          ref="selectionButton"
          :icon="selection.active ? 'close' : 'check'"
          :show-label="isCompact()"
          :variant="selection.active ? 'soft' : 'secondary'"
          :label="selectionLabel"
          :aria-pressed="selection.active"
          :disabled="selection.disabled"
          @click="emit('update:selection', !selection.active)"
        />
        <Transition
          name="table-select-all"
          @before-leave="deactivateSelectAll"
        >
          <AppCheckbox
            v-if="narrow && selectAll"
            :id="`${id}-select-all`"
            :label="t('common.selectAll')"
            :model-value="selectAll.checked"
            :indeterminate="selectAll.indeterminate"
            :disabled="selectAll.disabled"
            @update:model-value="emit('select-all')"
          />
        </Transition>
        <slot
          name="actions"
          :compact="isCompact()"
        />
        <AppButton
          v-if="!narrow && $slots.advanced"
          ref="moreButton"
          icon="more-horizontal"
          :label="t('dataTable.moreControls')"
          :variant="expanded || advancedActive ? 'soft' : 'secondary'"
          :aria-expanded="expanded"
          :aria-controls="expanded ? `${id}-advanced` : undefined"
          @click="expanded = !expanded"
        />
      </div>
    </template>
    <template
      v-if="$slots.advanced && (expanded || advancedActive)"
      #summary
    >
      <div
        :hidden="!expanded"
        :id="`${id}-advanced`"
      >
        <slot name="advanced" />
      </div>
    </template>
  </AppToolbar>
</template>

<style scoped>
.app-table-toolbar__sort-short {
  display: none;
}

@container (max-width: 65rem) {
  .app-table-toolbar__sort-label {
    display: none;
  }

  .app-table-toolbar__sort-short {
    display: flex;
    gap: var(--space-6);
    align-items: center;
  }
}

.app-table-toolbar__filters,
.app-table-toolbar__primary,
.app-table-toolbar__actions {
  display: contents;
}

.app-table-toolbar__filters--compact {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  inline-size: 100%;
  min-inline-size: 0;
  gap: var(--space-8);
}

.app-table-toolbar__filters--split {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  inline-size: 100%;
  min-inline-size: 0;
  gap: var(--space-8);
}

.app-table-toolbar__filters--compact .app-table-toolbar__primary,
.app-table-toolbar__search,
.app-table-toolbar__options {
  display: flex;
  align-items: center;
  min-inline-size: 0;
  gap: var(--space-8);
}

/* Local search can move to the header, leaving just the disclosure in this row. */
.app-table-toolbar__more:only-child,
.app-table-toolbar__search:empty + .app-table-toolbar__more {
  flex: 1;
}

.app-table-toolbar__search:not(:empty) + .app-table-toolbar__more .app-table-toolbar__caption {
  display: none;
}

.app-table-toolbar__search:empty {
  display: none;
}

.app-table-toolbar__search {
  flex: 1 1 var(--space-64);
}

.app-table-toolbar__options {
  flex: 0 1 auto;
}

.app-table-toolbar__filters--compact .app-table-toolbar__options > :slotted(*) {
  flex: 1 1 min(100%, 12rem);
}

.app-table-toolbar__options > :slotted(*) {
  inline-size: auto;
  min-inline-size: 0;
}

.app-table-toolbar__filters--compact .app-table-toolbar__search {
  flex: 1 1 0;
}

.app-table-toolbar__filters--compact .app-table-toolbar__primary {
  justify-content: flex-end;
}

.app-table-toolbar__search,
.app-table-toolbar__options {
  flex-wrap: wrap;
}

.app-table-toolbar__actions--compact {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  inline-size: 100%;
}

.app-table-toolbar__actions--compact > button,
.app-table-toolbar__actions--compact > :slotted(:is(button, a)) {
  flex: 1 1 max-content;
}

.table-select-all-enter-active,
.table-select-all-leave-active {
  transition:
    var(--theme-transition),
    opacity var(--motion-control-duration) var(--motion-segment-ease);
}

.table-select-all-enter-from,
.table-select-all-leave-to {
  opacity: 0;
}
</style>
