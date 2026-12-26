import { computed, nextTick, ref, watch, type Ref } from 'vue';
import {
  ANCHORED_PANEL_GAP,
  ANCHORED_PANEL_MARGIN,
  anchoredPanelWidth,
  isOverlayAnchorVisible,
  observeOverlayViewport,
  readOverlayViewport,
} from '@/shared/ui/overlays/overlayViewport';
import { MENU_DESKTOP_WIDTH, MENU_PANEL_WIDTH, type MenuItem } from './types';

interface MenuPanelOptions {
  anchor: HTMLElement | null;
  anchorBox: HTMLElement | null;
  point: { x: number; y: number } | null;
  minimumWidth?: number;
  visibleRows?: number;
  size: 's' | 'm';
}

const CASCADE_OVERLAP = 3;
const MIN_CASCADE_WIDTH = 180;
const stride = (width: number) => Math.max(0, width - CASCADE_OVERLAP);
const cascadeWidth = (width: number, depth: number) => width + depth * stride(width);

/** Owns rendered menu panels, including their scrollports and measured cascade. */
export function useMenuPanels(
  props: MenuPanelOptions,
  open: Ref<boolean>,
  isModal: Readonly<Ref<boolean>>,
  path: Readonly<Ref<readonly MenuItem[]>>,
  collapseTo: (depth: number) => void,
  close: (restore: boolean) => void,
) {
  const layer = ref<HTMLElement | null>(null);
  const viewport = ref(typeof window === 'undefined' ? 1024 : window.innerWidth);
  const panelWidth = ref(MENU_PANEL_WIDTH);
  const panelMaxHeight = ref<number>();
  const positions = ref<{ left: number; top: number }[]>([]);
  const fieldCascadeRoom = ref(Infinity);
  let observer: ResizeObserver | undefined;
  let frame = 0;
  let checkAnchorOnLayout = false;
  const contentWidth = computed(() => Math.max(0, viewport.value - 2 * ANCHORED_PANEL_MARGIN));
  // A field keeps its trigger width. Other menus may shrink to fit, but never
  // squeeze deep cascades offscreen. Switch to one navigable level instead.
  function fitsCascade(depth: number, width: number): boolean {
    if (props.anchorBox) return depth * stride(width) <= fieldCascadeRoom.value + 0.5;
    return cascadeWidth(width, depth) <= contentWidth.value;
  }
  const drill = computed(
    () =>
      isModal.value ||
      viewport.value < MENU_DESKTOP_WIDTH ||
      !fitsCascade(path.value.length, props.anchorBox ? panelWidth.value : MIN_CASCADE_WIDTH),
  );

  function canHoverBranch(depth: number) {
    return !drill.value && fitsCascade(depth + 1, panelWidth.value);
  }

  function panelStyle(index: number) {
    return {
      '--menu-list-max': props.visibleRows
        ? `calc(${props.visibleRows} * var(--control-size-${props.size}))`
        : undefined,
      width: isModal.value ? undefined : `${panelWidth.value}px`,
      maxHeight:
        isModal.value || panelMaxHeight.value === undefined
          ? undefined
          : `${panelMaxHeight.value}px`,
      left: isModal.value
        ? undefined
        : `${positions.value[index]?.left ?? ANCHORED_PANEL_MARGIN}px`,
      top: isModal.value ? undefined : `${positions.value[index]?.top ?? ANCHORED_PANEL_MARGIN}px`,
    };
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
  function row(id: string): HTMLElement | undefined {
    return panels()
      .flatMap(menuItems)
      .find((button) => button.dataset.menuId === id);
  }
  function layout(): void {
    if (!open.value || isModal.value || !layer.value) return;
    const { left: viewportLeft, top: viewportTop, width, height } = readOverlayViewport();
    const margin = ANCHORED_PANEL_MARGIN;
    const maxHeight = Math.max(1, height - 2 * margin);
    const heightChanged = panelMaxHeight.value !== maxHeight;
    panelMaxHeight.value = maxHeight;
    viewport.value = width;
    const rect = (props.anchorBox ?? props.anchor)?.getBoundingClientRect();
    const anchorWidth = rect?.width ?? 0;
    panelWidth.value = props.point
      ? Math.min(MENU_PANEL_WIDTH, contentWidth.value)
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
    const count = drill.value ? 1 : path.value.length + 1;
    if (!props.anchorBox) {
      const maxEach = Math.max(
        MIN_CASCADE_WIDTH,
        Math.floor((contentWidth.value + (count - 1) * CASCADE_OVERLAP) / count),
      );
      panelWidth.value = Math.min(panelWidth.value, maxEach);
    }
    const w = panelWidth.value;
    const step = stride(w);
    const total = cascadeWidth(w, count - 1);
    const x =
      props.point && anchorX + w > viewportRight && anchorX - w >= minX
        ? anchorX - w
        : props.anchorBox
          ? fieldX
          : anchorX;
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
      } else if (top + panelHeight > viewportTop + height - margin) {
        const above = props.point?.y ?? rect?.top;
        if (
          above !== undefined &&
          above - panelHeight - ANCHORED_PANEL_GAP >= viewportTop + margin
        ) {
          top = above - panelHeight - ANCHORED_PANEL_GAP;
        }
      }
      top = Math.max(
        viewportTop + margin,
        Math.min(top, viewportTop + height - panelHeight - margin),
      );
      // Later panels paint over their parent's edge without leaving a pointer gap.
      return { left: origin + (right || !left ? index : -index) * step, top };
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
    if (!open.value || isModal.value) return;
    if (event?.type === 'scroll') {
      const target = event.target;
      if (target instanceof Element && layer.value?.contains(target)) {
        // Scrolling a parent list invalidates its hovered row alignment.
        const panel = target.closest<HTMLElement>('[data-menu-depth]');
        if (!drill.value && panel && Number(panel.dataset.menuDepth) < path.value.length)
          collapseTo(Number(panel.dataset.menuDepth));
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
  function observePanels() {
    if (!observer) return;
    observer.disconnect();
    panels().forEach((panel) => observer?.observe(panel));
    const trigger = props.anchorBox ?? props.anchor;
    if (trigger && !props.point) observer.observe(trigger);
  }

  watch(
    [
      open,
      layer,
      isModal,
      () => props.anchorBox,
      () => props.anchor,
      () => props.point,
      () => props.minimumWidth,
    ],
    ([shown, host, modal], _, onCleanup) => {
      if (!shown || !host || modal) return;
      layout();
      const stopViewport = observeOverlayViewport(scheduleLayout, scheduleLayout);
      if (typeof ResizeObserver !== 'undefined') {
        observer = new ResizeObserver(() => scheduleLayout());
        observePanels();
      }
      onCleanup(() => {
        stopViewport();
        observer?.disconnect();
        observer = undefined;
        cancelAnimationFrame(frame);
        checkAnchorOnLayout = false;
      });
    },
    { flush: 'post' },
  );

  return {
    layer,
    drill,
    canHoverBranch,
    panelStyle,
    panels,
    menuItems,
    focusMenuItem,
    focusItem,
    row,
    layout,
    observePanels,
  };
}
