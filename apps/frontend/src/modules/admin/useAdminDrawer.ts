import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useFocusTrap } from '@/shared/composables/useFocusTrap';
import { lockScroll, unlockScroll } from '@/shared/composables/useScrollLock';

export function useAdminDrawer() {
  const route = useRoute();
  const menuOpen = ref(false);
  const drawer = ref<HTMLElement | null>(null);
  const { activate, deactivate, isActive } = useFocusTrap(drawer);
  let drawerLocked = false;
  let desktopViewport: MediaQueryList | undefined;

  function openMenu(): void {
    menuOpen.value = true;
  }

  function closeMenu(): void {
    menuOpen.value = false;
  }

  function setDrawerElement(element: unknown): void {
    drawer.value = element instanceof HTMLElement ? element : null;
  }

  function onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape' && !event.defaultPrevented && isActive()) {
      event.preventDefault();
      closeMenu();
    }
  }

  function releaseDrawer(): void {
    if (!drawerLocked) return;
    drawerLocked = false;
    document.removeEventListener('keydown', onKeydown);
    deactivate();
    unlockScroll();
  }

  function onViewportChange(event: MediaQueryListEvent): void {
    if (event.matches) closeMenu();
  }

  watch(
    menuOpen,
    (value) => {
      if (!value) {
        releaseDrawer();
        return;
      }
      drawerLocked = true;
      lockScroll();
      activate();
      document.addEventListener('keydown', onKeydown);
    },
    { flush: 'post' },
  );

  onMounted(() => {
    desktopViewport = window.matchMedia('(min-width: 961px)');
    desktopViewport.addEventListener('change', onViewportChange);
  });

  watch(() => route.fullPath, closeMenu);

  onBeforeUnmount(() => {
    desktopViewport?.removeEventListener('change', onViewportChange);
    releaseDrawer();
  });

  return {
    menuOpen,
    drawer,
    openMenu,
    closeMenu,
    setDrawerElement,
  };
}
