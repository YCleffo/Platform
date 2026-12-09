import { readonly, ref, watch, type Ref } from 'vue';

/** Measures a scroll region and its first content element as either resizes. */
export function useHorizontalOverflow(region: Readonly<Ref<HTMLElement | null>>) {
  const overflowing = ref(false);
  watch(
    region,
    (element, _, onCleanup) => {
      if (!element) {
        overflowing.value = false;
        return;
      }
      const measure = () => {
        overflowing.value = element.clientWidth > 0 && element.scrollWidth > element.clientWidth;
      };
      const observer = new ResizeObserver(measure);
      const observe = () => {
        observer.disconnect();
        observer.observe(element);
        if (element.firstElementChild) observer.observe(element.firstElementChild);
        measure();
      };
      const content = new MutationObserver(observe);
      content.observe(element, { childList: true });
      observe();
      onCleanup(() => {
        observer.disconnect();
        content.disconnect();
      });
    },
    { flush: 'post' },
  );
  return readonly(overflowing);
}
