import { computed, ref, watch, type Ref } from 'vue';

/** A downward swipe from the sheet grip dismisses the dialog past half its height. */
export function useDialogSwipe(
  panel: Ref<HTMLElement | null>,
  enabled: Readonly<Ref<boolean>>,
  onDismiss: () => void,
) {
  const dragging = ref(false);
  const offset = ref(0);
  const travel = ref(0);
  let gesture: { id: number; startY: number } | null = null;
  const swipeStyle = computed(() =>
    offset.value > 0 && travel.value > 0
      ? {
          '--app-dialog-drag-offset': `${offset.value}px`,
          '--app-dialog-backdrop-strength': String(1 - offset.value / travel.value),
        }
      : undefined,
  );

  function resetDrag() {
    gesture = null;
    dragging.value = false;
    offset.value = 0;
    travel.value = 0;
  }

  function start(event: PointerEvent) {
    if (!enabled.value || gesture || !event.isPrimary || event.button !== 0) return;
    const handle = event.currentTarget as HTMLElement;
    handle.setPointerCapture(event.pointerId);
    travel.value = panel.value?.offsetHeight ?? 0;
    gesture = { id: event.pointerId, startY: event.clientY };
    offset.value = 0;
    dragging.value = true;
  }

  function move(event: PointerEvent) {
    if (gesture?.id !== event.pointerId) return;
    offset.value = Math.min(travel.value, Math.max(0, event.clientY - gesture.startY));
  }

  function finish(event: PointerEvent) {
    if (gesture?.id !== event.pointerId) return;
    move(event);
    if (enabled.value && travel.value > 0 && offset.value >= travel.value / 2) {
      gesture = null;
      dragging.value = false;
      onDismiss();
    } else resetDrag();
  }

  function cancel(event: PointerEvent) {
    if (gesture?.id === event.pointerId) resetDrag();
  }

  // A grip removed during a gesture may never receive lostpointercapture.
  watch(enabled, (active) => {
    if (!active) resetDrag();
  });
  const swipeEvents = {
    pointerdown: start,
    pointermove: move,
    pointerup: finish,
    pointercancel: cancel,
    lostpointercapture: cancel,
  };

  return { dragging, swipeStyle, swipeEvents, resetDrag };
}
