import { computed, nextTick, ref, watch, type Ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAppearance } from '@/app/appearance';
import { navigationLocation } from '@/shared/navigation/activeRoute';
import { startsOnPageSurface } from '@/shared/navigation/pageSwipe';
import type { BottomNavItem, NavigationScrub } from '@/shared/ui/navigation/AppBottomNav.vue';

export function useWorkspaceViewport({
  activeRoute,
  bottomActive,
  menuOpen,
  navigationConcealed,
  desktop,
  bottomItems,
  bottomNames,
}: {
  activeRoute: () => string;
  bottomActive: Readonly<Ref<string>>;
  menuOpen: Readonly<Ref<boolean>>;
  navigationConcealed: Readonly<Ref<boolean>>;
  desktop: Readonly<Ref<boolean>>;
  bottomItems: Readonly<Ref<BottomNavItem[]>>;
  bottomNames: Readonly<Ref<string[]>>;
}) {
  const router = useRouter();
  const route = useRoute();
  const { appearance, reducedMotion } = useAppearance();

  const pageTransition = ref<
    'page-slide-left' | 'page-slide-right' | 'page-scrub-left' | 'page-scrub-right'
  >('page-slide-left');
  const pageTransitioning = ref(false);
  const pageScroll = ref<HTMLElement | null>(null);
  const pageContent = ref<HTMLElement | null>(null);
  const pageOverflow = ref(false);
  const offset = ref(0);
  const scrubbing = ref(false);
  const preview = ref<NavigationScrub>();
  let committing = false;
  let operation = 0;

  function settle(): void {
    scrubbing.value = false;
    offset.value = 0;
    preview.value = undefined;
  }
  function beforePageLeave(element: Element): void {
    // The previous view stays visible during its exit, but Vue has detached its handlers.
    element.setAttribute('inert', '');
    pageTransitioning.value = !reducedMotion.value;
  }
  function beforePageEnter(element: Element): void {
    element.removeAttribute('inert');
    if (pageScroll.value) pageScroll.value.scrollTop = 0;
    committing = false;
    settle();
    pageTransitioning.value = !reducedMotion.value;
  }
  watch(bottomActive, (to, from) => {
    const fromIndex = bottomNames.value.indexOf(from);
    const toIndex = bottomNames.value.indexOf(to);
    const next = toIndex > fromIndex;
    pageTransition.value = committing
      ? next
        ? 'page-scrub-left'
        : 'page-scrub-right'
      : next
        ? 'page-slide-left'
        : 'page-slide-right';
  });
  const canNavigate = computed(
    () =>
      appearance.mobilePageSwipe && !desktop.value && !menuOpen.value &&
      !navigationConcealed.value && !pageTransitioning.value,
  );
  function scrub(value: NavigationScrub): void {
    if (!canNavigate.value || committing) return;
    scrubbing.value = true;
    preview.value = value.progress ? value : undefined;
    const width = pageScroll.value?.clientWidth || window.innerWidth;
    offset.value = reducedMotion.value
      ? 0
      : -Math.sign(value.progress) * Math.min(0.86, Math.abs(value.progress)) * width;
  }
  async function endScrub(item: BottomNavItem | null, done?: () => void): Promise<void> {
    if (committing) {
      done?.();
      return;
    }
    if (!canNavigate.value || !item) {
      settle();
      done?.();
      return;
    }
    const original = activeRoute();
    const token = ++operation;
    committing = true;
    try {
      await router.push(navigationLocation(item));
      await nextTick();
    } finally {
      done?.();
      if (token === operation && activeRoute() === original) {
        committing = false;
        settle();
      }
    }
  }

  let touch: { id: number; x: number; y: number; route: string; locked: boolean } | undefined;
  let suppressClickUntil = 0;
  function cancelPageGesture(): void {
    touch = undefined;
    if (!committing) settle();
  }
  watch(
    [
      () => route.fullPath,
      () => bottomNames.value.join('/'),
      menuOpen,
      navigationConcealed,
      desktop,
      () => appearance.mobilePageSwipe,
    ],
    cancelPageGesture,
  );
  function onTouchStart(event: TouchEvent): void {
    const point = event.touches[0];
    const page = event.currentTarget;
    if (
      !canNavigate.value ||
      committing ||
      event.touches.length !== 1 ||
      !point ||
      point.clientX < 24 ||
      point.clientX > window.innerWidth - 24 ||
      !(page instanceof Element) ||
      !startsOnPageSurface(event.target, page)
    ) {
      if (touch) cancelPageGesture();
      return;
    }
    suppressClickUntil = 0;
    touch = {
      id: point.identifier,
      x: point.clientX,
      y: point.clientY,
      route: route.fullPath,
      locked: false,
    };
  }
  function candidate(delta: number): BottomNavItem | undefined {
    const index = bottomNames.value.indexOf(bottomActive.value);
    return index < 0 ? undefined : bottomItems.value[index + (delta < 0 ? 1 : -1)];
  }
  function onTouchMove(event: TouchEvent): void {
    const state = touch;
    const point = event.touches[0];
    if (!state || event.touches.length !== 1 || point?.identifier !== state.id) {
      if (state) cancelPageGesture();
      return;
    }
    const dx = point.clientX - state.x;
    const dy = point.clientY - state.y;
    if (!state.locked) {
      if (Math.abs(dy) > 10 && Math.abs(dy) >= Math.abs(dx)) {
        cancelPageGesture();
        return;
      }
      if (Math.abs(dx) < 10 || Math.abs(dx) <= Math.abs(dy) * 1.4) return;
      state.locked = true;
    }
    if (event.cancelable) event.preventDefault();
    const item = candidate(dx);
    if (item) scrub({ item, progress: -dx / (pageScroll.value?.clientWidth || window.innerWidth) });
    else settle();
  }
  function onTouchEnd(event: TouchEvent): void {
    const state = touch;
    touch = undefined;
    const point = event.changedTouches[0];
    if (
      !state ||
      point?.identifier !== state.id ||
      state.route !== route.fullPath ||
      menuOpen.value
    ) {
      if (state) settle();
      return;
    }
    const dx = point.clientX - state.x;
    const dy = point.clientY - state.y;
    const item =
      Math.abs(dx) >= 45 && Math.abs(dx) > Math.abs(dy) * 1.4 ? candidate(dx) : undefined;
    if (item || state.locked) suppressClickUntil = performance.now() + 300;
    void endScrub(item ?? null);
  }
  function onPageClick(event: MouseEvent): void {
    if (event.detail > 0 && performance.now() < suppressClickUntil) {
      suppressClickUntil = 0;
      event.preventDefault();
      event.stopPropagation();
    }
  }

  return {
    pageScroll,
    pageContent,
    pageOverflow,
    pageTransition,
    pageTransitioning,
    reducedMotion,
    offset,
    preview,
    scrubbing,
    scrub,
    endScrub,
    beforePageEnter,
    beforePageLeave,
    onTouchStart,
    onTouchMove,
    onTouchEnd,
    cancelPageGesture,
    onPageClick,
  };
}
