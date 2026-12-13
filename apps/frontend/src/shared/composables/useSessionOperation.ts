import { onBeforeUnmount } from 'vue';

/** A component's data and side effects belong to its mounting session and current operation. */
export function useSessionOperation(sessionEpoch: () => number) {
  const epoch = sessionEpoch();
  let active = true;
  let generation = 0;
  onBeforeUnmount(() => {
    active = false;
    generation += 1;
  });
  function current(version: number): boolean {
    return active && version === generation && epoch === sessionEpoch();
  }
  return { begin: () => ++generation, current };
}
