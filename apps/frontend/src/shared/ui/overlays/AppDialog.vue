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
  placement?: 'auto' | 'end';
  centered?: boolean;
  previewSource?: HTMLElement | null;
  closeOnBackdrop?: boolean;
  closeOnEscape?: boolean;
  persistent?: boolean;
  /** True only while dismissing this dialog would lose important information. */
  confirmClose?: boolean | 'sensitive';
}

const props = withDefaults(defineProps<Props>(), {
  description: undefined,
  size: 'm',
  placement: 'auto',
  centered: false,
  previewSource: null,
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
const previewEl = ref<HTMLElement | null>(null);
const { reducedMotion } = useAppearance();
const { activate, deactivate } = useFocusTrap(dialogEl, { preventScroll: true });
const atInlineEnd = computed(() => props.placement === 'end' && props.size !== 'full');
const canSwipe = computed(
  () =>
    !props.centered &&
    !atInlineEnd.value &&
    !props.persistent &&
    props.closeOnBackdrop &&
    props.size !== 'full',
);
const dragOffset = ref(0);
const dragTravel = ref(0);
const dragging = ref(false);
let gesture: { id: number; startY: number } | null = null;
const viewport = ref<ReturnType<typeof readOverlayViewport> | null>(null);
const overlayOrder = ref(0);
const overlayStyle = computed(() => {
  const style: Record<string, string> = { '--overlay-order': String(overlayOrder.value) };
  if (dragTravel.value > 0 && dragOffset.value > 0) {
    style['--app-dialog-drag-offset'] = `${dragOffset.value}px`;
    style['--app-dialog-backdrop-strength'] = String(1 - dragOffset.value / dragTravel.value);
  }
  if (viewport.value) {
    const height = `${Math.round(viewport.value.height)}px`;
    style.top = `${Math.round(viewport.value.top)}px`;
    style.height = height;
    style.bottom = 'auto';
    style['--app-dialog-viewport-height'] = height;
    if (props.centered || atInlineEnd.value) {
      style.left = `${viewport.value.left}px`;
      style.width = `${viewport.value.width}px`;
      style.right = 'auto';
    }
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
  const visible = readOverlayViewport();
  if (!Number.isFinite(visible.height) || visible.height <= 0) {
    return;
  }
  viewport.value = visible;
}

const activePreviewElements = 'audio, video, iframe, object, embed, script, style, link';

function renderPreview(host: HTMLElement, source: HTMLElement): void {
  if (!source.isConnected || source.matches(activePreviewElements)) return;
  const copy = source.cloneNode(true) as HTMLElement;
  copy.querySelectorAll(activePreviewElements).forEach((node) => node.remove());
  // The snapshot is visual only. It must not join form groups, expose a second
  // set of IDs or handlers, steal focus, or start another media player.
  for (const node of [copy, ...copy.querySelectorAll('*')]) {
    for (const name of node.getAttributeNames()) {
      if (
        ['id', 'name', 'for', 'autofocus', 'popover', 'accesskey'].includes(name) ||
        name.startsWith('on') ||
        (name.startsWith('data-') && !name.startsWith('data-v-'))
      ) {
        node.removeAttribute(name);
      }
    }
  }
  host.replaceChildren(copy);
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
  viewport.value = null;
  if (scrollLocked) {
    unlockScroll();
    scrollLocked = false;
  }
}

function blockBackdropContext(event: MouseEvent): void {
  if (event.shiftKey || (event.target instanceof Node && dialogEl.value?.contains(event.target)))
    return;
  event.preventDefault();
  event.stopPropagation();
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

watch(
  [previewEl, () => props.previewSource],
  ([host, source]) => {
    if (host && source) renderPreview(host, source);
  },
  { flush: 'post' },
);

onBeforeUnmount(deactivateOverlay);

function markLeaving(element: Element): void {
  if (element instanceof HTMLElement) {
    const focused = document.activeElement;
    if (focused instanceof HTMLElement && element.contains(focused)) focused.blur();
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
        :class="{
          'app-dialog--full': size === 'full',
          'app-dialog--centered': centered && !atInlineEnd,
          'app-dialog--end': atInlineEnd,
          'app-dialog--dragging': dragging,
        }"
        :style="overlayStyle"
        @contextmenu="blockBackdropContext"
      >
        <div
          class="app-dialog__shade"
          aria-hidden="true"
        />
        <div
          class="app-dialog__presentation"
          :class="{ 'app-dialog__presentation--with-preview': previewSource }"
        >
          <div
            v-if="previewSource"
            ref="previewEl"
            class="app-dialog__preview app-scroll-surface"
            aria-hidden="true"
            inert
          />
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
              class="app-dialog__body app-scroll-surface"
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
  --app-dialog-backdrop-duration: var(--motion-control-duration);
  --app-dialog-backdrop-ease: var(--motion-ease);
  --app-dialog-small-width: 400px;
  position: fixed;
  inset: 0;
  display: flex;
  align-items: flex-end;
  justify-content: center;
  /* Do not fade the root: opacity below 1 stops its pseudo-element from blurring the page. */
  transition-property: visibility;
  transition-duration: var(--motion-control-duration);
  transition-timing-function: var(--motion-linear);
}

.app-dialog::before,
.app-dialog__shade {
  position: absolute;
  inset: 0;
  pointer-events: none;
}

.app-dialog__presentation {
  display: contents;
}

.app-dialog__presentation--with-preview {
  display: flex;
  flex-direction: column;
  inline-size: 100%;
  max-inline-size: var(--app-dialog-small-width);
  max-block-size: 100%;
  gap: var(--gap-m);
}

.app-dialog__presentation--with-preview > .app-dialog__panel {
  min-block-size: 0;
}

.app-dialog__preview {
  position: relative;
  flex: none;
  max-block-size: min(12rem, calc(var(--app-dialog-viewport-height) * 0.28));
  inset-block-start: 0;
  overflow: clip;
  overflow-wrap: anywhere;
  border: var(--control-stroke) solid var(--border);
  background: var(--card);
  transition:
    var(--theme-transition),
    opacity var(--motion-control-duration) var(--motion-ease),
    inset-block-start var(--motion-control-duration) var(--motion-ease);
}

/* Blur and tint are siblings in the paint order, so neither attenuates the other. */
.app-dialog::before {
  content: '';
  backdrop-filter: blur(
    calc(6px * var(--app-dialog-backdrop-strength) * var(--ui-backdrop-blur-scale))
  );
  -webkit-backdrop-filter: blur(
    calc(6px * var(--app-dialog-backdrop-strength) * var(--ui-backdrop-blur-scale))
  );
  transition-property: -webkit-backdrop-filter, backdrop-filter;
  transition-duration: var(--app-dialog-backdrop-duration);
  transition-timing-function: var(--app-dialog-backdrop-ease);
}

.app-dialog__shade {
  background: var(--backdrop);
  opacity: var(--app-dialog-backdrop-strength);
  transition:
    var(--theme-transition),
    opacity var(--app-dialog-backdrop-duration) var(--app-dialog-backdrop-ease);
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
  overflow: hidden;
  padding-right: env(safe-area-inset-right);
  padding-bottom: env(safe-area-inset-bottom);
  padding-left: env(safe-area-inset-left);
  transition:
    var(--theme-transition),
    opacity var(--motion-control-duration) var(--motion-ease),
    inset-block-start var(--motion-control-duration) var(--motion-ease);
}

.dialog-leave-to {
  visibility: hidden;
}
.dialog-enter-from .app-dialog__shade,
.dialog-leave-to .app-dialog__shade,
.dialog-enter-from :is(.app-dialog__panel, .app-dialog__preview),
.dialog-leave-to :is(.app-dialog__panel, .app-dialog__preview) {
  opacity: 0;
}
.dialog-enter-from::before,
.dialog-leave-to::before {
  backdrop-filter: blur(0px);
  -webkit-backdrop-filter: blur(0px);
}
.dialog-enter-from :is(.app-dialog__panel, .app-dialog__preview),
.dialog-leave-to :is(.app-dialog__panel, .app-dialog__preview) {
  inset-block-start: var(--space-12);
}

.app-dialog__panel--xl {
  height: 100%;
}

.app-dialog__grip {
  display: none;
}

@media (max-width: 767px) {
  .app-dialog--dragging {
    --app-dialog-backdrop-duration: var(--motion-gesture-follow-duration);
    --app-dialog-backdrop-ease: var(--motion-linear);
  }

  .app-dialog--dragging .app-dialog__panel {
    transition: var(--theme-transition);
  }

  .app-dialog:not(.app-dialog--full, .app-dialog--centered, .app-dialog--end).dialog-enter-from
    .app-dialog__panel {
    inset-block-start: 100%;
  }

  .app-dialog:not(.app-dialog--full, .app-dialog--centered, .app-dialog--end).dialog-leave-to
    .app-dialog__panel {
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

.app-dialog--centered {
  align-items: center;
  padding: var(--space-12);
}

.app-dialog--centered .app-dialog__panel {
  max-height: calc(var(--app-dialog-viewport-height) - 2 * var(--space-12));
  border-radius: var(--radius-overlay-modal);
}

.app-dialog--centered .app-dialog__panel--s {
  max-width: var(--app-dialog-small-width);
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
    max-width: var(--app-dialog-small-width);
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

.app-dialog--end,
.app-dialog.app-dialog--full {
  padding: 0;
  align-items: stretch;
}

.app-dialog--end {
  justify-content: flex-end;
}

.app-dialog--end .app-dialog__panel {
  inset-block-start: 0;
  max-inline-size: 440px;
  max-block-size: none;
  border-block: 0;
  border-inline-end: 0;
  border-radius: 0;
}

.app-dialog--end .app-dialog__header {
  padding-block-end: var(--pad-modal-default);
  border-block-end: 1px solid var(--border);
}

.app-dialog.app-dialog--full {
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
