import { onBeforeUnmount, type Ref } from 'vue';

/** A drill-down menu owns one temporary history entry regardless of depth. */
export function useMenuHistory(menuId: Readonly<Ref<string>>, onBack: () => boolean) {
  let serial = 0;
  let token: string | undefined;
  let returning: { after?: () => void } | undefined;

  function ownsEntry(): boolean {
    const state = window.history.state;
    return !!token && state?.appMenu === menuId.value && state?.appMenuToken === token;
  }

  function claim(reuse: boolean): void {
    token = `${menuId.value}:${++serial}`;
    const state = { ...window.history.state, appMenu: menuId.value, appMenuToken: token };
    if (reuse) window.history.replaceState(state, '');
    else window.history.pushState(state, '');
    window.addEventListener('popstate', popstate);
  }

  function detach(): boolean {
    const owned = ownsEntry();
    token = undefined;
    if (!returning) window.removeEventListener('popstate', popstate);
    return owned;
  }

  function drop(): void {
    if (!detach()) return;
    const state = { ...window.history.state };
    delete state.appMenu;
    delete state.appMenuToken;
    window.history.replaceState(state, '');
  }

  function release(after?: () => void): void {
    if (!detach()) {
      after?.();
      return;
    }
    // Wait for this specific Back, not a time window during which a real
    // Back on a reopened menu would also be ignored.
    returning = { after };
    // Register after existing router listeners, so selection can safely navigate.
    window.addEventListener('popstate', popstate);
    window.history.back();
  }

  function popstate(): void {
    if (returning) {
      const { after } = returning;
      returning = undefined;
      // The trigger may have been reopened while the prior Back was in flight.
      if (token && !ownsEntry()) claim(false);
      if (!token) window.removeEventListener('popstate', popstate);
      after?.();
      return;
    }
    detach();
    if (onBack()) claim(false);
  }

  onBeforeUnmount(() => {
    returning = undefined;
    drop();
  });
  return { claim, detach, drop, release };
}
