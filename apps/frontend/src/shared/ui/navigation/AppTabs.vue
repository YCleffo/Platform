<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue';
import { RouterLink, type RouteLocationRaw } from 'vue-router';
import { AppIcon } from '@/shared/ui/icons';

defineOptions({ inheritAttrs: false });

export interface AppTabItem {
  value: string;
  label: string;
  icon?: string;
  count?: number | string;
  disabled?: boolean;
  to?: RouteLocationRaw;
}

const props = withDefaults(
  defineProps<{
    modelValue: string;
    items: readonly AppTabItem[];
    label: string;
    size?: 's' | 'm';
    scrollable?: boolean;
  }>(),
  { size: 'm', scrollable: false },
);

const emit = defineEmits<{
  'update:modelValue': [value: string];
}>();

const listEl = ref<HTMLElement | null>(null);
const id = useId();

function tabId(value: string): string {
  return `${id}-tab-${encodeURIComponent(value)}`;
}

function panelId(value: string): string {
  return `${id}-panel-${encodeURIComponent(value)}`;
}

const isNavigation = computed(
  () => props.items.length > 0 && props.items.every((item) => item.to !== undefined),
);

const selectedValue = computed(() => {
  if (props.items.some((item) => item.value === props.modelValue && !item.disabled)) {
    return props.modelValue;
  }
  return isNavigation.value ? '' : (props.items.find((item) => !item.disabled)?.value ?? '');
});

function tabbable(item: AppTabItem): boolean {
  return !item.disabled && item.value === selectedValue.value;
}

function select(item: AppTabItem): void {
  if (isNavigation.value || item.disabled || item.value === props.modelValue) return;
  emit('update:modelValue', item.value);
}

function onKeydown(event: KeyboardEvent): void {
  if (isNavigation.value) return;
  if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
  if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
  const buttons = Array.from(
    listEl.value?.querySelectorAll<HTMLButtonElement>(
      '[role="tab"]:not(:disabled):not([aria-disabled="true"])',
    ) ?? [],
  );
  if (buttons.length === 0) return;
  const current = buttons.indexOf(event.target as HTMLButtonElement);
  if (current < 0) return;
  const last = buttons.length - 1;
  let target = current;
  if (event.key === 'Home') target = 0;
  else if (event.key === 'End') target = last;
  else if (event.key === 'ArrowLeft') target = current <= 0 ? last : current - 1;
  else target = current >= last ? 0 : current + 1;
  event.preventDefault();
  const button = buttons[target];
  if (button === undefined) return;
  button.focus();
  const value = button.dataset.tabValue;
  const item = props.items.find((candidate) => candidate.value === value);
  if (item) select(item);
}

watch(
  [selectedValue, () => props.scrollable],
  async () => {
    if (!props.scrollable) return;
    await nextTick();
    const list = listEl.value;
    if (!list || list.scrollWidth <= list.clientWidth) return;
    const active = list.querySelector<HTMLElement>(
      '[role="tab"][aria-selected="true"], a[aria-current="page"]',
    );
    if (!active) return;
    const edge = list.getBoundingClientRect();
    const tab = active.getBoundingClientRect();
    if (tab.left < edge.left) list.scrollLeft += tab.left - edge.left;
    else if (tab.right > edge.right) list.scrollLeft += tab.right - edge.right;
  },
  { flush: 'post', immediate: true },
);
</script>

<template>
  <component
    :is="isNavigation ? 'nav' : 'div'"
    ref="listEl"
    v-bind="$attrs"
    class="app-tabs"
    :class="[`app-tabs--${size}`, { 'app-tabs--scrollable': scrollable }]"
    :role="isNavigation ? undefined : 'tablist'"
    :aria-label="label"
    @keydown="onKeydown"
  >
    <component
      :is="isNavigation ? (item.disabled ? 'span' : RouterLink) : 'button'"
      v-for="item in items"
      :key="item.value"
      :id="!isNavigation && $slots.panel ? tabId(item.value) : undefined"
      :to="isNavigation && !item.disabled ? item.to : undefined"
      :type="!isNavigation ? 'button' : undefined"
      :role="isNavigation ? (item.disabled ? 'link' : undefined) : 'tab'"
      class="app-tabs__tab"
      :class="{ 'app-tabs__tab--active': item.value === selectedValue }"
      :data-tab-value="item.value"
      :aria-selected="isNavigation ? undefined : item.value === selectedValue ? 'true' : 'false'"
      :aria-controls="!isNavigation && $slots.panel ? panelId(item.value) : undefined"
      :aria-current="isNavigation && item.value === selectedValue ? 'page' : undefined"
      :disabled="!isNavigation ? item.disabled : undefined"
      :aria-disabled="isNavigation && item.disabled ? 'true' : undefined"
      :tabindex="isNavigation ? undefined : tabbable(item) ? 0 : -1"
      @click="select(item)"
    >
      <AppIcon
        v-if="item.icon"
        :name="item.icon"
        :size="16"
      />
      <span class="app-tabs__label">{{ item.label }}</span>
      <span
        v-if="item.count !== undefined && item.count !== '' && item.count !== 0"
        class="app-tabs__count"
      >
        {{ item.count }}
      </span>
    </component>
  </component>
  <template v-if="!isNavigation && $slots.panel">
    <div
      v-for="item in items"
      :id="panelId(item.value)"
      :key="item.value"
      role="tabpanel"
      :aria-labelledby="tabId(item.value)"
      :hidden="selectedValue !== item.value"
    >
      <slot
        v-if="selectedValue === item.value"
        name="panel"
        :value="item.value"
      />
    </div>
  </template>
</template>

<style scoped>
.app-tabs {
  display: flex;
  flex-wrap: wrap;
  align-items: stretch;
  gap: var(--space-4);
  min-width: 0;
  max-width: 100%;
  padding: var(--space-4);
  border-bottom: 1px solid var(--border);
  border-radius: var(--radius-control-s) var(--radius-control-s) 0 0;
  transition: var(--theme-transition);
}

.app-tabs__tab {
  display: inline-flex;
  align-items: center;
  gap: var(--space-6);
  min-width: 0;
  min-height: var(--control-h-s);
  padding: var(--space-4) var(--space-12);
  border: 0;
  border-radius: var(--radius-control-s);
  background: transparent;
  color: var(--text-2);
  font-size: var(--type-body-small-emphasis-size);
  letter-spacing: var(--type-body-small-emphasis-tracking);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  text-align: left;
  cursor: pointer;
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}

.app-tabs--s .app-tabs__tab {
  min-height: var(--control-h-s);
  padding: var(--space-2) var(--space-10);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.app-tabs__label {
  min-width: 0;
  overflow-wrap: anywhere;
}

.app-tabs__tab:hover:not(:disabled, [aria-disabled='true']) {
  background: var(--surface-hover);
  color: var(--text-1);
}

.app-tabs__tab--active {
  background: var(--accent-soft);
  color: var(--accent-text);
}

.app-tabs__tab:active:not(:disabled, [aria-disabled='true']) {
  background: var(--accent-soft-2);
  color: var(--accent-text);
}

.app-tabs__tab--active:hover:not(:disabled, [aria-disabled='true']) {
  background: var(--accent-soft);
  color: var(--accent-text);
}

.app-tabs__tab:is(:disabled, [aria-disabled='true']) {
  opacity: 0.55;
  cursor: not-allowed;
}

.app-tabs__tab:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}

.app-tabs__count {
  min-width: 18px;
  padding: 0 var(--space-4);
  border-radius: var(--radius-badge-pill);
  background: var(--surface-2);
  color: var(--text-1);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  text-align: center;
}

.app-tabs--scrollable {
  flex-wrap: nowrap;
  overflow-x: auto;
  overscroll-behavior-inline: contain;
}

.app-tabs--scrollable .app-tabs__tab {
  flex: 0 0 auto;
  min-width: var(--action-touch-min);
  min-height: var(--action-touch-min);
}

@media (pointer: coarse), (max-width: 767px) {
  .app-tabs__tab,
  .app-tabs--s .app-tabs__tab {
    min-width: var(--action-touch-min);
    min-height: var(--action-touch-min);
  }
}
</style>
