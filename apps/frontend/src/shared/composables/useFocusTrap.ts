import { onBeforeUnmount, type Ref } from 'vue';

const FOCUSABLE = 'a[href], button, input, select, textarea, [tabindex]';

const activeTraps: Array<() => void> = [];

function focusableItems(container: HTMLElement): HTMLElement[] {
  return Array.from(container.querySelectorAll<HTMLElement>(FOCUSABLE)).filter(
    (node) =>
      node.tabIndex >= 0 &&
      !node.matches(':disabled, input[type="hidden"]') &&
      !node.closest('[inert], [hidden]') &&
      node.checkVisibility?.({ visibilityProperty: true }) !== false,
  );
}

export function useFocusTrap(container: Ref<HTMLElement | null>, activationFocus?: FocusOptions) {
  let lastActive: HTMLElement | null = null;

  function isActive(): boolean {
    return activeTraps.at(-1) === focusFirst;
  }

  function focusFirst(fallback: 'control' | 'panel' = 'control'): void {
    const el = container.value;
    if (el === null) {
      return;
    }
    const items = focusableItems(el);
    const first =
      items.find((node) => node.hasAttribute('autofocus')) ??
      (fallback === 'panel' ? el : (items[0] ?? el));
    first.focus(activationFocus);
  }

  function onKeydown(event: KeyboardEvent): void {
    if (event.key !== 'Tab' || event.defaultPrevented || !isActive()) {
      return;
    }
    const el = container.value;
    if (el === null) {
      return;
    }
    const items = focusableItems(el);
    const first = items[0];
    const last = items[items.length - 1];
    if (first === undefined || last === undefined) {
      event.preventDefault();
      el.focus(activationFocus);
    } else if (!el.contains(document.activeElement) || document.activeElement === el) {
      event.preventDefault();
      (event.shiftKey ? last : first).focus(activationFocus);
    } else if (event.shiftKey && document.activeElement === first) {
      event.preventDefault();
      last.focus(activationFocus);
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault();
      first.focus(activationFocus);
    }
  }

  function activate(
    fallback: 'control' | 'panel' = 'control',
    returnTo: Element | null = document.activeElement,
  ): void {
    if (container.value === null || activeTraps.includes(focusFirst)) return;
    lastActive = returnTo instanceof HTMLElement ? returnTo : null;
    activeTraps.push(focusFirst);
    document.addEventListener('keydown', onKeydown);
    focusFirst(fallback);
  }

  function deactivate(restore = true): void {
    const position = activeTraps.indexOf(focusFirst);
    if (position === -1) return;
    const restoreFocus = restore && isActive();
    activeTraps.splice(position, 1);
    document.removeEventListener('keydown', onKeydown);
    if (restoreFocus) {
      if (lastActive?.isConnected && !lastActive.closest('[inert]'))
        lastActive.focus(activationFocus);
      else activeTraps.at(-1)?.();
    }
    lastActive = null;
  }

  onBeforeUnmount(deactivate);

  return { activate, deactivate, focusFirst, isActive };
}
