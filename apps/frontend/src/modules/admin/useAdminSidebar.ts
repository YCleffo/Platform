import { computed, onBeforeUnmount, ref } from 'vue';

const SIDEBAR_STORAGE_KEY = 'platform.admin.sidebar.collapsed';
const SIDEBAR_WIDTH_KEY = 'platform.admin.sidebar.width';

export function useAdminSidebar() {
  const collapsed = ref(false);
  const resizing = ref(false);
  const sidebarWidth = ref(260);
  try {
    collapsed.value = localStorage.getItem(SIDEBAR_STORAGE_KEY) === '1';
    const storedWidth = localStorage.getItem(SIDEBAR_WIDTH_KEY);
    if (storedWidth !== null && Number.isFinite(Number(storedWidth))) {
      sidebarWidth.value = Math.min(340, Math.max(200, Number(storedWidth)));
    }
  } catch {
    collapsed.value = false;
  }
  const sidebarStyle = computed(() => ({
    '--admin-sidebar-width': `${collapsed.value ? 68 : sidebarWidth.value}px`,
  }));

  function toggleSidebar(): void {
    collapsed.value = !collapsed.value;
    try {
      localStorage.setItem(SIDEBAR_STORAGE_KEY, collapsed.value ? '1' : '0');
    } catch {
      // The preference is optional when storage is unavailable.
    }
  }

  let stopResize: (() => void) | null = null;

  function startResize(event: PointerEvent): void {
    if (window.innerWidth <= 960) return;
    event.preventDefault();
    const handle = event.currentTarget as HTMLElement;
    const pointerId = event.pointerId;
    const startWidth = sidebarWidth.value;
    const startCollapsed = collapsed.value;
    resizing.value = true;
    try {
      handle.setPointerCapture(pointerId);
    } catch {
      // Pointer capture is best-effort.
    }
    const move = (moveEvent: PointerEvent): void => {
      const width = Math.min(340, Math.max(68, moveEvent.clientX));
      if (width < 180) {
        collapsed.value = true;
      } else {
        collapsed.value = false;
        sidebarWidth.value = width;
      }
    };
    const finish = (commit: boolean): void => {
      if (!resizing.value) return;
      window.removeEventListener('pointermove', move);
      window.removeEventListener('pointerup', onUp);
      window.removeEventListener('blur', cancel);
      handle.removeEventListener('pointercancel', cancel);
      handle.removeEventListener('lostpointercapture', cancel);
      try {
        handle.releasePointerCapture(pointerId);
      } catch {
        // Capture may already be released.
      }
      resizing.value = false;
      stopResize = null;
      if (!commit) {
        sidebarWidth.value = startWidth;
        collapsed.value = startCollapsed;
        return;
      }
      if (collapsed.value || sidebarWidth.value < 200) {
        collapsed.value = true;
        sidebarWidth.value = Math.max(200, startWidth);
      } else {
        collapsed.value = false;
      }
      try {
        localStorage.setItem(SIDEBAR_WIDTH_KEY, String(sidebarWidth.value));
        localStorage.setItem(SIDEBAR_STORAGE_KEY, collapsed.value ? '1' : '0');
      } catch {
        // Optional local preference.
      }
    };
    const cancel = (): void => finish(false);
    const onUp = (): void => finish(true);
    stopResize = cancel;
    window.addEventListener('pointermove', move);
    window.addEventListener('pointerup', onUp);
    window.addEventListener('blur', cancel);
    handle.addEventListener('pointercancel', cancel);
    handle.addEventListener('lostpointercapture', cancel);
  }

  function resizeBy(delta: number): void {
    if (collapsed.value) {
      if (delta > 0) {
        collapsed.value = false;
        sidebarWidth.value = Math.max(240, sidebarWidth.value);
      }
    } else {
      sidebarWidth.value = Math.min(340, Math.max(200, sidebarWidth.value + delta));
      if (sidebarWidth.value < 200) {
        collapsed.value = true;
        sidebarWidth.value = 260;
      }
    }
    try {
      localStorage.setItem(SIDEBAR_WIDTH_KEY, String(sidebarWidth.value));
      localStorage.setItem(SIDEBAR_STORAGE_KEY, collapsed.value ? '1' : '0');
    } catch {
      // Optional local preference.
    }
  }

  onBeforeUnmount(() => stopResize?.());

  return {
    collapsed,
    resizing,
    sidebarWidth,
    sidebarStyle,
    toggleSidebar,
    startResize,
    resizeBy,
  };
}
