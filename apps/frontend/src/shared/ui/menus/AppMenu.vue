<script setup lang="ts">
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { readOverlayViewport } from '@/shared/ui/overlays/overlayViewport';
import { computed, getCurrentInstance, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue';
import type { Router } from 'vue-router';
import { Check, ChevronLeft, ChevronRight, X } from '@/shared/ui/icons';
import { searchMenu, type MenuItem } from './types';
import { liveMenus, type MenuLifecycle } from './menuRegistry';

const props = withDefaults(
  defineProps<{
    items: readonly MenuItem[];
    label: string;
    anchor?: HTMLElement | null;
    point?: { x: number; y: number } | null;
    id?: string;
    searchable?: boolean;
    closeOnSelect?: boolean;
    closeOnRouteChange?: boolean;
    initialFocus?: 'first' | 'last' | 'selected';
    size?: 'm' | 's';
    closeOnAnchor?: boolean;
  }>(),
  {
    anchor: null,
    point: null,
    id: undefined,
    searchable: false,
    closeOnSelect: true,
    closeOnRouteChange: true,
    initialFocus: 'first',
    size: 'm',
    closeOnAnchor: false,
  },
);
const router = (getCurrentInstance()?.appContext.config.globalProperties.$router ??
  null) as Router | null;
const open = defineModel<boolean>({ default: false });
const emit = defineEmits<{ select: [item: MenuItem] }>();
const uid = useId();
const menuId = computed(() => props.id ?? `menu-${uid}`);
const layer = ref<HTMLElement | null>(null);
const rendered = ref(false);
const closing = ref(false);
const query = ref('');
const path = ref<MenuItem[]>([]);
const viewport = ref(typeof window === 'undefined' ? 1024 : window.innerWidth);
const panelWidth = ref(280);
const panelMaxHeight = ref<number>();
const positions = ref<{ left: number; top: number }[]>([]);
const drill = computed(() => viewport.value < 768);
const levels = computed(() => {
  if (query.value.trim())
    return [{ items: searchMenu(props.items, query.value), label: props.label, depth: 0 }];
  const all = [
    { items: props.items, label: props.label, depth: 0 },
    ...path.value.map((item, index) => ({
      items: item.children ?? [],
      label: item.label,
      depth: index + 1,
    })),
  ];
  return drill.value ? all.slice(-1) : all;
});
const teleportTarget = computed(() => props.anchor?.closest('[role="dialog"]') ?? 'body');
let previousFocus: HTMLElement | null = null;
let observer: ResizeObserver | undefined;
let frame = 0;
let typeAhead = '';
let typeTime = 0;
let keyboardNavigation = false;
let focusedItemId = '';
let disposed = false;
let historyPushed = false;
let historyToken = '';
let historySerial = 0;
let historyReleaseUntil = 0;
let pendingSelection: AbortController | undefined;
let selectionCommitted = false;
let touchStartX = 0;
let touchStartY = 0;
let touchDepth = 0;
let closeTimer: ReturnType<typeof setTimeout> | undefined;

function panels(): HTMLElement[] {
  return Array.from(layer.value?.querySelectorAll<HTMLElement>('.app-menu__panel') ?? []);
}
function menuItems(panel?: HTMLElement): HTMLElement[] {
  return Array.from(panel?.querySelectorAll<HTMLElement>('[data-menu-id]') ?? []);
}
function focusMenuItem(item: HTMLElement | undefined | null): void {
  if (!item) return;
  item.focus({ preventScroll: true });
  revealMenuItem(item);
}
function revealMenuItem(item: HTMLElement): void {
  const list = item.closest<HTMLElement>('.app-menu__list');
  if (!list) return;
  const row = item.getBoundingClientRect();
  const top = list.getBoundingClientRect().top + list.clientTop;
  const bottom = top + list.clientHeight;
  if (row.top < top) list.scrollTop += row.top - top;
  else if (row.bottom > bottom) list.scrollTop += row.bottom - bottom;
}
function focusItem(panelIndex: number, last = false): void {
  const panel = panels()[panelIndex];
  const items = menuItems(panel);
  focusMenuItem(last ? items.at(-1) : items[0]);
  if (!items.length)
    panel?.querySelector<HTMLInputElement>('input')?.focus({ preventScroll: true });
}
async function clearSearch(): Promise<void> {
  query.value = '';
  await nextTick();
  layer.value?.querySelector<HTMLInputElement>('input')?.focus({ preventScroll: true });
}
function row(id: string): HTMLElement | undefined {
  return panels()
    .flatMap(menuItems)
    .find((button) => button.dataset.menuId === id);
}
function historyState(): Record<string, unknown> | null {
  const state = window.history.state;
  return state !== null && typeof state === 'object' ? state : null;
}
function ownsHistoryEntry(): boolean {
  const state = historyState();
  return historyPushed && state?.appMenu === menuId.value && state?.appMenuToken === historyToken;
}
function pushHistory(): void {
  historySerial += 1;
  historyToken = `${menuId.value}:${historySerial}`;
  window.history.pushState(
    { ...window.history.state, appMenu: menuId.value, appMenuToken: historyToken },
    '',
  );
  historyPushed = true;
}
function dropHistory(): void {
  if (!ownsHistoryEntry()) {
    historyPushed = false;
    historyToken = '';
    return;
  }
  const state: Record<string, unknown> = { ...(historyState() ?? {}) };
  delete state.appMenu;
  delete state.appMenuToken;
  window.history.replaceState(state, '');
  historyPushed = false;
  historyToken = '';
}
function releaseHistory(afterRelease?: () => void): void {
  const ownsEntry = ownsHistoryEntry();
  historyPushed = false;
  historyToken = '';
  if (!ownsEntry) {
    afterRelease?.();
    return;
  }
  historyReleaseUntil = Date.now() + 500;
  if (afterRelease) {
    // Let the router process the overlay's Back before a selection can navigate.
    const selection = new AbortController();
    pendingSelection = selection;
    window.addEventListener(
      'popstate',
      () => {
        pendingSelection = undefined;
        afterRelease();
      },
      { once: true, signal: selection.signal },
    );
  }
  window.history.back();
}
function close(restore = true, afterRelease?: () => void): void {
  releaseHistory(afterRelease);
  open.value = false;
  if (restore) (props.anchor && props.anchor.tabIndex >= 0 ? props.anchor : previousFocus)?.focus();
}
function closeFromHistory(): void {
  if (Date.now() < historyReleaseUntil) {
    // This popstate belongs to the Back we requested, not to the user's Back.
    return;
  }
  if (!open.value || !historyPushed) return;
  historyPushed = false;
  historyToken = '';
  if (drill.value && path.value.length > 0) void back(path.value.length);
  else close();
}
function touchStart(event: TouchEvent): void {
  if (!drill.value || event.touches.length !== 1) return;
  touchStartX = event.touches[0]?.clientX ?? 0;
  touchStartY = event.touches[0]?.clientY ?? 0;
  touchDepth = Number(
    (event.target instanceof Element
      ? event.target.closest<HTMLElement>('[data-menu-depth]')?.dataset.menuDepth
      : undefined) ?? path.value.length,
  );
}
function touchEnd(event: TouchEvent): void {
  if (!drill.value || event.changedTouches.length !== 1) return;
  const touch = event.changedTouches[0];
  if (!touch) return;
  if (touch.clientX - touchStartX < 60 || Math.abs(touch.clientY - touchStartY) > 40) return;
  if (touchDepth > 0) void back(touchDepth);
  else close();
}
async function back(depth: number): Promise<void> {
  const parent = path.value[depth - 1];
  path.value = path.value.slice(0, depth - 1);
  await nextTick();
  layout();
  await nextTick();
  if (parent) focusMenuItem(row(parent.id));
}
async function enter(item: MenuItem, depth: number, focus: boolean): Promise<void> {
  if (item.disabled) return;
  path.value = path.value.slice(0, depth);
  if (item.children?.length) {
    path.value.push(item);
    await nextTick();
    layout();
    await nextTick();
    if (focus) focusItem(panels().length - 1);
  }
}
function isLink(item: MenuItem): boolean {
  return !!router && item.to !== undefined && !item.disabled && !item.children?.length;
}

function linkHref(item: MenuItem): string | undefined {
  return isLink(item) && item.to !== undefined ? router?.resolve(item.to).href : undefined;
}

function activate(item: MenuItem, depth: number, event: MouseEvent | KeyboardEvent): void {
  if (!open.value || selectionCommitted || item.disabled) return;
  if (item.children?.length) {
    void enter(item, depth, true);
    return;
  }
  if (isLink(item) && item.to !== undefined) {
    if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
    event.preventDefault();
    selectionCommitted = true;
    const destination = item.to;
    close(true, () => {
      emit('select', item);
      void router?.push(destination);
    });
    return;
  }
  if (props.closeOnSelect) {
    selectionCommitted = true;
    close(true, () => emit('select', item));
  } else emit('select', item);
}
function hover(item: MenuItem, depth: number, event: PointerEvent): void {
  // Layout changes can dispatch pointerenter under a stationary cursor. Keep
  // the keyboard branch until the user actually moves the pointer.
  if (keyboardNavigation) {
    if (event.type === 'pointerenter' || (!event.movementX && !event.movementY)) return;
    keyboardNavigation = false;
  }
  // A hover must never replace its own row with the mobile/drill panel before click.
  if (
    event.pointerType !== 'mouse' ||
    query.value.trim() ||
    drill.value ||
    (depth + 2) * (panelWidth.value + 8) > viewport.value - 18
  )
    return;
  if (path.value[depth]?.id !== item.id) void enter(item, depth, false);
}
function layout(): void {
  const { left: viewportLeft, top: viewportTop, width, height } = readOverlayViewport();
  const margin = 12;
  const gap = 8;
  const maxHeight = Math.max(1, height - 2 * margin);
  const heightChanged = panelMaxHeight.value !== maxHeight;
  panelMaxHeight.value = maxHeight;
  viewport.value = width;
  const rect = props.anchor?.getBoundingClientRect();
  const anchorWidth = rect?.width ?? 0;
  panelWidth.value = props.point
    ? Math.min(280, width - 2 * margin)
    : Math.min(Math.max(anchorWidth, 220), width - 2 * margin);
  const elements = panels();
  const count = Math.max(1, elements.length);
  const maxEach = Math.max(180, Math.floor((width - 2 * margin - (count - 1) * gap) / count));
  panelWidth.value = Math.min(panelWidth.value, maxEach);
  const w = panelWidth.value;
  const total = count * (w + gap) - gap;
  const x = props.point?.x ?? rect?.left ?? viewportLeft + margin;
  const right = x + total <= viewportLeft + width - margin;
  const left = x + w - total >= viewportLeft + margin;
  const origin =
    right || !left
      ? Math.min(
          Math.max(viewportLeft + margin, x),
          Math.max(viewportLeft + margin, viewportLeft + width - total - margin),
        )
      : Math.min(x, viewportLeft + width - w - margin);
  const down = props.point?.y ?? rect?.bottom ?? viewportTop + margin;
  let top = down + (props.point ? 0 : 6);
  positions.value = elements.map((panel, index) => {
    const panelHeight = Math.min(panel.offsetHeight, maxHeight);
    if (index > 0) {
      const parent = path.value[index - 1];
      const parentRow = parent ? row(parent.id) : undefined;
      const parentPanel = elements[index - 1];
      top =
        parentRow && parentPanel
          ? top + parentRow.getBoundingClientRect().top - parentPanel.getBoundingClientRect().top
          : top;
    } else if (
      !props.point &&
      rect &&
      top + panelHeight > viewportTop + height - margin &&
      rect.top - panelHeight - 6 >= viewportTop + margin
    ) {
      top = rect.top - panelHeight - 6;
    }
    top = Math.max(
      viewportTop + margin,
      Math.min(top, viewportTop + height - panelHeight - margin),
    );
    return { left: origin + (right || !left ? index : -index) * (w + gap), top };
  });
  if (heightChanged)
    void nextTick(() => {
      const focused = document.activeElement;
      if (
        focused instanceof HTMLElement &&
        focused.dataset.menuId &&
        layer.value?.contains(focused)
      )
        revealMenuItem(focused);
    });
}
function scheduleLayout(event?: Event): void {
  if (disposed || !open.value) return;
  if (
    event?.type === 'scroll' &&
    event.target instanceof Node &&
    layer.value?.contains(event.target)
  ) {
    // Scrolling a parent list invalidates its hovered row alignment.
    const panel =
      event.target instanceof HTMLElement
        ? event.target.closest<HTMLElement>('[data-menu-depth]')
        : null;
    if (!drill.value && panel && Number(panel.dataset.menuDepth) < path.value.length)
      path.value = path.value.slice(0, Number(panel.dataset.menuDepth));
  }
  cancelAnimationFrame(frame);
  frame = requestAnimationFrame(layout);
}
function isAnchorLabel(target: Node): boolean {
  if (!(target instanceof Element) || props.anchor === null) return false;
  const label = target.closest('label');
  if (!(label instanceof HTMLLabelElement)) return false;
  return (
    label.control === props.anchor || (props.anchor.id !== '' && label.htmlFor === props.anchor.id)
  );
}
function outside(event: PointerEvent): void {
  const target = event.target;
  if (!(target instanceof Node) || layer.value?.contains(target)) return;
  if (!props.closeOnAnchor && (props.anchor?.contains(target) || isAnchorLabel(target))) return;
  close(false);
}
function onKeydown(event: KeyboardEvent): void {
  if (!open.value || disposed) return;
  const target = event.target instanceof HTMLElement ? event.target : null;
  if (event.key === 'Escape') {
    event.preventDefault();
    event.stopImmediatePropagation();
    const depth = Number(
      target?.closest<HTMLElement>('[data-menu-depth]')?.dataset.menuDepth ?? path.value.length,
    );
    if (depth && !query.value) void back(depth);
    else close();
    return;
  }
  if (!target || !layer.value?.contains(target)) return;
  keyboardNavigation = true;
  focusedItemId = target.dataset.menuId ?? focusedItemId;
  if (event.key === 'Tab' && !event.ctrlKey && !event.metaKey) {
    // Let the browser advance from the trigger in its original form/dialog order.
    close();
    return;
  }
  const panel = target.closest<HTMLElement>('.app-menu__panel');
  if (!panel) return;
  const panelIndex = panels().indexOf(panel);
  const items = menuItems(panel);
  const current = items.indexOf(target);
  const depth = Number(panel.dataset.menuDepth);
  if (target instanceof HTMLInputElement && !['ArrowDown', 'ArrowUp'].includes(event.key)) return;
  let index = current;
  switch (event.key) {
    case 'ArrowDown':
      index = current < 0 ? 0 : (current + 1) % items.length;
      break;
    case 'ArrowUp':
      index = current < 0 ? items.length - 1 : (current - 1 + items.length) % items.length;
      break;
    case 'Home':
      index = 0;
      break;
    case 'End':
      index = items.length - 1;
      break;
    case 'ArrowLeft':
      if (depth) {
        event.preventDefault();
        void back(depth);
      }
      return;
    case 'ArrowRight': {
      const item = levels.value[panelIndex]?.items.find(
        (item) => item.id === target.dataset.menuId,
      );
      if (item?.children?.length) {
        event.preventDefault();
        void enter(item, depth, true);
      }
      return;
    }
    default:
      if (
        event.key.length !== 1 ||
        event.ctrlKey ||
        event.metaKey ||
        event.altKey ||
        event.key === ' '
      )
        return;
      typeAhead = Date.now() - typeTime > 600 ? event.key : typeAhead + event.key;
      typeTime = Date.now();
      index = items.findIndex(
        (item, index) =>
          index > current &&
          item.textContent?.trim().toLocaleLowerCase().startsWith(typeAhead.toLocaleLowerCase()),
      );
      if (index < 0)
        index = items.findIndex((item) =>
          item.textContent?.trim().toLocaleLowerCase().startsWith(typeAhead.toLocaleLowerCase()),
        );
  }
  event.preventDefault();
  focusMenuItem(items[index]);
}
function clearCloseTimer(): void {
  if (closeTimer !== undefined) {
    clearTimeout(closeTimer);
    closeTimer = undefined;
  }
}
function finishClose(): void {
  clearCloseTimer();
  closing.value = false;
  rendered.value = false;
  liveMenus.delete(lifecycle);
}
function transitionDuration(value: string): number {
  return value.split(',').reduce((longest, part) => {
    const trimmed = part.trim();
    const numeric = Number.parseFloat(trimmed) || 0;
    const duration = trimmed.endsWith('ms') ? numeric : numeric * 1000;
    return Math.max(longest, duration);
  }, 0);
}
function beginClose(): void {
  if (!rendered.value) {
    finishClose();
    return;
  }
  closing.value = true;
  void nextTick(() => {
    if (open.value || !rendered.value) return;
    const duration =
      layer.value === null
        ? 120
        : transitionDuration(getComputedStyle(layer.value).transitionDuration);
    if (duration <= 0) {
      finishClose();
      return;
    }
    closeTimer = setTimeout(finishClose, duration + 40);
  });
}
const lifecycle: MenuLifecycle = {
  dismiss(): void {
    if (open.value) open.value = false;
    finishClose();
  },
};
function cleanup(): void {
  document.removeEventListener('pointerdown', outside, true);
  document.removeEventListener('keydown', onKeydown, true);
  window.removeEventListener('resize', scheduleLayout);
  window.removeEventListener('scroll', scheduleLayout, true);
  window.removeEventListener('popstate', closeFromHistory);
  window.visualViewport?.removeEventListener('resize', scheduleLayout);
  window.visualViewport?.removeEventListener('scroll', scheduleLayout);
  observer?.disconnect();
  cancelAnimationFrame(frame);
}
watch(
  open,
  async (value) => {
    cleanup();
    if (!value) {
      releaseHistory();
      beginClose();
      return;
    }
    clearCloseTimer();
    closing.value = false;
    selectionCommitted = false;
    liveMenus.forEach((menu) => {
      if (menu !== lifecycle) menu.dismiss();
    });
    liveMenus.add(lifecycle);
    rendered.value = true;
    previousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    query.value = '';
    path.value = [];
    typeAhead = '';
    keyboardNavigation = false;
    focusedItemId = '';
    await nextTick();
    if (!open.value || disposed) return;
    layout();
    await nextTick();
    layout();
    if (props.searchable && props.initialFocus !== 'last')
      layer.value?.querySelector<HTMLInputElement>('input')?.focus({ preventScroll: true });
    else {
      const selected =
        props.initialFocus === 'selected'
          ? panels()[0]?.querySelector<HTMLElement>('[aria-checked="true"]')
          : null;
      if (selected) focusMenuItem(selected);
      else focusItem(0, props.initialFocus === 'last');
    }
    document.addEventListener('pointerdown', outside, true);
    document.addEventListener('keydown', onKeydown, true);
    window.addEventListener('resize', scheduleLayout);
    window.addEventListener('scroll', scheduleLayout, true);
    window.addEventListener('popstate', closeFromHistory);
    window.visualViewport?.addEventListener('resize', scheduleLayout);
    window.visualViewport?.addEventListener('scroll', scheduleLayout);
    if (
      window.innerWidth < 768 &&
      !historyPushed &&
      typeof window.history.pushState === 'function'
    ) {
      pushHistory();
    }
    if (typeof ResizeObserver !== 'undefined') {
      observer = new ResizeObserver(() => scheduleLayout());
      panels().forEach((panel) => observer?.observe(panel));
    }
  },
  { immediate: true },
);
// A resize can replace the cascade with a taller drill panel. Measure the new
// DOM before clamping its position, and observe the replacement panel as well.
watch(levels, async () => {
  await nextTick();
  if (!open.value || disposed) return;
  layout();
  observer?.disconnect();
  panels().forEach((panel) => observer?.observe(panel));
  if (keyboardNavigation && !layer.value?.contains(document.activeElement)) {
    const item = focusedItemId ? row(focusedItemId) : undefined;
    if (item) focusMenuItem(item);
    else focusItem(panels().length - 1);
  }
});
watch(query, async () => {
  const input =
    document.activeElement instanceof HTMLInputElement &&
    layer.value?.contains(document.activeElement)
      ? document.activeElement
      : null;
  const start = input?.selectionStart ?? null;
  const end = input?.selectionEnd ?? null;
  path.value = [];
  await nextTick();
  layout();
  if (input) {
    const replacement = layer.value?.querySelector<HTMLInputElement>('input');
    replacement?.focus({ preventScroll: true });
    if (start !== null && end !== null) replacement?.setSelectionRange(start, end);
  }
});
watch(
  () => props.items,
  () => {
    if (open.value) scheduleLayout();
  },
);
watch(
  () => router?.currentRoute.value.fullPath,
  (value, previous) => {
    if (props.closeOnRouteChange && value !== previous && open.value) {
      dropHistory();
      open.value = false;
    }
  },
);
onBeforeUnmount(() => {
  disposed = true;
  pendingSelection?.abort();
  dropHistory();
  liveMenus.delete(lifecycle);
  clearCloseTimer();
  cleanup();
});
</script>

<template>
  <Teleport :to="teleportTarget">
    <div
      v-if="rendered"
      :id="`${menuId}-layer`"
      ref="layer"
      class="app-menu"
      :class="{ 'app-menu--closing': closing }"
      :aria-hidden="closing ? 'true' : undefined"
      :inert="closing || undefined"
      @contextmenu.prevent
      @touchstart.passive="touchStart"
      @touchend="touchEnd"
    >
      <section
        v-for="(level, index) in levels"
        :key="level.depth"
        class="app-menu__panel"
        :class="{ 'app-menu__panel--s': size === 's' }"
        :data-menu-depth="level.depth"
        :style="{
          width: `${panelWidth}px`,
          maxHeight: panelMaxHeight === undefined ? undefined : `${panelMaxHeight}px`,
          left: `${positions[index]?.left ?? 12}px`,
          top: `${positions[index]?.top ?? 12}px`,
        }"
      >
        <header
          v-if="(level.depth && drill) || (searchable && (!level.depth || drill))"
          class="app-menu__header"
          :class="{ 'app-menu__header--nested': level.depth }"
        >
          <button
            v-if="level.depth && drill"
            type="button"
            class="app-menu__back"
            @click="back(level.depth)"
          >
            <ChevronLeft
              :size="18"
              aria-hidden="true"
            />
            <span>
              {{ $t('menus.back') }}
              <small>{{ level.label }}</small>
            </span>
          </button>
          <div
            v-if="searchable && (!level.depth || drill)"
            class="app-menu__search"
          >
            <input
              v-model="query"
              type="search"
              :aria-label="$t('menus.search')"
              :placeholder="$t('menus.search')"
              autocomplete="off"
            />
            <button
              v-tooltip="true"
              v-if="query"
              type="button"
              :aria-label="$t('menus.clearSearch')"
              @click="clearSearch"
            >
              <X
                :size="16"
                aria-hidden="true"
              />
            </button>
          </div>
        </header>
        <ul
          :id="index === 0 ? menuId : `${menuId}-${level.depth}`"
          role="menu"
          :aria-label="level.label"
          class="app-menu__list"
        >
          <li
            v-for="item in level.items"
            :key="item.id"
            :role="item.kind === 'separator' ? 'separator' : 'none'"
            :class="{ 'app-menu__separator': item.kind === 'separator' }"
          >
            <span
              v-if="item.kind === 'group'"
              class="app-menu__group"
            >
              {{ item.label }}
            </span>
            <component
              v-else-if="item.kind !== 'separator'"
              :is="isLink(item) ? 'a' : 'button'"
              :type="isLink(item) ? undefined : 'button'"
              :href="linkHref(item)"
              :data-menu-id="item.id"
              tabindex="-1"
              :role="item.checkType ? `menuitem${item.checkType}` : 'menuitem'"
              :aria-checked="item.checkType ? !!item.checked : undefined"
              :aria-disabled="item.disabled || undefined"
              :aria-haspopup="item.children?.length ? 'menu' : undefined"
              :aria-expanded="item.children?.length ? path[level.depth]?.id === item.id : undefined"
              :aria-controls="
                item.children?.length && path[level.depth]?.id === item.id
                  ? `${menuId}-${level.depth + 1}`
                  : undefined
              "
              :aria-owns="
                item.children?.length && path[level.depth]?.id === item.id && !drill
                  ? `${menuId}-${level.depth + 1}`
                  : undefined
              "
              class="app-menu__item"
              :class="{ 'app-menu__item--danger': item.danger }"
              @click="activate(item, level.depth, $event)"
              @keydown.space="isLink(item) && activate(item, level.depth, $event)"
              @pointerenter="hover(item, level.depth, $event)"
              @pointermove="hover(item, level.depth, $event)"
              @focus="focusedItemId = item.id"
            >
              <component
                :is="item.icon"
                v-if="item.icon"
                :size="18"
                aria-hidden="true"
              />
              <span class="app-menu__text">
                <span>{{ item.label }}</span>
                <small v-if="item.description">{{ item.description }}</small>
              </span>
              <kbd v-if="item.shortcut">{{ item.shortcut }}</kbd>
              <Check
                v-if="item.checked"
                :size="18"
                aria-hidden="true"
              />
              <ChevronRight
                v-if="item.children?.length"
                :size="18"
                aria-hidden="true"
              />
            </component>
          </li>
        </ul>
        <p
          v-if="!level.items.length"
          class="app-menu__empty"
          role="status"
        >
          {{ $t('menus.noResults') }}
        </p>
        <slot name="footer" />
      </section>
    </div>
  </Teleport>
</template>

<style scoped>
.app-menu {
  position: fixed;
  inset: 0;
  z-index: var(--z-menu);
  pointer-events: none;
}
.app-menu__panel {
  position: fixed;
  display: flex;
  flex-direction: column;
  max-height: calc(100dvh - 24px);
  pointer-events: auto;
  padding: var(--space-6);
  color: var(--text-1);
  background: var(--surface);
  border: 1px solid var(--border-strong);
  border-radius: var(--radius-control-l);
  box-shadow: var(--shadow-popover);
  transition: var(--theme-transition);
}
.app-menu {
  animation: menu-layer-enter var(--motion-enter-duration) var(--motion-ease);
}
.app-menu__panel {
  animation: menu-panel-enter var(--motion-enter-duration) var(--motion-ease);
}
.app-menu--closing {
  pointer-events: none;
  opacity: 0;
  transition:
    var(--theme-transition),
    opacity var(--motion-leave-duration) var(--motion-ease);
}
.app-menu--closing .app-menu__panel {
  pointer-events: none;
  opacity: 0;
  transform: translateY(var(--space-4));
  transition:
    var(--theme-transition),
    opacity var(--motion-leave-duration) var(--motion-ease),
    transform var(--motion-leave-duration) var(--motion-ease);
}
@keyframes menu-layer-enter {
  from {
    opacity: 0;
  }
}
@keyframes menu-panel-enter {
  from {
    opacity: 0;
    transform: translateY(var(--space-4));
  }
}
.app-menu__header {
  display: grid;
  gap: var(--space-6);
  padding: var(--space-4);
  transition: var(--theme-transition);
}
.app-menu__header--nested {
  border-bottom: 1px solid var(--border);
}
.app-menu__back,
.app-menu__search {
  display: flex;
  gap: var(--space-8);
  align-items: center;
  min-width: 0;
}
.app-menu__back {
  padding: var(--space-8);
  text-align: left;
}
.app-menu__back span {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.app-menu__back small {
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  color: var(--text-2);
  transition: var(--theme-transition);
}
.app-menu__search {
  border: 1px solid var(--border);
  border-radius: var(--radius-control-s);
  padding: var(--space-6) var(--space-8);
  background: var(--bg);
  transition: var(--theme-transition);
}
.app-menu__search:focus-within {
  border-color: var(--focus-border);
  box-shadow: inset 0 0 0 1px var(--focus-border);
  transition: var(--theme-transition);
}
.app-menu__search input {
  width: 100%;
  min-width: 0;
  border: 0;
  outline: none;
  appearance: none;
  background: transparent;
  color: inherit;
  font: inherit;
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
}
.app-menu__search input:focus-visible {
  box-shadow: none;
}
.app-menu__search input::-webkit-search-cancel-button {
  display: none;
}
.app-menu__search button {
  display: flex;
  padding: var(--space-4);
  border-radius: var(--radius-control-s);
}
.app-menu__search button:hover {
  background: var(--surface-hover);
}
.app-menu__list {
  overflow-y: auto;
  overscroll-behavior: contain;
  min-height: 0;
  margin: 0;
  padding: 0;
  list-style: none;
}
.app-menu__item,
.app-menu__back {
  width: 100%;
  min-height: var(--button-height-m);
  border: 0;
  border-radius: var(--radius-control-s);
  background: transparent;
  color: inherit;
  cursor: pointer;
  font: inherit;
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  transition: var(--theme-transition);
}
.app-menu__item {
  display: flex;
  align-items: center;
  gap: var(--gap-s);
  padding: var(--space-8) var(--space-12);
  text-align: left;
  text-decoration: none;
}
.app-menu__item:hover,
.app-menu__item:focus,
.app-menu__back:hover,
.app-menu__item[aria-expanded='true'] {
  background: var(--surface-hover);
  outline: none;
  transition: var(--theme-transition);
}
.app-menu__item[aria-checked='true'] {
  color: var(--accent-text);
  background: var(--accent-soft);
  transition: var(--theme-transition);
}
.app-menu__item--danger {
  color: var(--danger-text);
}
.app-menu__item--danger:hover,
.app-menu__item--danger:focus {
  background: var(--danger-soft);
}
.app-menu__item:focus-visible,
.app-menu__back:focus-visible {
  box-shadow: inset 0 0 0 2px var(--focus-border);
  transition: var(--theme-transition);
}
.app-menu__item[aria-disabled='true'] {
  opacity: 0.45;
  cursor: not-allowed;
}
.app-menu__panel--s {
  padding: var(--space-4);
  border-radius: var(--radius-control-m);
}
.app-menu__panel--s .app-menu__header {
  padding: var(--space-2);
  gap: var(--space-4);
}
.app-menu__panel--s .app-menu__item,
.app-menu__panel--s .app-menu__back {
  min-height: 30px;
  padding: var(--space-4) var(--space-8);
  gap: var(--space-6);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
}
.app-menu__panel--s .app-menu__item svg {
  width: 16px;
  height: 16px;
}
.app-menu__panel--s .app-menu__search {
  padding: var(--space-4) var(--space-6);
}
.app-menu__panel--s .app-menu__search input {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
}
.app-menu__item > svg {
  flex: 0 0 auto;
}
.app-menu__text {
  flex: 1;
  min-width: 0;
  overflow-wrap: anywhere;
}
.app-menu__text small {
  display: block;
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  transition: var(--theme-transition);
}
.app-menu__item kbd {
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  letter-spacing: var(--type-body-caption-tracking);
  line-height: var(--type-body-caption-line);
  color: var(--text-3);
  white-space: nowrap;
  transition: var(--theme-transition);
}
.app-menu__separator {
  border-top: 1px solid var(--border);
  margin: var(--space-6);
  transition: var(--theme-transition);
}
.app-menu__group,
.app-menu__empty {
  display: block;
  color: var(--text-2);
  padding: var(--space-8) var(--space-12);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  transition: var(--theme-transition);
}
</style>
