<script setup lang="ts">
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue';
import { X } from '@/shared/ui/icons';
import { useAppearance } from '@/app/appearance';
import { useFocusTrap } from '@/shared/composables/useFocusTrap';
import { lockScroll, unlockScroll } from '@/shared/composables/useScrollLock';
import AppIconButton from '../actions/AppIconButton.vue';
import { readOverlayViewport } from './overlayViewport';
import { registerOverlay, type ReleaseOverlay } from './overlayStack';

defineOptions({ inheritAttrs: false });

const AppUnsavedChangesDialog = defineAsyncComponent(() => import('./AppUnsavedChangesDialog.vue'));

interface Props {
  title: string;
  description?: string;
  size?: 's' | 'm' | 'l' | 'xl' | 'full';
  closeOnBackdrop?: boolean;
  closeOnEscape?: boolean;
  persistent?: boolean;
  /** True only while dismissing this dialog would lose important information. */
  confirmClose?: boolean | 'sensitive';
}

const props = withDefaults(defineProps<Props>(), {
  description: undefined,
  size: 'm',
  closeOnBackdrop: true,
  closeOnEscape: true,
  persistent: false,
  confirmClose: false,
});

const open = defineModel<boolean>({ default: false });
const discardOpen = ref(false);

const uid = useId();
const titleId = `${uid}-title`;
const descriptionId = `${uid}-description`;

const dialogEl = ref<HTMLElement | null>(null);
const { reducedMotion } = useAppearance();
const { activate, deactivate } = useFocusTrap(dialogEl);
const canSwipe = computed(
  () => !props.persistent && props.closeOnBackdrop && props.size !== 'full',
);
const dragOffset = ref(0);
const dragTravel = ref(0);
const dragging = ref(false);
let gesture: { id: number; startY: number } | null = null;
const viewportHeight = ref<number | null>(null);
const viewportTop = ref(0);
const overlayOrder = ref(0);
const overlayStyle = computed(() => {
  const style: Record<string, string> = { '--overlay-order': String(overlayOrder.value) };
  if (dragTravel.value > 0 && dragOffset.value > 0) {
    style['--app-dialog-drag-offset'] = `${dragOffset.value}px`;
    style['--app-dialog-backdrop-strength'] = String(1 - dragOffset.value / dragTravel.value);
  }
  if (viewportHeight.value !== null) {
    const height = `${Math.round(viewportHeight.value)}px`;
    style.top = `${Math.round(viewportTop.value)}px`;
    style.height = height;
    style.bottom = 'auto';
    style['--app-dialog-viewport-height'] = height;
  }
  return style;
});

let overlayActive = false;
let scrollLocked = false;
let unregisterOverlay: ReleaseOverlay | undefined;

function syncViewport(): void {
  if (typeof window === 'undefined') {
    return;
  }
  const { height, top } = readOverlayViewport();
  if (!Number.isFinite(height) || height <= 0) {
    return;
  }
  viewportHeight.value = height;
  viewportTop.value = top;
}

function requestClose(): void {
  if (props.persistent || discardOpen.value) return;
  if (props.confirmClose) {
    resetDrag();
    discardOpen.value = true;
    return;
  }
  open.value = false;
}

function discard(): void {
  discardOpen.value = false;
  if (!props.persistent) open.value = false;
}

function startDrag(event: PointerEvent): void {
  if (!canSwipe.value || gesture || !event.isPrimary || event.button !== 0) return;
  const handle = event.currentTarget as HTMLElement;
  handle.setPointerCapture(event.pointerId);
  dragTravel.value = dialogEl.value?.offsetHeight ?? 0;
  gesture = { id: event.pointerId, startY: event.clientY };
  dragOffset.value = 0;
  dragging.value = true;
}

function moveDrag(event: PointerEvent): void {
  if (gesture?.id !== event.pointerId) return;
  dragOffset.value = Math.min(dragTravel.value, Math.max(0, event.clientY - gesture.startY));
}

function resetDrag(): void {
  gesture = null;
  dragging.value = false;
  dragOffset.value = 0;
  dragTravel.value = 0;
}

function finishDrag(event: PointerEvent): void {
  if (gesture?.id !== event.pointerId) return;
  const distance = Math.min(dragTravel.value, Math.max(0, event.clientY - gesture.startY));
  if (canSwipe.value && dragTravel.value > 0 && distance >= dragTravel.value / 2) {
    gesture = null;
    dragging.value = false;
    dragOffset.value = distance;
    requestClose();
  } else resetDrag();
}

function cancelDrag(event: PointerEvent): void {
  if (gesture?.id === event.pointerId) resetDrag();
}

function activateOverlay(): void {
  if (overlayActive) {
    return;
  }
  overlayActive = true;
  syncViewport();
  unregisterOverlay = registerOverlay({
    kind: 'modal',
    content: () => dialogEl.value,
    outside: () => {
      if (props.closeOnBackdrop) requestClose();
    },
    escape: () => {
      if (props.closeOnEscape) requestClose();
    },
  });
  overlayOrder.value = unregisterOverlay.order;
  window.addEventListener('resize', syncViewport);
  window.visualViewport?.addEventListener('resize', syncViewport);
  window.visualViewport?.addEventListener('scroll', syncViewport);
  lockScroll();
  scrollLocked = true;
  void nextTick(() => {
    if (overlayActive) {
      activate();
    }
  });
}

function deactivateOverlay(): void {
  unregisterOverlay?.();
  unregisterOverlay = undefined;
  discardOpen.value = false;
  window.removeEventListener('resize', syncViewport);
  window.visualViewport?.removeEventListener('resize', syncViewport);
  window.visualViewport?.removeEventListener('scroll', syncViewport);
  if (overlayActive) {
    deactivate();
    overlayActive = false;
  }
  viewportHeight.value = null;
  viewportTop.value = 0;
  if (scrollLocked) {
    unlockScroll();
    scrollLocked = false;
  }
}

watch(
  open,
  (value) => {
    if (value) {
      activateOverlay();
    } else {
      deactivateOverlay();
    }
  },
  { immediate: true },
);

onBeforeUnmount(deactivateOverlay);

function markLeaving(element: Element): void {
  if (element instanceof HTMLElement) {
    const panel = element.querySelector<HTMLElement>('.app-dialog__panel');
    if (panel) element.style.setProperty('--app-dialog-exit-offset', `${panel.offsetHeight}px`);
    // Vue keeps the old branch for leave, including its last drag class.
    // Keep its last offset, but let the panel and backdrop animate from it.
    element.classList.remove('app-dialog--dragging');
  }
  element.setAttribute('inert', '');
  element.setAttribute('aria-hidden', 'true');
}
function markEntering(element: Element): void {
  resetDrag();
  element.removeAttribute('inert');
  element.removeAttribute('aria-hidden');
}
</script>

<template>
  <Teleport to="body">
    <Transition
      name="dialog"
      :css="!reducedMotion"
      @before-leave="markLeaving"
      @before-enter="markEntering"
      @after-leave="resetDrag"
    >
      <div
        v-if="open"
        class="app-dialog app-overlay-layer"
        :class="{ 'app-dialog--full': size === 'full', 'app-dialog--dragging': dragging }"
        :style="overlayStyle"
      >
        <div
          ref="dialogEl"
          v-bind="$attrs"
          class="app-dialog__panel"
          :class="`app-dialog__panel--${size}`"
          role="dialog"
          aria-modal="true"
          :aria-labelledby="titleId"
          :aria-describedby="description ? descriptionId : undefined"
          tabindex="-1"
        >
          <div
            v-if="canSwipe"
            class="app-dialog__grip"
            aria-hidden="true"
            @pointerdown="startDrag"
            @pointermove="moveDrag"
            @pointerup="finishDrag"
            @pointercancel="cancelDrag"
            @lostpointercapture="cancelDrag"
          />
          <header class="app-dialog__header">
            <h2
              :id="titleId"
              :class="$slots['header-content'] ? 'visually-hidden' : 'app-dialog__title'"
            >
              {{ title }}
            </h2>
            <slot name="header-content" />
            <div
              v-if="$slots['header-actions'] || !persistent"
              class="app-dialog__header-actions"
            >
              <slot name="header-actions" />
              <AppIconButton
                v-if="!persistent"
                :label="$t('common.close')"
                variant="soft"
                @click="requestClose"
              >
                <X
                  :size="18"
                  aria-hidden="true"
                />
              </AppIconButton>
            </div>
          </header>
          <p
            v-if="description"
            :id="descriptionId"
            class="app-dialog__description"
          >
            {{ description }}
          </p>
          <div
            v-if="$slots.toolbar"
            class="app-dialog__toolbar"
          >
            <slot name="toolbar" />
          </div>
          <div
            v-if="$slots.default"
            class="app-dialog__body"
          >
            <slot :request-close="requestClose" />
          </div>
          <footer
            v-if="$slots.footer"
            class="app-dialog__footer"
          >
            <slot
              name="footer"
              :request-close="requestClose"
            />
          </footer>
        </div>
      </div>
    </Transition>
  </Teleport>
  <AppUnsavedChangesDialog
    v-if="discardOpen"
    v-model="discardOpen"
    :title="confirmClose === 'sensitive' ? $t('common.closeSensitiveTitle') : undefined"
    :description="confirmClose === 'sensitive' ? $t('common.closeSensitiveDescription') : undefined"
    :confirm-label="confirmClose === 'sensitive' ? $t('common.close') : undefined"
    :cancel-label="confirmClose === 'sensitive' ? $t('common.cancel') : undefined"
    @discard="discard"
  />
</template>

<style scoped>
.app-dialog {
  --app-dialog-viewport-height: 100dvh;
  --app-dialog-exit-offset: var(--app-dialog-viewport-height);
  --app-dialog-drag-offset: 0px;
  --app-dialog-backdrop-strength: 1;
  position: fixed;
  inset: 0;
  display: flex;
  align-items: flex-end;
  justify-content: center;
  transition:
    var(--theme-transition),
    opacity var(--motion-control-duration) var(--motion-ease);
}

/* Blur on a separate layer. Filtering the dialog would change the containing block of its menus. */
.app-dialog::before {
  content: '';
  position: absolute;
  inset: 0;
  pointer-events: none;
  background: var(--backdrop);
  opacity: var(--app-dialog-backdrop-strength);
  backdrop-filter: blur(calc(6px * var(--app-dialog-backdrop-strength)));
  -webkit-backdrop-filter: blur(calc(6px * var(--app-dialog-backdrop-strength)));
  transition:
    var(--theme-transition),
    opacity var(--motion-control-duration) var(--motion-ease),
    backdrop-filter var(--motion-control-duration) var(--motion-ease);
}

.app-dialog__panel {
  position: relative;
  inset-block-start: var(--app-dialog-drag-offset);
  box-sizing: border-box;
  width: 100%;
  max-height: calc(var(--app-dialog-viewport-height, 100dvh) - var(--space-8));
  display: flex;
  flex-direction: column;
  background: var(--overlay-surface);
  border: 1px solid var(--border-strong);
  border-radius: var(--radius-overlay-modal) var(--radius-overlay-modal) 0 0;
  box-shadow: var(--shadow-modal);
  overflow: hidden;
  padding-right: env(safe-area-inset-right);
  padding-bottom: env(safe-area-inset-bottom);
  padding-left: env(safe-area-inset-left);
  transition:
    var(--theme-transition),
    inset-block-start var(--motion-control-duration) var(--motion-ease);
}

.dialog-enter-from,
.dialog-leave-to {
  opacity: 0;
}
.dialog-enter-from::before,
.dialog-leave-to::before {
  backdrop-filter: blur(0px);
  -webkit-backdrop-filter: blur(0px);
}
.dialog-enter-from .app-dialog__panel,
.dialog-leave-to .app-dialog__panel {
  inset-block-start: var(--space-12);
}

.app-dialog__panel--xl {
  height: 100%;
}

.app-dialog__grip {
  display: none;
}

@media (max-width: 767px) {
  .app-dialog--dragging .app-dialog__panel,
  .app-dialog--dragging::before {
    transition: var(--theme-transition);
  }

  .app-dialog:not(.app-dialog--full).dialog-enter-from .app-dialog__panel {
    inset-block-start: 100%;
  }

  .app-dialog:not(.app-dialog--full).dialog-leave-to .app-dialog__panel {
    inset-block-start: var(--app-dialog-exit-offset);
  }

  .app-dialog__grip {
    display: grid;
    flex: none;
    min-height: var(--space-32);
    place-items: center;
    touch-action: none;
    cursor: grab;
    user-select: none;
  }

  .app-dialog__grip:active {
    cursor: grabbing;
  }

  .app-dialog__grip + .app-dialog__header {
    padding-top: 0;
  }
}

.app-dialog__grip::before {
  content: '';
  width: var(--space-32);
  height: var(--space-4);
  border-radius: var(--radius-badge-pill);
  background: var(--border-strong);
}

.app-dialog__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--gap-l);
  padding: var(--pad-modal-default) var(--pad-modal-default) var(--space-8);
}
.app-dialog__header-actions {
  flex: none;
  align-self: flex-start;
  display: flex;
  align-items: center;
  gap: var(--space-4);
}

.app-dialog__title {
  min-width: 0;
  overflow-wrap: anywhere;
  font-size: var(--type-h2-size);
  line-height: var(--type-h2-line);
  font-weight: var(--type-h2-weight);
  letter-spacing: var(--type-h2-tracking);
  color: var(--text-1);
  transition: var(--theme-transition);
}

.app-dialog__description {
  padding: 0 var(--pad-modal-default);
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  color: var(--text-2);
  transition: var(--theme-transition);
}

.app-dialog__description:last-child {
  padding-bottom: var(--pad-modal-default);
}

.app-dialog__body {
  padding: var(--space-16) var(--pad-modal-default) var(--pad-modal-default);
  overflow-y: auto;
  min-height: 0;
  overscroll-behavior: contain;
}
.app-dialog__header,
.app-dialog__description {
  flex: none;
}
.app-dialog__toolbar,
.app-dialog__footer {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-8);
  flex: none;
  padding: var(--space-12) var(--pad-modal-default);
  border-color: var(--border);
}
.app-dialog__toolbar {
  border-bottom: 1px solid var(--border);
}
.app-dialog__footer {
  justify-content: flex-end;
  border-top: 1px solid var(--border);
}
.app-dialog__toolbar :deep(p),
.app-dialog__footer :deep(p) {
  margin: 0;
  color: var(--text-2);
}

@media (min-width: 768px) {
  .app-dialog__toolbar,
  .app-dialog__footer {
    padding-inline: var(--pad-modal-large);
  }
  .app-dialog {
    align-items: center;
    padding: var(--pad-modal-large);
  }

  .app-dialog__panel {
    max-width: 480px;
    max-height: calc(var(--app-dialog-viewport-height, 100dvh) - 48px);
    border-radius: var(--radius-overlay-modal);
    padding-right: 0;
    padding-bottom: 0;
    padding-left: 0;
  }

  .app-dialog__panel--s {
    max-width: 400px;
  }

  .app-dialog__panel--l {
    max-width: 640px;
  }

  .app-dialog__panel--xl {
    max-width: 1040px;
  }

  .app-dialog__header {
    padding: var(--pad-modal-large) var(--pad-modal-large) var(--space-8);
  }

  .app-dialog__description {
    padding: 0 var(--pad-modal-large);
  }

  .app-dialog__body {
    padding: var(--space-16) var(--pad-modal-large) var(--pad-modal-large);
  }
}

.app-dialog.app-dialog--full {
  padding: 0;
  align-items: stretch;
  width: 100vw;
  width: 100dvw;
}

.app-dialog__panel.app-dialog__panel--full {
  width: 100%;
  height: var(--app-dialog-viewport-height, 100dvh);
  max-width: none;
  max-height: var(--app-dialog-viewport-height, 100dvh);
  border-radius: 0;
  border: 0;
  padding-bottom: 0;
}

.app-dialog__panel--full .app-dialog__body {
  flex: 1;
  min-height: 0;
}
</style>
