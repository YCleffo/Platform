import { ref, watch, type WatchSource } from 'vue';

/** Confirmation belongs only to the exact action and values the user has reviewed. */
export function useActionAcknowledgement(...fields: WatchSource[]) {
  const acknowledged = ref(false);
  watch(
    fields,
    () => {
      acknowledged.value = false;
    },
    { deep: true, flush: 'sync' },
  );
  return acknowledged;
}
