<script setup lang="ts">
import { computed, markRaw, nextTick, onBeforeUnmount, onMounted, ref, toRaw, watch } from 'vue';
import { useRoute } from 'vue-router';
import {
  activeNavigationRoute,
  navigationLocation,
  type NavigationItem,
} from '@/shared/navigation/activeRoute';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import AppNavLink from './AppNavLink.vue';

export interface BottomNavItem extends NavigationItem {
  badge?: number;
}
export interface NavigationScrub {
  item: BottomNavItem;
  /** Positive moves to the next destination; absolute value is measured in tabs. */
  progress: number;
}

const props = defineProps<{
  items: BottomNavItem[];
  activeRouteName?: string;
  blockOffset?: string;
  hideActiveLabel?: boolean;
  disableScrub?: boolean;
  hidden?: boolean;
  concealed?: boolean;
}>();
const emit = defineEmits<{
  scrub: [value: NavigationScrub];
  'scrub-end': [destination: BottomNavItem | null, done: () => void];
}>();
const route = useRoute();
const active = computed(() => props.activeRouteName ?? activeNavigationRoute(route));
const activeIndex = computed(() =>
  props.items.findIndex((item) => item.routeName === active.value),
);

const list = ref<HTMLElement | null>(null);
const links = new Map<string, HTMLElement>();
const metrics = ref({
  width: 0,
  min: 44,
  links: {} as Record<string, { label: number; minimum: number }>,
});
let resizeObserver: ResizeObserver | undefined;

function measure(): void {
  const host = list.value;
  if (!host?.clientWidth) return;
  const measured: typeof metrics.value.links = {};
  let min = 44;
  for (const [name, link] of links) {
    const label = link.querySelector('.app-bottom-nav__label-text');
    const icon = link.querySelector('.app-bottom-nav__icon');
    if (!label || !icon || !link.parentElement) continue;
    const style = getComputedStyle(link);
    min = parseFloat(getComputedStyle(link.parentElement).minWidth) || min;
    const width = Math.ceil(label.getBoundingClientRect().width);
    measured[name] = {
      label: width,
      minimum:
        width +
        icon.getBoundingClientRect().width +
        parseFloat(style.paddingLeft) +
        parseFloat(style.paddingRight),
    };
  }
  metrics.value = { width: host.clientWidth, min, links: measured };
}
function observe(el: HTMLElement, action: 'observe' | 'unobserve'): void {
  const text = el.querySelector('.app-bottom-nav__label-text');
  if (text) resizeObserver?.[action](text);
}
function setLink(name: string, element: unknown): void {
  const next = (element as { $el?: unknown } | null)?.$el ?? element;
  const previous = links.get(name);
  if (previous === next) return;
  if (previous) observe(previous, 'unobserve');
  if (next instanceof HTMLElement) {
    links.set(name, next);
    observe(next, 'observe');
  } else links.delete(name);
}

const geometry = computed(() => {
  const { width, min, links: measurements } = metrics.value;
  const count = Math.max(1, props.items.length);
  const measured = measurements[active.value];
  const available = Math.max(0, width - count * min);
  const requested = Math.min(available, measured?.label ?? 0);
  const label =
    !props.hideActiveLabel &&
    measured &&
    (width - requested) / count + requested >= measured.minimum
      ? measured.label
      : 0;
  const extra = label ? requested : 0;
  const normal = Math.max(min, (width - extra) / count);
  return {
    label,
    tabs: props.items.map((_, i) => ({
      left: i * normal + (activeIndex.value >= 0 && i > activeIndex.value ? extra : 0),
      width: normal + (i === activeIndex.value ? extra : 0),
    })),
  };
});

const dragged = ref<{ left: number; width: number }>();
const released = ref<{ left: number; width: number }>();
const dragging = computed(() => dragged.value !== undefined);
const pillStyle = computed(() => {
  const tab = dragged.value ?? released.value ?? geometry.value.tabs[activeIndex.value];
  return tab && metrics.value.width
    ? { transform: `translateX(${tab.left}px)`, width: `${tab.width}px`, opacity: 1 }
    : { opacity: 0 };
});
let gesture:
  | { id: number; x: number; y: number; index: number; progress: number; centers: number[] }
  | undefined;
let suppressClickUntil = 0;

function pointerDown(event: PointerEvent): void {
  if (event.isPrimary && event.button === 0) suppressClickUntil = 0;
  if (
    gesture ||
    props.disableScrub ||
    !event.isPrimary ||
    event.button !== 0 ||
    props.items.length < 2 ||
    !(event.target instanceof Element) ||
    !event.target.closest('a[aria-current="page"]')
  )
    return;
  gesture = {
    id: event.pointerId,
    x: event.clientX,
    y: event.clientY,
    index: activeIndex.value,
    progress: 0,
    centers: geometry.value.tabs.map((tab) => tab.left + tab.width / 2),
  };
  suppressClickUntil = 0;
}

function pointerMove(event: PointerEvent): void {
  const state = gesture;
  if (!state || event.pointerId !== state.id) return;
  const dx = event.clientX - state.x;
  const dy = event.clientY - state.y;
  if (!dragging.value) {
    if (Math.abs(dy) > 8 && Math.abs(dy) >= Math.abs(dx)) {
      gesture = undefined;
      return;
    }
    if (Math.abs(dx) < 8) return;
    (event.currentTarget as HTMLElement).setPointerCapture?.(event.pointerId);
  }
  if (event.cancelable) event.preventDefault();
  const { centers, index } = state;
  const last = centers.length - 1;
  const center = Math.max(centers[0]!, Math.min(centers[last]!, centers[index]! + dx));
  const upper = centers.findIndex((value) => value > center);
  const low = upper === -1 ? last : Math.max(0, upper - 1);
  const high = Math.min(last, low + 1);
  const fraction = low === high ? 0 : (center - centers[low]!) / (centers[high]! - centers[low]!);
  state.progress = low + fraction - index;
  const tabs = geometry.value.tabs;
  const width = tabs[low]!.width + fraction * (tabs[high]!.width - tabs[low]!.width);
  dragged.value = {
    left: Math.max(0, Math.min(metrics.value.width - width, center - width / 2)),
    width,
  };
  const previewStep = Math.sign(state.progress) * Math.max(1, Math.round(Math.abs(state.progress)));
  const item = props.items[Math.min(last, Math.max(0, index + previewStep))];
  if (item) emit('scrub', { progress: state.progress, item });
}

function finish(cancel = false): void {
  const state = gesture;
  gesture = undefined;
  if (!dragging.value || !state) return;
  if (!cancel) suppressClickUntil = performance.now() + 300;
  const step =
    Math.abs(state.progress) >= 0.35
      ? Math.sign(state.progress) * Math.max(1, Math.round(Math.abs(state.progress)))
      : 0;
  const destination = !cancel && step ? (props.items[state.index + step] ?? null) : null;
  const end = destination ? dragged.value : undefined;
  released.value = end;
  dragged.value = undefined;
  emit('scrub-end', destination, () => {
    if (released.value === end) released.value = undefined;
  });
}

function onLinkClick(event: MouseEvent): void {
  if (event.detail > 0 && performance.now() < suppressClickUntil) {
    event.preventDefault();
    event.stopPropagation();
    suppressClickUntil = 0;
  }
}

function endPointer(event: PointerEvent, cancel: boolean): void {
  if (event.pointerId === gesture?.id) finish(cancel);
}

function lostCapture(event: PointerEvent): void {
  // Implicit touch capture starts on the link. When the bar takes over, the
  // link's loss of capture bubbles and must not cancel the ongoing gesture.
  if (event.target === event.currentTarget) endPointer(event, true);
}

watch(
  [
    () => route.fullPath,
    () => props.hidden || props.concealed,
    () => props.blockOffset,
    () => props.items.map((item) => item.routeName).join('/'),
  ],
  () => finish(true),
);
watch(
  () => props.disableScrub,
  (disabled) => {
    if (disabled) finish(true);
  },
);
watch(
  () => props.items,
  () => nextTick(measure),
  { flush: 'post' },
);
onMounted(() => {
  if (typeof ResizeObserver !== 'undefined' && list.value) {
    resizeObserver = new ResizeObserver(measure);
    resizeObserver.observe(list.value);
    for (const el of links.values()) observe(el, 'observe');
  }
  void nextTick(measure);
  window.addEventListener('resize', measure);
});
onBeforeUnmount(() => {
  resizeObserver?.disconnect();
  window.removeEventListener('resize', measure);
});
</script>

<template>
  <nav
    class="app-bottom-nav"
    data-overlay-occluder
    :class="{
      'app-bottom-nav--dragging': dragging,
      'app-bottom-nav--hidden': hidden,
      'app-bottom-nav--concealed': concealed,
      'app-bottom-nav--scrubbable': !disableScrub,
    }"
    :style="{ '--app-bottom-nav-offset': blockOffset ?? '0px' }"
    :inert="concealed || undefined"
    :aria-label="$t('nav.primary')"
    @pointerdown="pointerDown"
    @pointermove="pointerMove"
    @pointerup="endPointer($event, false)"
    @pointerleave="!dragging && endPointer($event, true)"
    @pointercancel="endPointer($event, true)"
    @lostpointercapture="lostCapture"
  >
    <div class="app-bottom-nav__inner">
      <ul
        ref="list"
        class="app-bottom-nav__list"
      >
        <li
          class="app-bottom-nav__pill"
          :class="{ 'app-bottom-nav__pill--dragging': dragging }"
          :style="pillStyle"
          aria-hidden="true"
        />
        <li
          v-for="(item, index) in items"
          :key="item.routeName"
          class="app-bottom-nav__item"
          :style="{
            '--tab-width': metrics.width
              ? `${geometry.tabs[index]?.width ?? 44}px`
              : `${100 / items.length}%`,
            '--label-width': `${geometry.label}px`,
          }"
        >
          <AppNavLink
            :ref="(element) => setLink(item.routeName, element)"
            v-tooltip="true"
            class="app-bottom-nav__link"
            :class="{ 'app-bottom-nav__link--active': active === item.routeName }"
            :to="navigationLocation(item)"
            :aria-label="item.badge ? `${item.label} ${Math.min(item.badge, 99)}` : item.label"
            :current="active === item.routeName"
            :draggable="false"
            @click.capture="onLinkClick"
            @dragstart.prevent
          >
            <span
              class="app-bottom-nav__label"
              :class="{
                'app-bottom-nav__label--visible': index === activeIndex && geometry.label > 0,
              }"
              aria-hidden="true"
            >
              <span class="app-bottom-nav__label-text">{{ item.label }}</span>
            </span>
            <span
              class="app-bottom-nav__icon"
              aria-hidden="true"
            >
              <component
                :is="markRaw(toRaw(item.icon))"
                size="var(--icon-brand)"
              />
              <span
                v-if="item.badge && item.badge > 0"
                class="app-bottom-nav__badge"
              >
                {{ Math.min(item.badge, 99) }}
              </span>
            </span>
          </AppNavLink>
        </li>
      </ul>
    </div>
  </nav>
</template>

<style scoped>
.app-bottom-nav {
  --app-bottom-nav-offset: 0px;
  --tab-width: var(--action-touch-min);
  --label-width: 0px;
  position: fixed;
  left: 50%;
  transform: translateX(-50%);
  translate: 0 var(--app-bottom-nav-offset);
  bottom: max(var(--space-12), calc(env(safe-area-inset-bottom) + var(--space-8)));
  z-index: 800;
  width: min(calc(100% - var(--space-32)), 440px);
  background: var(--surface);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-badge-pill);
  box-shadow: var(--shadow-popover);
  backdrop-filter: blur(calc(16px * var(--ui-backdrop-blur-scale)));
  -webkit-backdrop-filter: blur(calc(16px * var(--ui-backdrop-blur-scale)));
  padding: var(--space-6);
  pointer-events: auto;
  user-select: none;
  -webkit-user-select: none;
  -webkit-user-drag: none;
  transition:
    var(--theme-transition),
    translate var(--motion-control-duration) var(--motion-ease);
}

.app-bottom-nav--scrubbable {
  cursor: grab;
  touch-action: pan-y;
}

.app-bottom-nav--dragging {
  cursor: grabbing;
}

.app-bottom-nav__inner {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  height: max(var(--action-touch-min), var(--control-size-s));
}

.app-bottom-nav__list {
  position: relative;
  display: flex;
  align-items: center;
  width: 100%;
  height: 100%;
  list-style: none;
  margin: 0;
  padding: 0;
}

.app-bottom-nav__pill {
  position: absolute;
  top: 0;
  left: 0;
  height: 100%;
  border-radius: var(--radius-badge-pill);
  background: var(--accent-soft);
  border: var(--control-stroke) solid var(--border);
  pointer-events: none;
  box-shadow: var(--shadow-soft);
  transition:
    var(--theme-transition),
    transform var(--motion-control-duration) var(--motion-ease),
    width var(--motion-control-duration) var(--motion-ease),
    opacity var(--motion-fast-duration) var(--motion-ease);
  z-index: 1;
}

.app-bottom-nav__pill--dragging {
  transition: none;
}

.app-bottom-nav__item {
  display: flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 var(--tab-width);
  transition:
    var(--theme-transition),
    flex-basis var(--motion-control-duration) var(--motion-ease);
  min-width: var(--action-touch-min);
  height: 100%;
  cursor: pointer;
}

.app-bottom-nav__link {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  height: 100%;
  padding: 0 var(--space-8);
  border-radius: var(--radius-badge-pill);
  color: var(--text-3);
  text-decoration: none;
  position: relative;
  z-index: 2;
  user-select: none;
  -webkit-user-select: none;
  -webkit-user-drag: none;
  cursor: pointer;
  transition:
    var(--theme-transition),
    color var(--motion-fast-duration) var(--motion-ease);
}

.app-bottom-nav__link:hover {
  color: var(--text-1);
}

.app-bottom-nav__link:focus-visible {
  outline: var(--focus-outline);
  outline-offset: calc(-1 * var(--space-2));
}

.app-bottom-nav__link--active {
  color: var(--accent-text);
}

.app-bottom-nav__icon {
  position: relative;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  transition: var(--theme-transition);
}

.app-bottom-nav__badge {
  position: absolute;
  top: -5px;
  right: -7px;
  min-width: var(--icon-s);
  min-height: var(--icon-s);
  padding: 0 var(--space-4);
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border-radius: var(--radius-circle);
  background: var(--danger-solid);
  color: var(--on-danger);
  font-size: var(--type-overline-label-size);
  line-height: var(--type-overline-label-line);
  font-weight: var(--type-overline-label-weight);
  letter-spacing: var(--type-overline-label-tracking);
}

.app-bottom-nav__label {
  display: inline-flex;
  order: 1;
  inline-size: 0;
  min-inline-size: 0;
  visibility: hidden;
  overflow: clip;
  transition:
    var(--theme-transition),
    inline-size var(--motion-control-duration) var(--motion-ease),
    visibility var(--motion-control-duration) var(--motion-ease);
}

.app-bottom-nav__label-text {
  flex: none;
  padding-inline-start: var(--space-6);
  translate: -100% 0;
  transition:
    var(--theme-transition),
    translate var(--motion-control-duration) var(--motion-ease);
  white-space: nowrap;
  font-size: var(--type-body-small-emphasis-size);
  font-weight: var(--type-body-small-emphasis-weight);
  line-height: var(--type-body-small-emphasis-line);
  letter-spacing: var(--type-body-small-emphasis-tracking);
  color: var(--accent-text);
}

.app-bottom-nav__label--visible {
  inline-size: var(--label-width);
  visibility: visible;
}

.app-bottom-nav__label--visible .app-bottom-nav__label-text {
  translate: 0 0;
}

.app-bottom-nav--hidden {
  display: none;
}

.app-bottom-nav--concealed {
  translate: 0 calc(100% + var(--space-24) + env(safe-area-inset-bottom));
  pointer-events: none;
}

@media (max-width: 420px) {
  .app-bottom-nav__link {
    padding: 0;
  }
}

@media (max-width: 359px) {
  .app-bottom-nav {
    width: calc(100% - var(--space-16));
  }
}

@media (prefers-reduced-motion: reduce) {
  .app-bottom-nav__pill,
  .app-bottom-nav__icon,
  .app-bottom-nav__link {
    transition: none;
  }
}
</style>
