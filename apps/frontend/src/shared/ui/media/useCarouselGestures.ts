import { onBeforeUnmount, onMounted, ref, watch, type Ref } from 'vue';

interface GestureOptions {
  stage: Ref<HTMLElement | undefined>;
  count: () => number;
  isImage: () => boolean;
  swipe: () => boolean;
  zoomable: Readonly<Ref<boolean>>;
  atStart: Readonly<Ref<boolean>>;
  atEnd: Readonly<Ref<boolean>>;
  pauseSlideshow: () => void;
  manualAdvance: (step: number) => void;
  manualChoose: (index: number) => void;
}

export function useCarouselGestures({
  stage,
  count,
  isImage,
  swipe,
  zoomable,
  atStart,
  atEnd,
  pauseSlideshow,
  manualAdvance,
  manualChoose,
}: GestureOptions) {
  const scale = ref(1);
  const rotate = ref(0);
  const mirrored = ref(false);
  const offset = ref({ x: 0, y: 0 });
  const drag = ref(0);
  const jumping = ref(false);

  function reset(): void {
    scale.value = 1;
    rotate.value = 0;
    mirrored.value = false;
    offset.value = { x: 0, y: 0 };
  }

  type Point = { x: number; y: number };
  function pan(dx = 0, dy = 0): void {
    const sideways = rotate.value % 180 !== 0;
    const image = stage.value?.querySelector<HTMLImageElement>(
      '.app-media-carousel__slide--current > img',
    );
    const width = (sideways ? image?.clientHeight : image?.clientWidth) ?? 0;
    const height = (sideways ? image?.clientWidth : image?.clientHeight) ?? 0;
    const maxX = Math.max(0, (width * scale.value - (stage.value?.clientWidth ?? 0)) / 2);
    const maxY = Math.max(0, (height * scale.value - (stage.value?.clientHeight ?? 0)) / 2);
    offset.value = {
      x: Math.max(-maxX, Math.min(maxX, offset.value.x + dx)),
      y: Math.max(-maxY, Math.min(maxY, offset.value.y + dy)),
    };
  }

  function zoomTo(value: number, anchor?: Point): void {
    if (!zoomable.value) return;
    pauseSlideshow();
    const previous = scale.value;
    const next = Math.max(1, Math.min(5, value));
    const box = stage.value?.getBoundingClientRect();
    scale.value = next;
    if (box && anchor) {
      pan(
        (anchor.x - box.left - box.width / 2 - offset.value.x) * (1 - next / previous),
        (anchor.y - box.top - box.height / 2 - offset.value.y) * (1 - next / previous),
      );
    } else pan();
  }

  function rotateImage(): void {
    pauseSlideshow();
    rotate.value = (rotate.value + 90) % 360;
    pan();
  }

  function mirrorImage(): void {
    pauseSlideshow();
    mirrored.value = !mirrored.value;
  }

  function resetImage(): void {
    pauseSlideshow();
    reset();
  }

  const pointers = new Map<number, Point>();
  const dragging = ref(false);
  let start: Point | undefined;
  let startedAt = 0;
  let gesture: 'waiting' | 'swipe' | 'pinch' | 'pan' = 'waiting';
  let blockClickUntil = 0;
  let lastTap: { point: Point; time: number } | undefined;
  const pointOf = ({ clientX: x, clientY: y }: MouseEvent): Point => ({ x, y });
  const distance = (a: Point, b: Point) => Math.hypot(a.x - b.x, a.y - b.y);
  const midpoint = (a: Point, b: Point) => ({ x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 });
  const control =
    'button, a[href], input, textarea, select, [role="slider"], [contenteditable="true"]';

  function capture(id: number): void {
    try {
      stage.value?.setPointerCapture?.(id);
    } catch {
      /* The pointer has already ended. */
    }
  }

  function clearPointers(): void {
    const ids = [...pointers.keys()];
    pointers.clear();
    for (const id of ids) {
      if (stage.value?.hasPointerCapture?.(id)) stage.value.releasePointerCapture(id);
    }
    start = undefined;
    lastTap = undefined;
    gesture = 'waiting';
    dragging.value = false;
    drag.value = 0;
  }

  function pointerDown(event: PointerEvent): void {
    blockClickUntil = 0;
    if (event.button !== 0 || (!swipe() && !zoomable.value) || !count()) return;
    if (event.target instanceof Element && event.target.closest(control)) return;
    if (pointers.size >= (zoomable.value ? 2 : 1)) return;
    pauseSlideshow();
    const point = pointOf(event);
    if (!pointers.size) {
      start = point;
      startedAt = performance.now();
      gesture = zoomable.value && scale.value > 1 ? 'pan' : 'waiting';
    }
    pointers.set(event.pointerId, point);
    if (pointers.size === 2) {
      gesture = 'pinch';
      drag.value = 0;
      for (const id of pointers.keys()) capture(id);
    } else if (gesture === 'pan' || isImage()) capture(event.pointerId);
  }

  function pointerMove(event: PointerEvent): void {
    const before = pointers.get(event.pointerId);
    if (!before || !start) return;
    if (event.pointerType === 'mouse' && !(event.buttons & 1)) {
      clearPointers();
      return;
    }
    const point = pointOf(event);
    pointers.set(event.pointerId, point);
    if (gesture === 'pinch') {
      const other = [...pointers.entries()].find(([id]) => id !== event.pointerId)?.[1];
      if (other) {
        const gap = distance(before, other);
        if (gap > 0) zoomTo((scale.value * distance(point, other)) / gap, midpoint(before, other));
        pan((point.x - before.x) / 2, (point.y - before.y) / 2);
      } else if (scale.value > 1) pan(point.x - before.x, point.y - before.y);
    } else if (gesture === 'pan') {
      if (distance(start, point) > 5) dragging.value = true;
      pan(point.x - before.x, point.y - before.y);
    } else if (swipe() && count() > 1) {
      const dx = point.x - start.x;
      const dy = point.y - start.y;
      if (gesture === 'waiting' && Math.abs(dx) > 8 && Math.abs(dx) > Math.abs(dy) * 1.15) {
        gesture = 'swipe';
        dragging.value = true;
        capture(event.pointerId);
      }
      if (gesture === 'swipe') {
        const edge = dx > 0 ? atStart.value : atEnd.value;
        jumping.value = false;
        const width = stage.value?.clientWidth ?? 0;
        drag.value = Math.max(-width, Math.min(width, dx)) * (edge ? 0.24 : 1);
      }
    }
  }

  function pointerEnd(event: PointerEvent): void {
    if (!pointers.delete(event.pointerId)) return;
    if (event.type !== 'pointerup') {
      clearPointers();
      return;
    }
    if (pointers.size) return;
    const point = pointOf(event);
    const dx = point.x - (start?.x ?? point.x);
    const dy = point.y - (start?.y ?? point.y);
    const now = performance.now();
    const moved = gesture === 'swipe' || gesture === 'pinch' || dragging.value;
    if (gesture === 'swipe') {
      const width = stage.value?.clientWidth ?? 0;
      const flick = Math.abs(dx) >= 24 && Math.abs(dx) / Math.max(1, now - startedAt) > 0.55;
      if (
        Math.abs(dx) > Math.abs(dy) &&
        (flick || Math.abs(dx) >= Math.max(40, Math.min(100, width * 0.18)))
      )
        manualAdvance(dx < 0 ? 1 : -1);
    }
    if (moved) {
      blockClickUntil = now + 350;
      lastTap = undefined;
    } else if (event.pointerType === 'touch' && zoomable.value && Math.hypot(dx, dy) < 10) {
      if (lastTap && now - lastTap.time < 300 && distance(lastTap.point, point) < 24) {
        zoomTo(scale.value > 1 ? 1 : 2, point);
        lastTap = undefined;
      } else lastTap = { point, time: now };
    }
    start = undefined;
    gesture = 'waiting';
    dragging.value = false;
    drag.value = 0;
  }

  function guardClick(event: MouseEvent): void {
    if (event.detail === 0 || performance.now() > blockClickUntil) return;
    blockClickUntil = 0;
    event.preventDefault();
    event.stopPropagation();
  }

  function wheel(event: WheelEvent): void {
    if (!zoomable.value || (!event.ctrlKey && !event.altKey) || (event.metaKey && !event.ctrlKey))
      return;
    event.preventDefault();
    const delta = event.deltaY * (event.deltaMode === 1 ? 16 : event.deltaMode === 2 ? 120 : 1);
    zoomTo(scale.value * Math.exp(-delta * 0.002), pointOf(event));
  }

  function keydown(event: KeyboardEvent): void {
    if (event.target !== stage.value || event.altKey || event.ctrlKey || event.metaKey) return;
    const horizontal = scale.value > 1 ? (step: number) => pan(-48 * step, 0) : manualAdvance;
    const actions: Record<string, () => void> = {
      ArrowLeft: () => horizontal(-1),
      ArrowRight: () => horizontal(1),
      Home: () => manualChoose(0),
      End: () => manualChoose(count() - 1),
    };
    if (zoomable.value)
      Object.assign(actions, {
        '+': () => zoomTo(scale.value + 0.25),
        '=': () => zoomTo(scale.value + 0.25),
        '-': () => zoomTo(scale.value - 0.25),
        '0': resetImage,
        r: rotateImage,
        ...(scale.value > 1 ? { ArrowUp: () => pan(0, 48), ArrowDown: () => pan(0, -48) } : {}),
      });
    if (!Object.hasOwn(actions, event.key)) return;
    event.preventDefault();
    actions[event.key]!();
  }

  function pointerLeave(event: PointerEvent): void {
    if (pointers.has(event.pointerId) && !stage.value?.hasPointerCapture?.(event.pointerId))
      clearPointers();
  }

  onMounted(() => window.addEventListener('blur', clearPointers));
  watch(stage, (element, _old, cleanup) => {
    if (!element || typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver(() => pan());
    observer.observe(element);
    cleanup(() => observer.disconnect());
  });
  onBeforeUnmount(() => {
    window.removeEventListener('blur', clearPointers);
    clearPointers();
  });

  return {
    scale,
    rotate,
    mirrored,
    offset,
    drag,
    dragging,
    jumping,
    reset,
    pan,
    zoomTo,
    rotateImage,
    mirrorImage,
    resetImage,
    clearPointers,
    pointerDown,
    pointerMove,
    pointerEnd,
    pointerLeave,
    guardClick,
    wheel,
    keydown,
    pointOf,
  };
}
