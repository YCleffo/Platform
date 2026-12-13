import { nextTick } from 'vue';

/** Capture sibling panels too, without mounting a second form or request owner. */
export function transitionTab(update: () => unknown): void {
  if (typeof document.startViewTransition !== 'function') {
    update();
    return;
  }
  const transition = document.startViewTransition(async () => {
    await update();
    await nextTick();
  });
  // A new selection may skip the animation before the old snapshot is ready.
  void transition.ready.catch(() => undefined);
}
