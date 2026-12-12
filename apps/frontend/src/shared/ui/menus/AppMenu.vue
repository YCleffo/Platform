<script setup lang="ts">
import {
  ANCHORED_PANEL_GAP,
  ANCHORED_PANEL_MARGIN,
  anchoredPanelWidth,
  isOverlayAnchorVisible,
  readOverlayViewport,
} from '@/shared/ui/overlays/overlayViewport';
import {
  computed,
  getCurrentInstance,
  nextTick,
  onBeforeUnmount,
  ref,
  Teleport,
  useId,
  watch,
} from 'vue';
import type { Router } from 'vue-router';
import { AppIcon, Check, ChevronLeft, ChevronRight, X } from '@/shared/ui/icons';
import {
  CONTEXT_MENU_LONG_PRESS_MS,
  CONTEXT_MENU_MODAL_QUERY,
  CONTEXT_MENU_PRESS_SLOP,
  MENU_PANEL_WIDTH,
  searchMenu,
  type MenuContext,
  type MenuItem,
} from './types';
import AppNavRail from '@/shared/ui/navigation/AppNavRail.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import { registerOverlay, type ReleaseOverlay } from '@/shared/ui/overlays/overlayStack';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { matchesShortcut, shortcutAria, shortcutLabel } from '@/shared/navigation/shortcuts';
import { useAppearance } from '@/app/appearance';
import { useMediaQuery } from '@/shared/composables/useMediaQuery';

const props = withDefaults(
  defineProps<{
    items: readonly MenuItem[];
    quickActions?: readonly MenuItem[];
    label: string;
    anchor?: HTMLElement | null;
    anchorBox?: HTMLElement | null;
    minimumWidth?: number;
    point?: { x: number; y: number } | null;
    id?: string;
    searchable?: boolean;
    closeOnSelect?: boolean;
    closeOnRouteChange?: boolean;
    initialFocus?: 'first' | 'last' | 'selected';
    size?: 'm' | 's';
    visibleRows?: number;
    previewAfterScroll?: boolean;
    closeOnAnchor?: boolean;
    contextMenu?: boolean;
    menuContext?: MenuContext;
    source?: HTMLElement | null;
  }>(),
  {
    quickActions: () => [],
    anchor: null,
    anchorBox: null,
    minimumWidth: undefined,
    point: null,
    id: undefined,
    searchable: false,
    closeOnSelect: true,
    closeOnRouteChange: true,
    initialFocus: 'first',
    size: 'm',
    visibleRows: undefined,
    previewAfterScroll: false,
    closeOnAnchor: false,
    contextMenu: false,
    menuContext: undefined,
    source: null,
  },
);
const router = (getCurrentInstance()?.appContext.config.globalProperties.$router ??
  null) as Router | null;
const open = defineModel<boolean>({ default: false });
const { appearance, reducedMotion } = useAppearance();
const emit = defineEmits<{
  select: [item: MenuItem, context?: MenuContext];
  hover: [item: MenuItem | null];
}>();
const uid = useId();
const menuId = computed(() => props.id ?? `menu-${uid}`);
const mobile = useMediaQuery(CONTEXT_MENU_MODAL_QUERY);
const isModal = computed(() => props.contextMenu && mobile.value);
const layer = ref<HTMLElement | null>(null);
const query = ref('');
const path = ref<MenuItem[]>([]);
const viewport = ref(typeof window === 'undefined' ? 1024 : window.innerWidth);
const panelWidth = ref(MENU_PANEL_WIDTH);
const panelMaxHeight = ref<number>();
const positions = ref<{ left: number; top: number }[]>([]);
const fieldCascadeRoom = ref(Infinity);
const cascadeOverlap = 3;
const cascadeStride = (width: number) => Math.max(0, width - cascadeOverlap);
const fitsFieldCascade = (depth: number) =>
  depth * cascadeStride(panelWidth.value) <= fieldCascadeRoom.value + 0.5;
const drill = computed(
  () => isModal.value || viewport.value < 768 || !fitsFieldCascade(path.value.length),
);
function menuLevel(items: readonly MenuItem[], label: string, depth: number) {
  return { items, label, depth, choices: items.some((item) => item.checkType) };
}
const levels = computed(() => {
  if (query.value.trim()) return [menuLevel(searchMenu(props.items, query.value), props.label, 0)];
  const all = [
    menuLevel(props.items, props.label, 0),
    ...path.value.map((item, index) => menuLevel(item.children ?? [], item.label, index + 1)),
  ];
  return drill.value ? all.slice(-1) : all;
});
const teleportTarget = computed(() => props.anchor?.closest('[role="dialog"]') ?? 'body');
const host = computed(() => (isModal.value ? AppDialog : Teleport));
const hostProps = computed(() =>
  isModal.value
    ? {
        id: `${menuId.value}-dialog`,
        title: props.label,
        previewSource: props.source,
        centered: true,
        size: 's' as const,
        modelValue: open.value,
        onContextmenu: keepMenuOpen,
      }
    : { to: teleportTarget.value },
);
let previousFocus: HTMLElement | null = null;
let observer: ResizeObserver | undefined;
let frame = 0;
let checkAnchorOnLayout = false;
let typeAhead = '';
let typeTime = 0;
let keyboardNavigation = false;
const focusedItemId = ref('');
let disposed = false;
let historyPushed = false;
let historyToken = '';
let historySerial = 0;
let historyReleaseUntil = 0;
let pendingSelection: AbortController | undefined;
let selectionCommitted = false;
let touchOrigin: { touch: Touch; time: number; depth: number } | undefined;
let unregisterOverlay: ReleaseOverlay | undefined;
let branchTimer: ReturnType<typeof setTimeout> | undefined;

function keepMenuOpen(event: MouseEvent): void {
  event.stopPropagation();
  if (
    event.shiftKey ||
    (event.target instanceof HTMLInputElement && event.target.type === 'search')
  )
    return;
  event.preventDefault();
}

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
  if (isModal.value) {
    item.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    return;
  }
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
function claimHistory(reuse: boolean): void {
  historySerial += 1;
  historyToken = `${menuId.value}:${historySerial}`;
  const state = { ...window.history.state, appMenu: menuId.value, appMenuToken: historyToken };
  if (reuse) window.history.replaceState(state, '');
  else window.history.pushState(state, '');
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
  if (restore && !isModal.value) {
    (props.anchor && props.anchor.tabIndex >= 0 ? props.anchor : previousFocus)?.focus({
      preventScroll: true,
    });
  }
}
function dismissModal(value: boolean): void {
  if (!value) close(false);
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
  const touch = event.touches.length === 1 ? event.touches[0] : undefined;
  touchOrigin = touch
    ? {
        touch,
        time: event.timeStamp,
        depth: Number(
          (event.target instanceof Element
            ? event.target.closest<HTMLElement>('[data-menu-depth]')?.dataset.menuDepth
            : undefined) ?? path.value.length,
        ),
      }
    : undefined;
}
function touchEnd(event: TouchEvent): void {
  const origin = touchOrigin;
  touchOrigin = undefined;
  const touch = event.changedTouches.length === 1 ? event.changedTouches[0] : undefined;
  if (!touch || !origin || touch.identifier !== origin.touch.identifier) return;
  const deltaX = touch.clientX - origin.touch.clientX;
  const deltaY = Math.abs(touch.clientY - origin.touch.clientY);
  if (
    event.timeStamp - origin.time >= CONTEXT_MENU_LONG_PRESS_MS &&
    Math.abs(deltaX) <= CONTEXT_MENU_PRESS_SLOP &&
    deltaY <= CONTEXT_MENU_PRESS_SLOP &&
    !(event.target instanceof HTMLInputElement)
  ) {
    event.preventDefault();
    return;
  }
  if (!drill.value || deltaX < 60 || deltaY > 40) return;
  if (origin.depth > 0) void back(origin.depth);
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
  const context = props.menuContext;
  const select = () => {
    if (context) emit('select', item, context);
    else emit('select', item);
  };
  if (isLink(item) && item.to !== undefined) {
    if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
    if (item.newTab) {
      if (event instanceof KeyboardEvent && event.currentTarget instanceof HTMLAnchorElement) {
        event.preventDefault();
        event.currentTarget.click();
        return;
      }
      selectionCommitted = true;
      close(true, select);
      return;
    }
    event.preventDefault();
    selectionCommitted = true;
    const destination = item.to;
    close(true, () => {
      select();
      void router?.push(destination);
    });
    return;
  }
  if (props.closeOnSelect) {
    selectionCommitted = true;
    close(true, select);
  } else select();
}
function cancelBranchDismiss(): void {
  clearTimeout(branchTimer);
  branchTimer = undefined;
}
function dismissBranches(depth: number): void {
  cancelBranchDismiss();
  if (path.value.length <= depth || drill.value || keyboardNavigation) return;
  branchTimer = setTimeout(() => {
    if (open.value && !drill.value && !keyboardNavigation) path.value = path.value.slice(0, depth);
  }, 180);
}
function leaveBranch(event: PointerEvent): void {
  if (event.pointerType === 'mouse') dismissBranches(0);
}
let hoveredOption: MenuItem | null = null;
let previewTimer: ReturnType<typeof setTimeout> | undefined;
let previewPointer: { x: number; y: number } | null = null;
function previewOption(item: MenuItem | null): void {
  if (hoveredOption === item) return;
  hoveredOption = item;
  emit('hover', item);
}
function stopPreviewDelay(): void {
  clearTimeout(previewTimer);
  previewTimer = undefined;
  previewPointer = null;
}
function leavePreview(event: PointerEvent): void {
  if (event.pointerType !== 'mouse') return;
  previewPointer = null;
  if (!previewTimer) previewOption(null);
}
function scrollPreview(event: Event): void {
  if (!props.previewAfterScroll) {
    previewOption(null);
    return;
  }
  const list = event.currentTarget;
  clearTimeout(previewTimer);
  previewTimer = setTimeout(() => {
    previewTimer = undefined;
    if (!open.value || !previewPointer || !(list instanceof HTMLElement)) {
      previewOption(null);
      return;
    }
    const target = document.elementFromPoint(previewPointer.x, previewPointer.y);
    const row = target?.closest<HTMLElement>('[data-menu-id]');
    const item =
      row && list.contains(row)
        ? levels.value
            .flatMap((level) => level.items)
            .find((entry) => entry.id === row.dataset.menuId)
        : undefined;
    previewOption(item && !item.disabled && !item.children?.length ? item : null);
  }, 160);
}
function hover(item: MenuItem, depth: number, event: PointerEvent): void {
  // A resize or overlapping panel can move a row under a stationary cursor.
  // Only actual mouse motion changes the branch by hovering.
  if (event.pointerType !== 'mouse' || (!event.movementX && !event.movementY)) return;
  keyboardNavigation = false;
  if (props.previewAfterScroll) previewPointer = { x: event.clientX, y: event.clientY };
  if (!previewTimer) previewOption(!item.disabled && !item.children?.length ? item : null);
  // A hover must never replace its own row with the mobile/drill panel before click.
  if (
    query.value.trim() ||
    drill.value ||
    !fitsFieldCascade(depth + 1) ||
    panelWidth.value + (depth + 1) * cascadeStride(panelWidth.value) >
      viewport.value - 2 * ANCHORED_PANEL_MARGIN
  )
    return;
  if (!item.children?.length) {
    if (!branchTimer) dismissBranches(depth);
    return;
  }
  cancelBranchDismiss();
  if (path.value[depth]?.id !== item.id) void enter(item, depth, false);
}
function layout(): void {
  if (isModal.value) return;
  const { left: viewportLeft, top: viewportTop, width, height } = readOverlayViewport();
  const margin = ANCHORED_PANEL_MARGIN;
  const maxHeight = Math.max(1, height - 2 * margin);
  const heightChanged = panelMaxHeight.value !== maxHeight;
  panelMaxHeight.value = maxHeight;
  viewport.value = width;
  const rect = (props.anchorBox ?? props.anchor)?.getBoundingClientRect();
  const anchorWidth = rect?.width ?? 0;
  panelWidth.value = props.point
    ? Math.min(MENU_PANEL_WIDTH, width - 2 * margin)
    : anchoredPanelWidth(
        anchorWidth,
        props.minimumWidth ?? (props.anchorBox ? 0 : MENU_PANEL_WIDTH),
        width,
      );
  const elements = panels();
  const anchorX = props.point?.x ?? rect?.left ?? viewportLeft + margin;
  const viewportRight = viewportLeft + width - margin;
  const minX = viewportLeft + margin;
  const fieldX = Math.max(minX, Math.min(anchorX, viewportRight - panelWidth.value));
  fieldCascadeRoom.value = props.anchorBox
    ? Math.max(fieldX - minX, viewportRight - fieldX - panelWidth.value)
    : Infinity;
  const count = drill.value ? 1 : Math.max(1, elements.length);
  if (!props.anchorBox) {
    const maxEach = Math.max(
      180,
      Math.floor((width - 2 * margin + (count - 1) * cascadeOverlap) / count),
    );
    panelWidth.value = Math.min(panelWidth.value, maxEach);
  }
  const w = panelWidth.value;
  const stride = cascadeStride(w);
  const total = w + (count - 1) * stride;
  const x = props.anchorBox ? fieldX : anchorX;
  const right = x + total <= viewportRight + 0.5;
  const left = x + w - total >= minX - 0.5;
  const origin = props.anchorBox
    ? fieldX
    : right || !left
      ? Math.min(Math.max(minX, x), Math.max(minX, viewportLeft + width - total - margin))
      : Math.min(x, viewportRight - w);
  const down = props.point?.y ?? rect?.bottom ?? viewportTop + margin;
  let top = down + (props.point ? 0 : ANCHORED_PANEL_GAP);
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
      rect.top - panelHeight - ANCHORED_PANEL_GAP >= viewportTop + margin
    ) {
      top = rect.top - panelHeight - ANCHORED_PANEL_GAP;
    }
    top = Math.max(
      viewportTop + margin,
      Math.min(top, viewportTop + height - panelHeight - margin),
    );
    // Later panels paint over their parent's edge without leaving a pointer gap.
    return { left: origin + (right || !left ? index : -index) * stride, top };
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
  if (event?.type === 'scroll') {
    const target = event.target;
    if (target instanceof Element && layer.value?.contains(target)) {
      // Scrolling a parent list invalidates its hovered row alignment.
      const panel = target.closest<HTMLElement>('[data-menu-depth]');
      if (!drill.value && panel && Number(panel.dataset.menuDepth) < path.value.length)
        path.value = path.value.slice(0, Number(panel.dataset.menuDepth));
    } else {
      checkAnchorOnLayout = true;
    }
  }
  cancelAnimationFrame(frame);
  frame = requestAnimationFrame(() => {
    const anchor = props.anchorBox ?? props.anchor;
    const check = checkAnchorOnLayout;
    checkAnchorOnLayout = false;
    if (check && !props.point && anchor && !isOverlayAnchorVisible(anchor)) {
      close(Boolean(layer.value?.contains(document.activeElement)));
      return;
    }
    layout();
  });
}
function isAnchorLabel(target: Node): boolean {
  return target instanceof Element && target.closest('label')?.control === props.anchor;
}
function escape(event: KeyboardEvent): void {
  const target = event.target;
  const depth = Number(
    (target instanceof HTMLElement && layer.value?.contains(target)
      ? target.closest<HTMLElement>('[data-menu-depth]')?.dataset.menuDepth
      : undefined) ?? path.value.length,
  );
  if (depth && !query.value) void back(depth);
  else close();
}
function onKeydown(event: KeyboardEvent): void {
  if (!open.value || disposed) return;
  const target = event.target instanceof HTMLElement ? event.target : null;
  if (!target || !layer.value?.contains(target)) return;
  if (
    !(target instanceof HTMLInputElement) &&
    (event.key === 'ContextMenu' || matchesShortcut(event, 'contextMenu'))
  ) {
    event.preventDefault();
    event.stopPropagation();
    return;
  }
  cancelBranchDismiss();
  keyboardNavigation = true;
  focusedItemId.value = target.dataset.menuId ?? focusedItemId.value;
  if (isModal.value && event.key === 'Escape' && path.value.length && !query.value) {
    event.preventDefault();
    void back(path.value.length);
    return;
  }
  if (event.key === 'Tab' && !event.ctrlKey && !event.metaKey) {
    if (isModal.value) return;
    const quickButtons = Array.from(
      layer.value.querySelectorAll<HTMLElement>('.app-menu__quick-actions button:not(:disabled)'),
    );
    const quickIndex = quickButtons.indexOf(target);
    if (quickIndex !== -1) {
      if (!event.shiftKey && quickIndex === quickButtons.length - 1) {
        event.preventDefault();
        focusItem(0);
        return;
      }
      if (!event.shiftKey || quickIndex > 0) return;
    } else if (event.shiftKey && quickButtons.length && target === menuItems(panels()[0])[0]) {
      event.preventDefault();
      quickButtons.at(-1)?.focus({ preventScroll: true });
      return;
    }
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
function releaseOverlay(): void {
  unregisterOverlay?.();
  unregisterOverlay = undefined;
}
function markEntering(element: Element): void {
  element.removeAttribute('inert');
  element.removeAttribute('aria-hidden');
}
function markLeaving(element: Element): void {
  element.setAttribute('inert', '');
  element.setAttribute('aria-hidden', 'true');
}
function replace(): boolean {
  const reuse = ownsHistoryEntry();
  historyPushed = false;
  historyToken = '';
  if (open.value) open.value = false;
  releaseOverlay();
  return reuse;
}
function cleanup(): void {
  cancelBranchDismiss();
  touchOrigin = undefined;
  checkAnchorOnLayout = false;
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
      stopPreviewDelay();
      previewOption(null);
      releaseOverlay();
      releaseHistory();
      return;
    }
    releaseOverlay();
    selectionCommitted = false;
    if (isModal.value && props.anchor && props.anchor.tabIndex >= 0) {
      props.anchor.focus({ preventScroll: true });
    }
    if (!isModal.value) {
      unregisterOverlay = registerOverlay({
        kind: 'menu',
        content: () => layer.value,
        anchor: () => props.anchor,
        inside: (target) =>
          !props.closeOnAnchor && Boolean(props.anchor?.contains(target) || isAnchorLabel(target)),
        outside: (blocked) => close(blocked),
        escape,
        replace,
      });
    }
    // A temporary entry would discard the browser's Forward entries.
    if (
      unregisterOverlay?.reusesHistoryEntry ||
      (window.innerWidth < 768 && !props.quickActions.length)
    ) {
      claimHistory(unregisterOverlay?.reusesHistoryEntry ?? false);
    }
    previousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    query.value = '';
    path.value = [];
    typeAhead = '';
    keyboardNavigation = false;
    focusedItemId.value = '';
    await nextTick();
    if (!open.value || disposed) return;
    layout();
    await nextTick();
    if (!open.value || disposed) return;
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
    document.addEventListener('keydown', onKeydown, true);
    window.addEventListener('popstate', closeFromHistory);
    if (isModal.value) return;
    window.addEventListener('resize', scheduleLayout);
    window.addEventListener('scroll', scheduleLayout, true);
    window.visualViewport?.addEventListener('resize', scheduleLayout);
    window.visualViewport?.addEventListener('scroll', scheduleLayout);
    if (typeof ResizeObserver !== 'undefined') {
      observer = new ResizeObserver(() => scheduleLayout());
      panels().forEach((panel) => observer?.observe(panel));
      if (props.anchorBox) observer.observe(props.anchorBox);
    }
  },
  { immediate: true },
);
watch(isModal, () => {
  if (open.value) close();
});
// A resize can replace the cascade with a taller drill panel. Measure the new
// DOM before clamping its position, and observe the replacement panel as well.
watch(levels, async () => {
  await nextTick();
  if (!open.value || disposed) return;
  layout();
  observer?.disconnect();
  panels().forEach((panel) => observer?.observe(panel));
  if (props.anchorBox) observer?.observe(props.anchorBox);
  if (keyboardNavigation && !layer.value?.contains(document.activeElement)) {
    const item = focusedItemId.value ? row(focusedItemId.value) : undefined;
    if (item) focusMenuItem(item);
    else focusItem(panels().length - 1);
  }
});
watch(query, async () => {
  stopPreviewDelay();
  previewOption(null);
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
  stopPreviewDelay();
  disposed = true;
  releaseOverlay();
  pendingSelection?.abort();
  dropHistory();
  cleanup();
});
</script>

<template>
  <component
    :is="host"
    v-bind="hostProps"
    @update:model-value="dismissModal"
  >
    <Transition
      name="menu"
      appear
      :css="!reducedMotion && !isModal"
      @before-enter="markEntering"
      @before-leave="markLeaving"
    >
      <div
        v-if="open || isModal"
        :id="`${menuId}-layer`"
        ref="layer"
        class="app-menu"
        :class="{ 'app-menu--modal': isModal }"
        @contextmenu="keepMenuOpen"
        @pointerenter="cancelBranchDismiss"
        @pointerleave="leaveBranch"
        @touchstart.passive="touchStart"
        @touchend="touchEnd"
        @touchcancel="touchOrigin = undefined"
      >
        <section
          v-for="(level, index) in levels"
          :key="level.depth"
          class="app-menu__panel"
          :class="{
            'app-menu__panel--s': size === 's',
            'app-menu__panel--context': contextMenu,
          }"
          :data-menu-depth="level.depth"
          @pointerenter="cancelBranchDismiss"
          :style="{
            '--menu-list-max': visibleRows
              ? `calc(${visibleRows} * var(--control-size-${size}))`
              : undefined,
            width: isModal ? undefined : `${panelWidth}px`,
            maxHeight: isModal || panelMaxHeight === undefined ? undefined : `${panelMaxHeight}px`,
            left: isModal ? undefined : `${positions[index]?.left ?? 12}px`,
            top: isModal ? undefined : `${positions[index]?.top ?? 12}px`,
          }"
        >
          <div
            v-if="!level.depth && quickActions.length"
            class="app-menu__quick-actions"
            role="group"
            :aria-label="$t('menus.navigationActions')"
          >
            <AppIconButton
              v-for="action in quickActions"
              :key="action.id"
              :label="action.label"
              :disabled="action.disabled"
              :data-menu-action="action.id"
              variant="secondary"
              @click="activate(action, level.depth, $event)"
            >
              <component
                :is="typeof action.icon === 'string' ? AppIcon : action.icon"
                v-bind="typeof action.icon === 'string' ? { name: action.icon } : {}"
                :size="18"
                aria-hidden="true"
              />
            </AppIconButton>
          </div>
          <div class="app-menu__surface">
            <div
              v-if="!level.depth && $slots.heading"
              class="app-menu__heading"
            >
              <slot name="heading" />
            </div>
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
              <AppInput
                v-if="searchable && (!level.depth || drill)"
                class="app-menu__search"
                :id="`${menuId}-search-${level.depth}`"
                v-model="query"
                type="search"
                :label="$t('menus.search')"
                :placeholder="$t('menus.search')"
                autocomplete="off"
                size="s"
                hide-label
              >
                <template #trailing>
                  <AppIconButton
                    :class="{ 'layout-hidden': !query }"
                    :disabled="!query"
                    :aria-hidden="!query || undefined"
                    :label="$t('menus.clearSearch')"
                    size="xs"
                    @click="clearSearch"
                  >
                    <X :size="16" />
                  </AppIconButton>
                </template>
              </AppInput>
            </header>
            <component
              :is="level.choices ? AppNavRail : 'ul'"
              v-bind="
                level.choices
                  ? { menu: true, hoverPreview: true, label: level.label }
                  : { 'aria-label': level.label }
              "
              :id="index === 0 ? menuId : `${menuId}-${level.depth}`"
              role="menu"
              class="app-menu__list app-scroll-surface--compact"
              @pointerleave="leavePreview"
              @scroll.passive="scrollPreview"
            >
              <li
                v-for="item in level.items"
                :key="item.id"
                :role="item.kind === 'separator' ? 'separator' : 'none'"
                :class="{
                  'app-menu__separator': item.kind === 'separator',
                  'app-menu__group-row': item.kind === 'group',
                }"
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
                  v-tooltip.right.delayed="
                    open && appearance.menuShortcutHints
                      ? item.shortcutAction
                        ? shortcutLabel(item.shortcutAction)
                        : item.shortcut
                      : undefined
                  "
                  :type="isLink(item) ? undefined : 'button'"
                  :href="linkHref(item)"
                  :target="item.newTab ? '_blank' : undefined"
                  :rel="item.newTab ? 'noopener noreferrer' : undefined"
                  :data-menu-id="item.id"
                  :tabindex="isModal && focusedItemId === item.id ? 0 : -1"
                  :role="item.checkType ? `menuitem${item.checkType}` : 'menuitem'"
                  :aria-checked="item.checkType ? !!item.checked : undefined"
                  :aria-disabled="item.disabled || undefined"
                  :aria-keyshortcuts="
                    !item.disabled && item.shortcutAction
                      ? shortcutAria(item.shortcutAction)
                      : undefined
                  "
                  :aria-haspopup="item.children?.length ? 'menu' : undefined"
                  :aria-expanded="
                    item.children?.length ? path[level.depth]?.id === item.id : undefined
                  "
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
                  @pointermove="hover(item, level.depth, $event)"
                  @focus="focusedItemId = item.id"
                >
                  <slot
                    name="item-leading"
                    :item="item"
                  >
                    <component
                      :is="typeof item.icon === 'string' ? AppIcon : item.icon"
                      v-if="item.icon"
                      v-bind="typeof item.icon === 'string' ? { name: item.icon } : {}"
                      :size="18"
                      aria-hidden="true"
                    />
                  </slot>
                  <span class="app-menu__text">
                    <span class="app-menu__label">{{ item.label }}</span>
                    <small v-if="item.description">{{ item.description }}</small>
                  </span>
                  <Check
                    v-if="item.checked"
                    class="app-menu__check"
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
            </component>
            <p
              v-if="!level.items.length"
              class="app-menu__empty"
              role="status"
            >
              {{ $t('menus.noResults') }}
            </p>
            <slot name="footer" />
          </div>
        </section>
      </div>
    </Transition>
  </component>
</template>

<style scoped>
.app-menu {
  --app-menu-transition-duration: var(--motion-enter-duration);
  position: fixed;
  inset: 0;
  z-index: var(--z-menu);
  pointer-events: none;
  transition-property: opacity;
  transition-duration: var(--app-menu-transition-duration);
  transition-timing-function: var(--motion-ease);
}
.app-menu__panel {
  --menu-list-max: none;
  position: fixed;
  display: flex;
  flex-direction: column;
  max-height: calc(100dvh - 24px);
  pointer-events: auto;
  gap: var(--space-6);
  transition:
    var(--theme-transition),
    transform var(--app-menu-transition-duration) var(--motion-ease);
}
.app-menu__panel:not([data-menu-depth='0']) {
  animation: menu-branch-enter var(--motion-enter-duration) var(--motion-ease);
}
.app-menu__quick-actions {
  display: flex;
  flex: 0 0 auto;
  gap: var(--space-6);
}
.app-menu__surface {
  display: flex;
  flex-direction: column;
  min-height: 0;
  padding: var(--space-6);
  color: var(--text-1);
  background: var(--overlay-surface);
  border: 1px solid var(--border-strong);
  border-radius: var(--radius-control-l);
  transition: var(--theme-transition);
}
.app-menu--modal,
.app-menu--modal .app-menu__panel {
  position: static;
  max-height: none;
  pointer-events: auto;
}
.app-menu--modal .app-menu__surface {
  padding: 0;
  border: 0;
  background: transparent;
}
.menu-leave-active {
  --app-menu-transition-duration: var(--motion-leave-duration);
}
.menu-enter-from,
.menu-leave-to {
  opacity: 0;
}
.menu-enter-from .app-menu__panel,
.menu-leave-to .app-menu__panel {
  transform: translateY(var(--space-4));
}
.menu-leave-active .app-menu__panel {
  pointer-events: none;
}
@keyframes menu-branch-enter {
  from {
    opacity: 0;
    transform: translateY(var(--space-4));
  }
  to {
    opacity: 1;
    transform: none;
  }
}
.app-menu__heading {
  flex: none;
  padding: var(--space-12);
  margin-block-end: var(--space-8);
  border-block-end: var(--control-stroke) solid var(--border);
}

.app-menu__header {
  display: grid;
  gap: var(--space-6);
  padding: var(--space-4);
  transition: var(--theme-transition);
}
.app-menu__back {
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
.app-menu__list {
  overflow-x: hidden;
  overflow-y: auto;
  max-block-size: var(--menu-list-max);
  overscroll-behavior: contain;
  min-height: 0;
  margin: 0;
  padding: 0;
  list-style: none;
}
.app-menu__item,
.app-menu__back {
  width: 100%;
  min-height: var(--control-size-m);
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
  color: var(--text-1);
  background: var(--accent-soft-2);
}

.app-menu__item[aria-checked='true'] .app-menu__label {
  font-weight: var(--type-body-medium-emphasis-weight);
}

.app-menu__check {
  color: var(--selected-accent);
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
.app-menu__surface .app-menu__header--nested {
  padding-block-end: var(--space-8);
  margin-block-end: var(--space-8);
  border-block-end: 1px solid var(--border);
}
.app-menu__panel--s .app-menu__item,
.app-menu__panel--s .app-menu__back {
  min-height: var(--control-size-s);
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
.app-menu__panel--context .app-menu__item {
  border-radius: 0;
}
.app-menu__panel--context
  .app-menu__list
  > :is(
    li:first-child,
    :is(li[aria-hidden='true'], .app-menu__separator, .app-menu__group-row) + li
  )
  > .app-menu__item {
  border-start-start-radius: var(--radius-control-s);
  border-start-end-radius: var(--radius-control-s);
}
.app-menu__panel--context
  .app-menu__list
  > :is(li:last-child, li:has(+ :is(.app-menu__separator, .app-menu__group-row)))
  > .app-menu__item {
  border-end-start-radius: var(--radius-control-s);
  border-end-end-radius: var(--radius-control-s);
}
.app-menu__panel--context
  .app-menu__list
  > li[role='none']:not(.app-menu__group-row)
  + li[role='none']:not(.app-menu__group-row) {
  border-block-start: var(--control-stroke) solid color-mix(in srgb, var(--border) 48%, transparent);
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
