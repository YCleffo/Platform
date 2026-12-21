import { onBeforeUnmount, onMounted, ref, watch, type Ref } from 'vue';
import { onBeforeRouteLeave, onBeforeRouteUpdate } from 'vue-router';

/** Use the Platform dialog for SPA navigation, and the browser guard for tab close/reload. */
export function useUnsavedChangesGuard(isDirty: Readonly<Ref<boolean>>) {
  const discardOpen = ref(false);
  let pending: { result: Promise<boolean>; resolve: (confirmed: boolean) => void } | undefined;

  function settle(confirmed: boolean) {
    const request = pending;
    if (!request) return;
    pending = undefined;
    discardOpen.value = false;
    request.resolve(confirmed);
  }

  function requestDiscard() {
    if (!isDirty.value) return true;
    if (pending) return pending.result;
    let resolve!: (confirmed: boolean) => void;
    const result = new Promise<boolean>((done) => {
      resolve = done;
    });
    pending = { result, resolve };
    discardOpen.value = true;
    return result;
  }

  onBeforeRouteLeave(requestDiscard);
  onBeforeRouteUpdate((to, from) => (to.path === from.path ? true : requestDiscard()));

  watch(
    discardOpen,
    (open) => {
      if (!open) settle(false);
    },
    { flush: 'sync' },
  );

  function beforeUnload(event: BeforeUnloadEvent) {
    if (!isDirty.value) return;
    event.preventDefault();
    event.returnValue = '';
  }

  onMounted(() => window.addEventListener('beforeunload', beforeUnload));
  onBeforeUnmount(() => {
    window.removeEventListener('beforeunload', beforeUnload);
    settle(false);
  });

  return { discardOpen, requestDiscard, confirmDiscard: () => settle(true) };
}
