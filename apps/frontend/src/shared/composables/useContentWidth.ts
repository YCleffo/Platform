import { onMounted, onScopeDispose, ref, type ComponentPublicInstance } from 'vue';

/** Measure the host, never a scrollable child whose intrinsic size depends on the layout. */
export function useContentWidth() {
  const width = ref(0);
  let host: HTMLElement | null = null;
  let observer: ResizeObserver | undefined;
  let frame: number | undefined;

  function cancelUpdate(): void {
    if (frame !== undefined) cancelAnimationFrame(frame);
    frame = undefined;
  }

  function resize(next: number): void {
    cancelUpdate();
    if (!next || next === width.value) return;
    if (!width.value) {
      width.value = next;
      return;
    }
    // A layout switch can change the scroll gutter of an ancestor. Complete the
    // current observer delivery before changing the layout, using the last width.
    frame = requestAnimationFrame(() => {
      frame = undefined;
      width.value = next;
    });
  }

  function read(): void {
    if (!host?.clientWidth) return;
    const style = getComputedStyle(host);
    width.value =
      host.clientWidth -
      (parseFloat(style.paddingLeft) || 0) -
      (parseFloat(style.paddingRight) || 0);
  }

  function measure(target: Element | ComponentPublicInstance | null): void {
    const root = target instanceof Element ? target : target?.$el;
    const next = root instanceof HTMLElement ? root : null;
    if (host === next) return;
    cancelUpdate();
    observer?.disconnect();
    host = next;
    if (!host) return;
    read();
    if (typeof ResizeObserver !== 'undefined') {
      observer ??= new ResizeObserver((entries) => {
        for (const entry of entries) {
          if (entry.target === host) resize(entry.contentRect.width);
        }
      });
      observer.observe(host);
    }
  }

  onMounted(read);
  onScopeDispose(() => measure(null));
  return { measure, width };
}
