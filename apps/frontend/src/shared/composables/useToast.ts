import { readonly, ref } from 'vue';

export type ToastKind = 'info' | 'success' | 'warning' | 'error' | 'accent';

export interface Toast {
  id: number;
  message: string;
  kind: ToastKind;
  actionLabel?: string;
}

const MAX_VISIBLE = 4;
const toasts = ref<Toast[]>([]);
let nextId = 1;
const timers = new Map<number, ReturnType<typeof setTimeout>>();
const actions = new Map<number, () => void | Promise<void>>();

function clearTimer(id: number): void {
  const timer = timers.get(id);
  if (timer !== undefined) {
    clearTimeout(timer);
    timers.delete(id);
  }
}

function dismiss(id: number): void {
  clearTimer(id);
  actions.delete(id);
  toasts.value = toasts.value.filter((toast) => toast.id !== id);
}

/** Clears every queued notification (e.g. on logout / user switch). */
export function clearToasts(): void {
  for (const timer of timers.values()) {
    clearTimeout(timer);
  }
  timers.clear();
  actions.clear();
  toasts.value = [];
}

export function useToast() {
  function show(
    message: string,
    kind: ToastKind = 'info',
    timeoutMs = 5000,
    action?: { label: string; run: () => void | Promise<void> },
  ): number {
    const id = nextId++;
    if (action) actions.set(id, action.run);
    toasts.value = [
      ...toasts.value,
      { id, message, kind, ...(action ? { actionLabel: action.label } : {}) },
    ];
    while (toasts.value.length > MAX_VISIBLE) {
      const oldest = toasts.value[0];
      if (oldest === undefined) {
        break;
      }
      dismiss(oldest.id);
    }
    if (timeoutMs > 0) {
      timers.set(
        id,
        setTimeout(() => dismiss(id), timeoutMs),
      );
    }
    return id;
  }

  function success(message: string, timeoutMs = 5000): number {
    return show(message, 'success', timeoutMs);
  }

  function error(message: string, timeoutMs = 5000): number {
    return show(message, 'error', timeoutMs);
  }

  function info(message: string, timeoutMs = 5000): number {
    return show(message, 'info', timeoutMs);
  }

  function warning(message: string, timeoutMs = 5000): number {
    return show(message, 'warning', timeoutMs);
  }

  function update(id: number, patch: Pick<Toast, 'message' | 'kind'>): boolean {
    const toast = toasts.value.find((item) => item.id === id);
    if (!toast) return false;
    Object.assign(toast, patch);
    return true;
  }

  async function takeAction(id: number): Promise<void> {
    const run = actions.get(id);
    if (!run) return;
    dismiss(id);
    await run();
  }

  return {
    toasts: readonly(toasts),
    show,
    update,
    dismiss,
    takeAction,
    success,
    error,
    info,
    warning,
  };
}
