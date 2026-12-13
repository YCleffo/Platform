<script setup lang="ts">
import { computed, onBeforeUnmount, ref, shallowRef, useId, watch } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import { useAppearance } from '@/app/appearance';
import { AppIcon } from '@/shared/ui/icons';
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';
import AppNavLink from './AppNavLink.vue';
import { transitionTab } from './tabTransition';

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
const trackEl = ref<HTMLElement | null>(null);
const indicator = shallowRef<Record<string, string>>();
const leftOverflow = ref(false);
const rightOverflow = ref(false);
const id = useId();
const { reducedMotion } = useAppearance();

function updateOverflow(): void {
  const list = listEl.value;
  const track = trackEl.value;
  if (!list || !track) return;
  const viewport = list.getBoundingClientRect();
  const content = track.getBoundingClientRect();
  leftOverflow.value = content.left < viewport.left - 1;
  rightOverflow.value = content.right > viewport.right + 1;
}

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

let selection = 0;
onBeforeUnmount(() => {
  selection++;
});
function select(item: AppTabItem): void {
  if (isNavigation.value || item.disabled) return;
  const request = ++selection;
  const previous = props.modelValue;
  if (item.value === previous) return;
  const update = () => {
    if (request !== selection || props.modelValue !== previous) return;
    if (props.items.some((candidate) => candidate.value === item.value && !candidate.disabled)) {
      emit('update:modelValue', item.value);
    }
  };
  if (reducedMotion.value) update();
  else transitionTab(update);
}

function onKeydown(event: KeyboardEvent): void {
  if (isNavigation.value || event.defaultPrevented) return;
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
  button.focus({ preventScroll: true });
  revealTab(button.getBoundingClientRect());
  updateOverflow();
  const value = button.dataset.tabValue;
  const item = props.items.find((candidate) => candidate.value === value);
  if (item) select(item);
}

function revealTab(tab: DOMRect): void {
  const list = listEl.value;
  if (!list || list.scrollWidth <= list.clientWidth) return;
  const edge = list.getBoundingClientRect();
  if (tab.left < edge.left) list.scrollLeft += tab.left - edge.left;
  else if (tab.right > edge.right) list.scrollLeft += tab.right - edge.right;
}

function positionIndicator(reveal = false): void {
  const track = trackEl.value;
  const active = track?.querySelector<HTMLElement>('.app-tabs__tab--active');
  if (!track || !active) {
    indicator.value = undefined;
    updateOverflow();
    return;
  }
  const tab = active.getBoundingClientRect();
  const origin = track.getBoundingClientRect();
  indicator.value = {
    '--tab-x': `${tab.left - origin.left}px`,
    '--tab-y': `${tab.top - origin.top}px`,
    '--tab-width': `${tab.width}px`,
    '--tab-height': `${tab.height}px`,
  };
  if (reveal) revealTab(tab);
  updateOverflow();
}

watch([trackEl, selectedValue, () => props.scrollable], () => positionIndicator(true), {
  flush: 'post',
});
watch(
  [trackEl, () => props.items],
  ([track], _previous, onCleanup) => {
    positionIndicator();
    if (!track || typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver(() => positionIndicator());
    observer.observe(track);
    if (listEl.value) observer.observe(listEl.value);
    track.querySelectorAll('.app-tabs__tab').forEach((tab) => observer.observe(tab));
    onCleanup(() => observer.disconnect());
  },
  { flush: 'post' },
);
</script>

<template>
  <component
    :is="isNavigation ? 'nav' : 'div'"
    v-bind="$attrs"
    class="app-segmented-track app-tabs"
    :class="[`app-tabs--${size}`, { 'app-tabs--scrollable': scrollable }]"
    :data-overflow-left="leftOverflow || undefined"
    :data-overflow-right="rightOverflow || undefined"
    :role="isNavigation ? undefined : 'tablist'"
    :aria-label="label"
    @keydown="onKeydown"
  >
    <AppScrollArea
      v-model:element="listEl"
      v-slot="{ viewport }"
      :rail="false"
      horizontal
      hide-scrollbar
    >
      <div
        v-bind="viewport"
        class="app-tabs__scroll"
        @scroll.passive="updateOverflow"
      >
        <div
          ref="trackEl"
          class="app-tabs__track"
          role="presentation"
        >
          <span
            v-show="indicator"
            class="app-segmented-indicator app-tabs__indicator"
            :style="indicator"
            aria-hidden="true"
          />
          <component
            :is="isNavigation ? (item.disabled ? 'span' : AppNavLink) : 'button'"
            v-for="item in items"
            :key="item.value"
            :id="!isNavigation && $slots.panel ? tabId(item.value) : undefined"
            :to="isNavigation && !item.disabled ? item.to : undefined"
            :current="isNavigation && !item.disabled ? item.value === selectedValue : undefined"
            :fade="
              (isNavigation && !item.disabled && !reducedMotion && item.value !== selectedValue) ||
              undefined
            "
            :type="!isNavigation ? 'button' : undefined"
            :role="isNavigation ? (item.disabled ? 'link' : undefined) : 'tab'"
            class="app-tabs__tab"
            :class="{ 'app-tabs__tab--active': item.value === selectedValue }"
            :data-tab-value="item.value"
            :aria-selected="
              isNavigation ? undefined : item.value === selectedValue ? 'true' : 'false'
            "
            :aria-controls="!isNavigation && $slots.panel ? panelId(item.value) : undefined"
            :disabled="!isNavigation ? item.disabled : undefined"
            :aria-disabled="isNavigation && item.disabled ? 'true' : undefined"
            :tabindex="isNavigation ? undefined : tabbable(item) ? 0 : -1"
            @click="select(item)"
          >
            <AppIcon
              v-if="item.icon"
              :name="item.icon"
              size="var(--icon-s)"
            />
            <span class="app-tabs__label">{{ item.label }}</span>
            <span
              v-if="item.count !== undefined && item.count !== '' && item.count !== 0"
              class="app-tabs__count"
            >
              {{ item.count }}
            </span>
          </component>
        </div>
      </div>
    </AppScrollArea>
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
  position: relative;
  min-width: 0;
  max-width: 100%;
}

.app-tabs__scroll {
  min-width: 0;
}

.app-tabs::before,
.app-tabs::after {
  position: absolute;
  z-index: 1;
  inset-block: var(--space-4);
  inline-size: var(--space-12);
  pointer-events: none;
  border-radius: var(--radius-control-s);
}

.app-tabs[data-overflow-left]::before {
  content: '';
  left: var(--space-4);
  box-shadow: inset var(--space-8) 0 var(--space-8) calc(-1 * var(--space-8)) var(--text-1);
}

.app-tabs[data-overflow-right]::after {
  content: '';
  right: var(--space-4);
  box-shadow: inset calc(-1 * var(--space-8)) 0 var(--space-8) calc(-1 * var(--space-8))
    var(--text-1);
}

.app-tabs__track {
  position: relative;
  isolation: isolate;
  display: flex;
  min-inline-size: 100%;
  inline-size: max-content;
  align-items: stretch;
}

.app-tabs__indicator {
  --tab-x: 0px;
  --tab-y: 0px;
  --tab-width: 0px;
  --tab-height: 0px;
  z-index: -1;
  top: 0;
  left: 0;
  inline-size: var(--tab-width);
  block-size: var(--tab-height);
  transform: translate3d(var(--tab-x), var(--tab-y), 0);
  transition:
    var(--theme-transition),
    transform var(--motion-control-duration) var(--motion-segment-ease),
    inline-size var(--motion-control-duration) var(--motion-ease),
    block-size var(--motion-control-duration) var(--motion-ease);
}

.app-tabs__tab {
  display: inline-flex;
  flex: 1 0 auto;
  align-items: center;
  justify-content: center;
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
  text-align: center;
  cursor: pointer;
  white-space: nowrap;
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
}

.app-tabs__tab:hover:not(.app-tabs__tab--active, :disabled, [aria-disabled='true']) {
  background: var(--surface-hover);
  color: var(--text-1);
}

.app-tabs__tab--active {
  color: var(--accent-text);
}

.app-tabs__tab:active:not(:disabled, [aria-disabled='true']) {
  background: var(--accent-soft-2);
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
  min-width: var(--icon-control);
  padding: 0 var(--space-4);
  border-radius: var(--radius-badge-pill);
  background: var(--surface-2);
  color: var(--text-1);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  text-align: center;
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
