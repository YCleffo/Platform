<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { RouterLink, type RouteLocationRaw } from 'vue-router';
import { AppIcon } from '@/shared/ui/icons';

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

const isNavigation = computed(
  () => props.items.length > 0 && props.items.every((item) => item.to !== undefined),
);

const selectedValue = computed(() => {
  if (props.items.some((item) => item.value === props.modelValue && !item.disabled)) {
    return props.modelValue;
  }
  return props.items.find((item) => !item.disabled)?.value ?? '';
});

function tabbable(item: AppTabItem): boolean {
  return !item.disabled && item.value === selectedValue.value;
}

function select(item: AppTabItem, event?: MouseEvent): void {
  if (item.disabled) {
    event?.preventDefault();
    return;
  }
  if (item.to !== undefined || item.value === props.modelValue) return;
  emit('update:modelValue', item.value);
}

function onKeydown(event: KeyboardEvent): void {
  if (isNavigation.value) return;
  if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
  const buttons = Array.from(
    listEl.value?.querySelectorAll<HTMLButtonElement>(
      '[role="tab"]:not(:disabled):not([aria-disabled="true"])',
    ) ?? [],
  );
  if (buttons.length === 0) return;
  const current = buttons.indexOf(document.activeElement as HTMLButtonElement);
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
  if (button.dataset.tabLink === 'true') {
    button.click();
    return;
  }
  const value = button.dataset.tabValue;
  if (value !== undefined) emit('update:modelValue', value);
}

watch(
  [selectedValue, () => props.scrollable],
  async () => {
    if (!props.scrollable) return;
    await nextTick();
    const active = listEl.value?.querySelector<HTMLElement>(
      '[role="tab"][aria-selected="true"], a[aria-current="page"]',
    );
    if (active && typeof active.scrollIntoView === 'function') {
      active.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }
  },
  { flush: 'post' },
);
</script>

<template>
  <component
    :is="isNavigation ? 'nav' : 'div'"
    ref="listEl"
    class="app-tabs"
    :class="[`app-tabs--${size}`, { 'app-tabs--scrollable': scrollable }]"
    :role="isNavigation ? undefined : 'tablist'"
    :aria-label="label"
    @keydown="onKeydown"
  >
    <component
      :is="item.to !== undefined ? RouterLink : 'button'"
      v-for="item in items"
      :key="item.value"
      :to="item.to"
      :type="item.to === undefined ? 'button' : undefined"
      :role="isNavigation ? undefined : 'tab'"
      class="app-tabs__tab"
      :class="{ 'app-tabs__tab--active': item.value === selectedValue }"
      :data-tab-value="item.value"
      :data-tab-link="item.to !== undefined ? 'true' : undefined"
      :aria-selected="isNavigation ? undefined : item.value === selectedValue ? 'true' : 'false'"
      :aria-current="item.value === selectedValue ? 'page' : undefined"
      :disabled="item.to === undefined ? item.disabled : undefined"
      :aria-disabled="item.to !== undefined && item.disabled ? 'true' : undefined"
      :tabindex="isNavigation ? undefined : tabbable(item) ? 0 : -1"
      @click="select(item, $event)"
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
</template>

<style scoped>
.app-tabs {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-4);
  min-width: 0;
  max-width: 100%;
  padding: var(--space-4);
  border: 1px solid var(--border);
  border-radius: var(--radius-control-m);
  background: var(--surface);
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
  min-height: 30px;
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

.app-tabs__tab:hover:not(:disabled) {
  background: var(--surface-hover);
  color: var(--text-1);
}

.app-tabs__tab--active {
  background: var(--accent-soft);
  color: var(--accent-text);
}

.app-tabs__tab--active:hover:not(:disabled) {
  background: var(--accent-soft);
  color: var(--accent-text);
}

.app-tabs__tab:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.app-tabs__tab:focus-visible {
  outline: 1.5px solid var(--focus-border);
  outline-offset: -1px;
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
  scrollbar-width: thin;
}

.app-tabs--scrollable .app-tabs__tab {
  flex: 0 0 auto;
  min-width: 44px;
  min-height: 44px;
}

@media (pointer: coarse) {
  .app-tabs__tab,
  .app-tabs--s .app-tabs__tab {
    min-width: 44px;
    min-height: 44px;
  }
}
</style>
