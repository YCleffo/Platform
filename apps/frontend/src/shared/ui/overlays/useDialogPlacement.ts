import { computed, shallowRef, watch, type Ref } from 'vue';
import {
  anchoredPanelPosition,
  isOverlayAnchorVisible,
  observeOverlayViewport,
  readOverlayViewport,
} from './overlayViewport';

export interface DialogPlacement {
  size?: 's' | 'm' | 'l' | 'xl' | 'full';
  placement?: 'auto' | 'end';
  centered?: boolean;
  /** Attach to the invoking control on desktop, preserving the mobile presentation. */
  anchor?: HTMLElement | null;
  anchorAlign?: 'center' | 'end';
  anchorOnMobile?: boolean;
  previewSource?: HTMLElement | null;
}

export function useDialogPlacement(
  panel: Ref<HTMLElement | null>,
  open: Readonly<Ref<boolean>>,
  options: Required<DialogPlacement>,
  onLostAnchor: () => void,
) {
  const viewport = shallowRef<ReturnType<typeof readOverlayViewport>>();
  const scrollport = shallowRef<HTMLElement | null>(null);
  const position = shallowRef<ReturnType<typeof anchoredPanelPosition>>();
  const atInlineEnd = computed(() => options.placement === 'end' && options.size !== 'full');
  const standalone = computed(() => options.size !== 'full' && !atInlineEnd.value);
  const mobile = computed(() => Boolean(viewport.value && viewport.value.width < 768));
  const bottomSheet = computed(() => mobile.value && standalone.value && !options.centered);
  const anchor = computed(() =>
    viewport.value &&
    (!mobile.value || options.anchorOnMobile) &&
    standalone.value &&
    !options.previewSource
      ? options.anchor
      : null,
  );

  const viewportStyle = computed(() => {
    const bounds = viewport.value;
    if (!bounds) return;
    const height = `${Math.round(bounds.height)}px`;
    const style: Record<string, string> = {
      top: `${Math.round(bounds.top)}px`,
      height,
      bottom: 'auto',
      '--app-dialog-viewport-height': height,
    };
    if (options.centered || atInlineEnd.value || anchor.value) {
      style.left = `${bounds.left}px`;
      style.width = `${bounds.width}px`;
      style.right = 'auto';
    }
    return style;
  });

  function syncViewport() {
    const bounds = readOverlayViewport();
    if (Number.isFinite(bounds.height) && bounds.height > 0) viewport.value = bounds;
  }

  function layout(event?: Event) {
    const el = panel.value;
    const trigger = anchor.value;
    if (!el || !trigger || !viewport.value) {
      position.value = undefined;
      return;
    }
    if (event?.target instanceof Node && el.contains(event.target)) return;
    if (
      !trigger.isConnected ||
      trigger.checkVisibility?.({ visibilityProperty: true }) === false ||
      (trigger.getClientRects().length && !isOverlayAnchorVisible(trigger))
    ) {
      onLostAnchor();
      return;
    }
    position.value = anchoredPanelPosition(
      viewport.value,
      trigger.getBoundingClientRect(),
      el,
      options.anchorAlign,
      scrollport.value,
    );
  }

  watch(
    [open, () => options.anchor],
    ([visible, trigger], _, onCleanup) => {
      if (!visible || typeof window === 'undefined') {
        viewport.value = undefined;
        return;
      }
      syncViewport();
      onCleanup(observeOverlayViewport(syncViewport, trigger ? layout : undefined));
    },
    { immediate: true },
  );

  // Keep the same observers while the keyboard or visual viewport is moving.
  watch(
    [panel, anchor],
    ([el, trigger], _, onCleanup) => {
      if (!el || !trigger || typeof ResizeObserver === 'undefined') return;
      const observer = new ResizeObserver(() => layout());
      observer.observe(trigger);
      observer.observe(el);
      onCleanup(() => observer.disconnect());
    },
    { flush: 'post' },
  );
  watch([panel, anchor, viewport, scrollport, () => options.anchorAlign], () => layout(), {
    flush: 'post',
  });

  return { atInlineEnd, bottomSheet, anchor, position, viewportStyle, scrollport };
}
