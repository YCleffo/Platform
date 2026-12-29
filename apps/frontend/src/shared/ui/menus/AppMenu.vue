<script setup lang="ts">
import { useMenuPanels } from './useMenuPanels';
import { useMenuHistory } from './useMenuHistory';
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
import AppMenuPanel from './AppMenuPanel.vue';
import {
  CONTEXT_MENU_LONG_PRESS_MS,
  CONTEXT_MENU_MODAL_QUERY,
  CONTEXT_MENU_PRESS_SLOP,
  MENU_DESKTOP_WIDTH,
  searchMenu,
  type MenuContext,
  type MenuItem,
  type MenuLevel,
} from './types';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import { registerOverlay, type ReleaseOverlay } from '@/shared/ui/overlays/overlayStack';
import { matchesShortcut } from '@/shared/navigation/shortcuts';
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
    searchable?: boolean | 'remote';
    searchMaxLength?: number;
    more?: Pick<MenuItem, 'label' | 'description' | 'disabled'>;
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
  search: [query: string];
  more: [];
}>();
const uid = useId();
const menuId = computed(() => props.id ?? `menu-${uid}`);
const mobile = useMediaQuery(CONTEXT_MENU_MODAL_QUERY);
const isModal = computed(() => props.contextMenu && mobile.value);
defineExpose({ isModal });
const query = ref('');
// Keep only identifiers. Re-resolve labels, permissions and checked states
// from the latest tree even while the user is inside a nested menu.
const branchIds = ref<string[]>([]);
const path = computed(() => {
  const branch: MenuItem[] = [];
  let items = props.items;
  for (const id of branchIds.value) {
    const parent = items.find((item) => item.id === id);
    if (!parent?.children?.length || parent.disabled) break;
    branch.push(parent);
    items = parent.children;
  }
  return branch;
});
function collapseTo(depth: number): void {
  if (branchIds.value.length > depth) branchIds.value.length = depth;
}
watch(path, (branch) => collapseTo(branch.length));

const {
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
} = useMenuPanels(props, open, isModal, path, collapseTo, close);
const history = useMenuHistory(menuId, () => {
  if (!open.value) return false;
  if (drill.value && path.value.length) {
    void back(path.value.length);
    return true;
  }
  close();
  return false;
});
const moreItem = computed<MenuItem | undefined>(() =>
  props.more ? { id: `${menuId.value}-more`, ...props.more } : undefined,
);
function menuLevel(items: readonly MenuItem[], label: string, depth: number): MenuLevel {
  const links = new Map<string, string>();
  let currentId: string | undefined;
  let sectionId: string | undefined;
  for (const item of items) {
    if (!router || item.to === undefined || item.children?.length || item.disabled) continue;
    const target = router.resolve(item.to);
    links.set(item.id, target.href);
    if (item.newTab) continue;
    const current = router.currentRoute.value;
    if (current.fullPath === target.fullPath) currentId ??= item.id;
    if (
      target.name &&
      current.meta.primaryNavigation === target.name &&
      target.fullPath === target.path &&
      !Object.keys(target.params).length
    )
      sectionId ??= item.id;
  }
  return {
    links,
    currentId: currentId ?? sectionId,
    items: depth === 0 && moreItem.value ? [...items, moreItem.value] : items,
    label,
    depth,
    choices: items.some((item) => item.checkType),
  };
}
const levels = computed(() => {
  if (!open.value) return [];
  if (props.searchable !== 'remote' && query.value.trim())
    return [menuLevel(searchMenu(props.items, query.value), props.label, 0)];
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
let typeAhead = '';
let typeTime = 0;
let keyboardNavigation = false;
const focusedItemId = ref('');
let disposed = false;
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

async function clearSearch(): Promise<void> {
  query.value = '';
  await nextTick();
  layer.value?.querySelector<HTMLInputElement>('input')?.focus({ preventScroll: true });
}
function close(restore = true, afterRelease?: () => void): void {
  // A remote field discards its options on close. Commit the selected item
  // after Back resolves, while the field still owns the matching page.
  if (afterRelease && props.searchable === 'remote') {
    history.release(() => {
      if (!open.value || !selectionCommitted) return;
      afterRelease();
      dismiss(restore);
    });
    return;
  }
  history.release(afterRelease);
  dismiss(restore);
}
function dismiss(restore: boolean): void {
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
  collapseTo(depth - 1);
  await nextTick();
  if (parent) focusMenuItem(row(parent.id));
}
async function enter(item: MenuItem, depth: number, focus: boolean): Promise<void> {
  if (item.disabled) return;
  collapseTo(depth);
  if (item.children?.length) {
    branchIds.value.push(item.id);
    await nextTick();
    if (focus) focusItem(panels().length - 1);
  }
}
function activate(item: MenuItem, depth: number, event: MouseEvent | KeyboardEvent): void {
  if (!open.value || selectionCommitted || item.disabled) return;
  if (item === moreItem.value) {
    emit('more');
    return;
  }
  if (item.children?.length) {
    void enter(item, depth, true);
    return;
  }
  const context = props.menuContext;
  const select = () => {
    if (context) emit('select', item, context);
    else emit('select', item);
  };
  if (router && item.to !== undefined) {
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
      void router.push(destination);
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
    if (open.value && !drill.value && !keyboardNavigation) collapseTo(depth);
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
  // A hover must never hide its own row before click.
  if (query.value.trim() || !canHoverBranch(depth)) return;
  if (!item.children?.length) {
    if (!branchTimer) dismissBranches(depth);
    return;
  }
  cancelBranchDismiss();
  if (path.value[depth]?.id !== item.id) void enter(item, depth, false);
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
  if (!panel || (target.closest('[role="scrollbar"]') && event.key !== 'Escape')) return;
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
  const reuse = history.detach();
  if (open.value) open.value = false;
  releaseOverlay();
  return reuse;
}
function cleanup(): void {
  cancelBranchDismiss();
  touchOrigin = undefined;
  document.removeEventListener('keydown', onKeydown, true);
}
watch(
  open,
  async (value) => {
    cleanup();
    if (!value) {
      stopPreviewDelay();
      previewOption(null);
      releaseOverlay();
      history.release();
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
      (window.innerWidth < MENU_DESKTOP_WIDTH && !props.quickActions.length)
    ) {
      history.claim(unregisterOverlay?.reusesHistoryEntry ?? false);
    }
    previousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    query.value = '';
    collapseTo(0);
    typeAhead = '';
    keyboardNavigation = false;
    focusedItemId.value = '';
    await nextTick();
    // The child dialog activates its focus trap after mounting. Let it remember
    // the trigger before moving focus to the requested action inside the menu.
    if (isModal.value) await nextTick();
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
  },
  { immediate: true },
);
watch(isModal, () => {
  if (open.value) close();
});
// A resize can replace the cascade with a taller drill panel. Measure the new
// DOM before clamping its position, and observe the replacement panel as well.
watch(levels, async (next, previous) => {
  const focusedInside = layer.value?.contains(document.activeElement);
  const tail = previous[0]?.items.at(-1);
  const appended =
    tail?.id === `${menuId.value}-more` && document.activeElement === row(tail.id)
      ? next[0]?.items[(previous[0]?.items.length ?? 1) - 1]
      : undefined;
  await nextTick();
  if (!open.value || disposed) return;
  layout();
  observePanels();
  if (appended && appended.id !== tail?.id) {
    focusMenuItem(row(appended.id));
  } else if (
    (focusedInside || keyboardNavigation) &&
    !layer.value?.contains(document.activeElement)
  ) {
    const item = focusedItemId.value ? row(focusedItemId.value) : undefined;
    if (item) focusMenuItem(item);
    else focusItem(panels().length - 1);
  }
});
watch(query, async () => {
  if (props.searchable === 'remote') emit('search', query.value);
  stopPreviewDelay();
  previewOption(null);
  const input =
    document.activeElement instanceof HTMLInputElement &&
    layer.value?.contains(document.activeElement)
      ? document.activeElement
      : null;
  const start = input?.selectionStart ?? null;
  const end = input?.selectionEnd ?? null;
  collapseTo(0);
  await nextTick();
  if (input) {
    const replacement = layer.value?.querySelector<HTMLInputElement>('input');
    replacement?.focus({ preventScroll: true });
    if (start !== null && end !== null) replacement?.setSelectionRange(start, end);
  }
});
watch(
  () => router?.currentRoute.value.fullPath,
  (value, previous) => {
    if (props.closeOnRouteChange && value !== previous && open.value) {
      history.drop();
      open.value = false;
    }
  },
);
onBeforeUnmount(() => {
  stopPreviewDelay();
  disposed = true;
  releaseOverlay();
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
        <AppMenuPanel
          v-for="(level, index) in levels"
          :key="level.depth"
          v-model:query="query"
          v-model:focused-item-id="focusedItemId"
          :menu-id="menuId"
          :level="level"
          :quick-actions="quickActions"
          :context-menu="contextMenu"
          :is-modal="isModal"
          :drill="drill"
          :searchable="!!searchable"
          :search-max-length="searchMaxLength"
          :size="size"
          :shortcut-hints="open && appearance.menuShortcutHints"
          :expanded-id="path[level.depth]?.id"
          @pointerenter="cancelBranchDismiss"
          :style="panelStyle(index)"
          @activate="activate"
          @hover="hover"
          @back="back"
          @clear="clearSearch"
          @leave-preview="leavePreview"
          @scroll-preview="scrollPreview"
        >
          <template
            v-if="$slots.heading"
            #heading
          >
            <slot name="heading" />
          </template>
          <template
            v-if="$slots['item-leading']"
            #item-leading="{ item }"
          >
            <slot
              name="item-leading"
              :item="item"
            />
          </template>
          <template
            v-if="$slots.footer"
            #footer
          >
            <slot name="footer" />
          </template>
        </AppMenuPanel>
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
.app-menu--modal {
  position: static;
  max-height: none;
  pointer-events: auto;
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
</style>
