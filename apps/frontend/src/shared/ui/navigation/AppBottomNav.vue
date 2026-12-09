<script setup lang="ts">
import type { Component } from 'vue';
import { computed, markRaw, nextTick, onBeforeUnmount, onMounted, ref, toRaw, watch } from 'vue';
import { useRoute, useRouter, type RouteLocationRaw } from 'vue-router';
import { activeNavigationRoute } from '@/shared/navigation/activeRoute';
import { vTooltip } from '@/shared/ui/overlays/tooltip';

export interface BottomNavItem {
  label: string;
  icon: Component;
  routeName: string;
  to?: RouteLocationRaw;
  badge?: number;
}

const props = defineProps<{
  items: BottomNavItem[];
  activeRouteName?: string;
}>();

const route = useRoute();
const router = useRouter();
const active = computed(() => props.activeRouteName ?? activeNavigationRoute(route));

const sanitizedItems = computed(() =>
  props.items.map((item) => ({
    label: item.label,
    routeName: item.routeName,
    to: item.to ?? { name: item.routeName },
    badge: Math.min(item.badge ?? 0, 99),
    icon: markRaw(toRaw(item.icon)),
  })),
);

const listRef = ref<HTMLElement | null>(null);
const linkRefs = new Map<string, HTMLElement>();
let resizeObserver: ResizeObserver | undefined;
const fittedLabel = ref<{ routeName: string; width: number } | null>(null);

function observeLink(el: HTMLElement, action: 'observe' | 'unobserve'): void {
  resizeObserver?.[action](el);
  const text = el.querySelector('.app-bottom-nav__label-text');
  if (text) resizeObserver?.[action](text);
}

function setLinkRef(routeName: string, el: unknown): void {
  const previous = linkRefs.get(routeName);
  if (el && typeof el === 'object') {
    const domEl =
      '$el' in el && el.$el instanceof HTMLElement ? el.$el : el instanceof HTMLElement ? el : null;
    if (domEl) {
      if (domEl === previous) return;
      if (previous) observeLink(previous, 'unobserve');
      linkRefs.set(routeName, domEl);
      observeLink(domEl, 'observe');
      return;
    }
  }
  if (previous) observeLink(previous, 'unobserve');
  linkRefs.delete(routeName);
}

const currentIndex = computed(() =>
  sanitizedItems.value.findIndex((item) => item.routeName === active.value),
);

const dragOffset = ref(0);
const isDraggingPill = ref(false);
const pillLeft = ref(0);
const pillWidth = ref(0);
const pillReady = ref(false);

function updatePill(): void {
  const target = linkRefs.get(active.value);
  const container = listRef.value;
  if (!target || !container) {
    pillReady.value = false;
    return;
  }
  const targetRect = target.getBoundingClientRect();
  const containerRect = container.getBoundingClientRect();
  if (targetRect.width > 0) {
    pillLeft.value = targetRect.left - containerRect.left;
    pillWidth.value = targetRect.width;
    pillReady.value = true;
  } else pillReady.value = false;
}

function updateGeometry(): void {
  const link = linkRefs.get(active.value);
  const list = listRef.value;
  const item = link?.parentElement;
  const icon = link?.querySelector('.app-bottom-nav__icon');
  const label = link?.querySelector('.app-bottom-nav__label-text');
  let width = 0;
  if (list?.clientWidth && link && item && icon && label) {
    const minimum = parseFloat(getComputedStyle(item).minWidth);
    const style = getComputedStyle(link);
    const fullWidth = Math.ceil(
      icon.getBoundingClientRect().width +
        label.getBoundingClientRect().width +
        parseFloat(style.paddingLeft) +
        parseFloat(style.paddingRight),
    );
    if (list.clientWidth >= fullWidth + (sanitizedItems.value.length - 1) * minimum)
      width = fullWidth;
  }
  const previous = fittedLabel.value;
  if (width > 0) {
    if (previous?.routeName !== active.value || previous.width !== width) {
      fittedLabel.value = { routeName: active.value, width };
      void nextTick(updatePill);
    }
  } else if (previous) {
    fittedLabel.value = null;
    void nextTick(updatePill);
  }
  updatePill();
}

function findTargetTab(offset: number): BottomNavItem | null {
  const container = listRef.value;
  if (!container || sanitizedItems.value.length === 0) return null;
  const containerRect = container.getBoundingClientRect();
  const currentPillCenter = pillLeft.value + offset + pillWidth.value / 2;

  let closestItem: BottomNavItem | null = null;
  let minDistance = Infinity;

  sanitizedItems.value.forEach((item) => {
    const el = linkRefs.get(item.routeName);
    if (!el) return;
    const rect = el.getBoundingClientRect();
    const itemCenter = rect.left - containerRect.left + rect.width / 2;
    const dist = Math.abs(currentPillCenter - itemCenter);
    if (dist < minDistance) {
      minDistance = dist;
      closestItem = item;
    }
  });

  const curIdx = currentIndex.value;
  if (closestItem && (closestItem as BottomNavItem).routeName === active.value) {
    if (offset > 35 && curIdx < sanitizedItems.value.length - 1) {
      return sanitizedItems.value[curIdx + 1] ?? closestItem;
    }
    if (offset < -35 && curIdx > 0) {
      return sanitizedItems.value[curIdx - 1] ?? closestItem;
    }
  }

  return closestItem;
}

let suppressClickUntil = 0;

function resetDrag(): void {
  dragOffset.value = 0;
  isDraggingPill.value = false;
}

function finishDrag(offset: number): void {
  const container = listRef.value;
  const maxLeft = container
    ? Math.max(0, container.getBoundingClientRect().width - pillWidth.value)
    : 400;
  const releaseLeft = Math.max(0, Math.min(maxLeft, pillLeft.value + offset));

  const target = findTargetTab(offset);
  pillLeft.value = releaseLeft;
  resetDrag();
  suppressClickUntil = performance.now() + 300;

  if (target && target.routeName !== active.value) {
    void router.push(target.to ?? { name: target.routeName }).then(() => nextTick(updatePill));
  } else {
    void nextTick(() => {
      updatePill();
    });
  }
}

let touchStartX = 0;
let touchStartY = 0;
let isTouching = false;
let touchMoved = false;
let touchId: number | undefined;

function onTouchStart(event: TouchEvent): void {
  const touch = event.touches[0];
  if (!touch || event.touches.length !== 1) {
    onTouchCancel();
    return;
  }
  suppressClickUntil = 0;
  touchStartX = touch.clientX;
  touchStartY = touch.clientY;
  touchId = touch.identifier;
  isTouching = true;
  touchMoved = false;
  dragOffset.value = 0;
}

function onTouchMove(event: TouchEvent): void {
  if (!isTouching) return;
  const touch = event.touches[0];
  if (!touch || event.touches.length !== 1 || touch.identifier !== touchId) {
    onTouchCancel();
    return;
  }
  const dx = touch.clientX - touchStartX;
  const dy = touch.clientY - touchStartY;

  if (!touchMoved) {
    if (Math.abs(dy) > 8 && Math.abs(dy) >= Math.abs(dx)) {
      onTouchCancel();
      return;
    }
    if (Math.abs(dx) > 8) {
      touchMoved = true;
      isDraggingPill.value = true;
    }
  }

  if (touchMoved) {
    if (event.cancelable) {
      event.preventDefault();
    }
    dragOffset.value = dx;
  }
}

function onTouchCancel(): void {
  isTouching = false;
  touchId = undefined;
  touchMoved = false;
  resetDrag();
}

function onTouchEnd(event: TouchEvent): void {
  if (!isTouching || event.changedTouches[0]?.identifier !== touchId) return;
  isTouching = false;
  touchId = undefined;
  if (touchMoved) finishDrag(dragOffset.value);
  else resetDrag();
}

let mouseStartX = 0;
let mouseStartY = 0;
let isMouseDown = false;
let mouseMoved = false;

function onMouseDown(event: MouseEvent): void {
  if (event.button !== 0) return;
  suppressClickUntil = 0;
  mouseStartX = event.clientX;
  mouseStartY = event.clientY;
  isMouseDown = true;
  mouseMoved = false;
  dragOffset.value = 0;

  if (typeof window !== 'undefined') {
    window.addEventListener('mousemove', onWindowMouseMove);
    window.addEventListener('mouseup', onWindowMouseUp);
  }
}

function onWindowMouseMove(event: MouseEvent): void {
  if (!isMouseDown) return;
  const dx = event.clientX - mouseStartX;
  const dy = event.clientY - mouseStartY;

  if (!mouseMoved) {
    if (Math.abs(dx) > 8 && Math.abs(dx) > Math.abs(dy)) {
      mouseMoved = true;
      isDraggingPill.value = true;
    }
  }

  if (mouseMoved) {
    dragOffset.value = dx;
  }
}

function onWindowMouseUp(): void {
  if (typeof window !== 'undefined') {
    window.removeEventListener('mousemove', onWindowMouseMove);
    window.removeEventListener('mouseup', onWindowMouseUp);
  }

  if (!isMouseDown) return;
  isMouseDown = false;

  if (mouseMoved) finishDrag(dragOffset.value);
  else resetDrag();
}

function onLinkClick(event: MouseEvent): void {
  if (event.detail > 0 && performance.now() < suppressClickUntil) {
    event.preventDefault();
    event.stopPropagation();
    suppressClickUntil = 0;
  }
}

onMounted(() => {
  void nextTick(() => {
    updateGeometry();
    if (typeof ResizeObserver !== 'undefined' && listRef.value) {
      resizeObserver = new ResizeObserver(updateGeometry);
      resizeObserver.observe(listRef.value);
      for (const el of linkRefs.values()) {
        observeLink(el, 'observe');
      }
    }
  });
  if (typeof window !== 'undefined') {
    window.addEventListener('resize', updateGeometry);
  }
});

onBeforeUnmount(() => {
  resizeObserver?.disconnect();
  if (typeof window !== 'undefined') {
    window.removeEventListener('resize', updateGeometry);
    window.removeEventListener('mousemove', onWindowMouseMove);
    window.removeEventListener('mouseup', onWindowMouseUp);
  }
});

watch([active, sanitizedItems], updateGeometry, { flush: 'post' });

const pillStyle = computed(() => {
  if (!pillReady.value) {
    return { opacity: 0 };
  }
  let currentLeft = pillLeft.value;
  if (isDraggingPill.value) {
    const container = listRef.value;
    const maxLeft = container
      ? Math.max(0, container.getBoundingClientRect().width - pillWidth.value)
      : 400;
    currentLeft = Math.max(0, Math.min(maxLeft, pillLeft.value + dragOffset.value));
  }
  return {
    transform: `translateX(${currentLeft}px)`,
    width: `${pillWidth.value}px`,
    opacity: 1,
  };
});
</script>

<template>
  <nav
    class="app-bottom-nav"
    :class="{ 'app-bottom-nav--dragging': isDraggingPill }"
    :aria-label="$t('nav.primary')"
    @touchstart="onTouchStart"
    @touchmove="onTouchMove"
    @touchend="onTouchEnd"
    @touchcancel="onTouchCancel"
    @mousedown="onMouseDown"
  >
    <div class="app-bottom-nav__inner">
      <ul
        ref="listRef"
        class="app-bottom-nav__list"
      >
        <!-- The animated sliding pill / tablet indicator -->
        <li
          class="app-bottom-nav__pill"
          :class="{ 'app-bottom-nav__pill--dragging': isDraggingPill }"
          :style="pillStyle"
          aria-hidden="true"
        />

        <li
          v-for="item in sanitizedItems"
          :key="item.routeName"
          class="app-bottom-nav__item"
          :style="
            fittedLabel?.routeName === item.routeName
              ? { flexBasis: `${fittedLabel.width}px` }
              : undefined
          "
        >
          <RouterLink
            :ref="(el) => setLinkRef(item.routeName, el)"
            v-tooltip="true"
            class="app-bottom-nav__link"
            :class="{ 'app-bottom-nav__link--active': active === item.routeName }"
            :to="item.to"
            :aria-label="item.badge > 0 ? `${item.label} ${item.badge}` : item.label"
            :aria-current="active === item.routeName ? 'page' : undefined"
            :draggable="false"
            active-class=""
            exact-active-class=""
            @click.capture="onLinkClick"
            @dragstart.prevent
          >
            <span
              class="app-bottom-nav__label"
              :class="{
                'app-bottom-nav__label--visible': fittedLabel?.routeName === item.routeName,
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
                :is="markRaw(item.icon)"
                :size="22"
              />
              <span
                v-if="item.badge > 0"
                class="app-bottom-nav__badge"
              >
                {{ item.badge }}
              </span>
            </span>
          </RouterLink>
        </li>
      </ul>
    </div>
  </nav>
</template>

<style scoped>
.app-bottom-nav {
  position: fixed;
  left: 50%;
  transform: translateX(-50%);
  bottom: max(var(--space-12), calc(env(safe-area-inset-bottom) + var(--space-8)));
  z-index: 800;
  width: min(calc(100% - var(--space-32)), 440px);
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-badge-pill);
  box-shadow:
    0 8px 32px rgba(0, 0, 0, 0.12),
    var(--shadow-popover);
  backdrop-filter: blur(16px);
  -webkit-backdrop-filter: blur(16px);
  padding: var(--space-4) var(--space-6);
  pointer-events: auto;
  user-select: none;
  -webkit-user-select: none;
  -webkit-user-drag: none;
  touch-action: pan-y;
  cursor: grab;
  transition: var(--theme-transition);
}

.app-bottom-nav--dragging {
  cursor: grabbing;
}

.app-bottom-nav__inner {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  height: 52px;
}

.app-bottom-nav__list {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: space-around;
  width: 100%;
  height: 100%;
  list-style: none;
  margin: 0;
  padding: 0;
}

.app-bottom-nav__pill {
  position: absolute;
  top: 50%;
  left: 0;
  height: 42px;
  margin-top: -21px;
  border-radius: var(--radius-badge-pill);
  background: var(--accent-soft);
  border: 1px solid var(--border);
  pointer-events: none;
  box-shadow: 0 2px 10px color-mix(in srgb, var(--accent) 14%, transparent);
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
  flex: 1 1 0;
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
  outline: 2px solid var(--focus-border);
  outline-offset: -2px;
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
  min-width: 16px;
  min-height: 16px;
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
  width: 0;
  visibility: hidden;
  overflow: hidden;
}

.app-bottom-nav__label-text {
  flex: none;
  padding-inline-start: var(--space-6);
  white-space: nowrap;
  font-size: var(--type-body-small-emphasis-size);
  font-weight: var(--type-body-small-emphasis-weight);
  line-height: var(--type-body-small-emphasis-line);
  letter-spacing: var(--type-body-small-emphasis-tracking);
  color: var(--accent-text);
}

.app-bottom-nav__label--visible {
  width: auto;
  visibility: visible;
}

@media (min-width: 768px) {
  .app-bottom-nav {
    display: none;
  }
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
