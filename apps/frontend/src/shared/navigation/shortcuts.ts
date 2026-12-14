import { reactive, readonly } from 'vue';

export interface Shortcut {
  code: string;
  ctrl?: boolean;
  alt?: boolean;
  shift?: boolean;
  meta?: boolean;
}

export const KEYBOARD_SHORTCUTS = {
  spotlight: {
    scope: 'global',
    defaults: [
      { code: 'KeyK', ctrl: true },
      { code: 'KeyK', meta: true },
    ],
  },
  sortUp: { scope: 'sortable', defaults: [{ code: 'ArrowUp', alt: true }] },
  sortDown: { scope: 'sortable', defaults: [{ code: 'ArrowDown', alt: true }] },
  rowCopy: {
    scope: 'table',
    defaults: [
      { code: 'KeyC', ctrl: true },
      { code: 'KeyC', meta: true },
    ],
  },
  rowCut: {
    scope: 'table',
    defaults: [
      { code: 'KeyX', ctrl: true },
      { code: 'KeyX', meta: true },
    ],
  },
  rowPaste: {
    scope: 'table',
    defaults: [
      { code: 'KeyV', ctrl: true },
      { code: 'KeyV', meta: true },
    ],
  },
  rowDuplicate: {
    scope: 'table',
    defaults: [
      { code: 'KeyD', ctrl: true, shift: true },
      { code: 'KeyD', meta: true, shift: true },
    ],
  },
  contextMenu: { scope: 'context', defaults: [{ code: 'F10', shift: true }] },
  datePicker: { scope: 'date', defaults: [{ code: 'ArrowDown', alt: true }] },
  documentNext: { scope: 'document', defaults: [{ code: 'F3' }] },
  documentPrevious: { scope: 'document', defaults: [{ code: 'F3', shift: true }] },
  chatNewLine: { scope: 'chat', defaults: [{ code: 'Enter', shift: true }] },
} satisfies Record<string, { scope: string; defaults: Shortcut[] }>;

export const BROWSER_SHORTCUTS = {
  copy: { code: 'KeyC', ctrl: true },
  cut: { code: 'KeyX', ctrl: true },
  paste: { code: 'KeyV', ctrl: true },
  selectAll: { code: 'KeyA', ctrl: true },
  back: { code: 'ArrowLeft', alt: true },
  forward: { code: 'ArrowRight', alt: true },
  reload: { code: 'KeyR', ctrl: true },
} satisfies Record<string, Shortcut>;

export type ShortcutAction = keyof typeof KEYBOARD_SHORTCUTS;
export const shortcutActions = Object.keys(KEYBOARD_SHORTCUTS) as ShortcutAction[];
const storageKey = 'platform.shortcuts.v1';
const supported =
  /^(?:Key[A-Z]|Digit[0-9]|Arrow(?:Up|Down|Left|Right)|F(?:[1-9]|1[0-2])|Enter|Space|Home|End|PageUp|PageDown|Insert|Delete)$/;
const editingTarget =
  'input,textarea,select,[contenteditable]:not([contenteditable="false"]),[role="textbox"]';
const nativeEditingKeys = new Set(['KeyA', 'KeyC', 'KeyX', 'KeyV', 'KeyZ', 'KeyY']);

function normalize(value: unknown): Shortcut | null {
  if (!value || typeof value !== 'object') return null;
  const { code, ctrl, alt, shift, meta } = value as Shortcut;
  if (typeof code !== 'string' || !supported.test(code)) return null;
  // Plain text keys must remain usable for typing. Function keys are intentional shortcuts.
  if (!(
    ctrl === true ||
    alt === true ||
    meta === true ||
    /^F\d+$/.test(code) ||
    (shift === true && !/^(?:Key|Digit|Space)/.test(code))
  ))
    return null;
  return {
    code,
    ctrl: ctrl === true,
    alt: alt === true,
    shift: shift === true,
    meta: meta === true,
  };
}

function eventCode(event: KeyboardEvent): string {
  if (event.code && event.code !== 'Unidentified') {
    return event.code === 'NumpadEnter' ? 'Enter' : event.code;
  }
  if (/^[a-z]$/i.test(event.key)) return `Key${event.key.toUpperCase()}`;
  if (/^\d$/.test(event.key)) return `Digit${event.key}`;
  return event.key === ' ' ? 'Space' : event.key;
}

export function shortcutFromEvent(event: KeyboardEvent): Shortcut | null {
  if (event.isComposing || event.getModifierState?.('AltGraph')) return null;
  return normalize({
    code: eventCode(event),
    ctrl: event.ctrlKey,
    alt: event.altKey,
    shift: event.shiftKey,
    meta: event.metaKey,
  });
}

const state = reactive<Partial<Record<ShortcutAction, Shortcut>>>({});

function same(a: Shortcut, b: Shortcut): boolean {
  return (
    a.code === b.code &&
    !!a.ctrl === !!b.ctrl &&
    !!a.alt === !!b.alt &&
    !!a.shift === !!b.shift &&
    !!a.meta === !!b.meta
  );
}

function bindings(action: ShortcutAction): readonly Shortcut[] {
  const custom = state[action];
  return custom ? [custom] : KEYBOARD_SHORTCUTS[action].defaults;
}

export function shortcutConflict(
  action: ShortcutAction,
  candidate: Shortcut,
): ShortcutAction | undefined {
  const scope = KEYBOARD_SHORTCUTS[action].scope;
  return shortcutActions.find((other) => {
    if (other === action) return false;
    const otherScope = KEYBOARD_SHORTCUTS[other].scope;
    return (
      (scope === 'global' || otherScope === 'global' || scope === otherScope) &&
      bindings(other).some((existing) => same(existing, candidate))
    );
  });
}

function load(raw: string | null): void {
  let saved: Partial<Record<ShortcutAction, unknown>> = {};
  try {
    saved = raw ? (JSON.parse(raw) ?? {}) : {};
  } catch {
    /* use defaults */
  }
  for (const action of shortcutActions) delete state[action];
  for (const action of shortcutActions) {
    const candidate = normalize(saved[action]);
    if (candidate) state[action] = candidate;
  }
  // Evaluate the complete saved mapping, not each entry against defaults that
  // may themselves have been reassigned by the user.
  for (let removed = true; removed;) {
    removed = false;
    for (const action of shortcutActions) {
      const candidate = state[action];
      if (candidate && shortcutConflict(action, candidate)) {
        delete state[action];
        removed = true;
      }
    }
  }
}

if (typeof window !== 'undefined') {
  try {
    load(window.localStorage.getItem(storageKey));
  } catch {
    /* session defaults */
  }
  const onStorage = (event: StorageEvent) => {
    if (event.key === storageKey || event.key === null) load(event.newValue);
  };
  window.addEventListener('storage', onStorage);
  if (import.meta.hot)
    import.meta.hot.dispose(() => window.removeEventListener('storage', onStorage));
}

function persist(): void {
  try {
    localStorage.setItem(storageKey, JSON.stringify(state));
  } catch {
    /* session preferences */
  }
}

export function setShortcut(action: ShortcutAction, value: Shortcut): boolean {
  const next = normalize(value);
  if (!next || shortcutConflict(action, next)) return false;
  state[action] = next;
  persist();
  return true;
}

export function resetShortcut(action?: ShortcutAction): ShortcutAction | undefined {
  if (action) {
    for (const binding of KEYBOARD_SHORTCUTS[action].defaults) {
      const conflict = shortcutConflict(action, binding);
      if (conflict) return conflict;
    }
    delete state[action];
  } else for (const key of shortcutActions) delete state[key];
  persist();
  return undefined;
}

export const shortcutOverrides = readonly(state);

export function matchesShortcut(event: KeyboardEvent, action: ShortcutAction): boolean {
  if (event.defaultPrevented || event.isComposing || event.getModifierState?.('AltGraph'))
    return false;
  if (event.target instanceof Element && event.target.closest('[data-shortcut-capture]'))
    return false;
  const candidate = shortcutFromEvent(event);
  if (!candidate) return false;
  if (
    isEditingShortcutTarget(event.target) &&
    (candidate.ctrl || candidate.meta) &&
    !candidate.alt &&
    nativeEditingKeys.has(candidate.code)
  )
    return false;
  return bindings(action).some((binding) => same(binding, candidate));
}

export function isEditingShortcutTarget(target: EventTarget | null): boolean {
  return target instanceof Element && !!target.closest(editingTarget);
}

const arrowLabels: Record<string, string> = {
  ArrowUp: '↑',
  ArrowDown: '↓',
  ArrowLeft: '←',
  ArrowRight: '→',
  BracketLeft: '[',
  BracketRight: ']',
};
export function formatShortcut(value: Shortcut, aria = false): string {
  return [
    value.ctrl && (aria ? 'Control' : 'Ctrl'),
    value.alt && 'Alt',
    value.shift && 'Shift',
    value.meta && (aria ? 'Meta' : '⌘'),
    (!aria && arrowLabels[value.code]) || value.code.replace(/^(?:Key|Digit)/, ''),
  ]
    .filter(Boolean)
    .join('+');
}

export function shortcutLabel(
  action: ShortcutAction,
  platform = globalThis.navigator?.platform ?? '',
): string {
  const options = bindings(action);
  const prefersMeta = isAppleKeyboard(platform);
  const display = options.find((value) => Boolean(value.meta) === prefersMeta) ?? options[0];
  return display ? formatShortcut(display) : '';
}

function isAppleKeyboard(platform: string): boolean {
  return /Mac|iPhone|iPad|iPod/i.test(platform);
}

export function browserShortcutLabel(
  action: keyof typeof BROWSER_SHORTCUTS,
  platform = globalThis.navigator?.platform ?? '',
): string {
  const value = BROWSER_SHORTCUTS[action];
  if (!isAppleKeyboard(platform)) return formatShortcut(value);
  if (action === 'back' || action === 'forward') {
    return formatShortcut({ meta: true, code: action === 'back' ? 'BracketLeft' : 'BracketRight' });
  }
  return formatShortcut({ code: value.code, meta: true });
}

export function shortcutAria(action: ShortcutAction): string {
  return bindings(action)
    .map((value) => formatShortcut(value, true))
    .join(' ');
}
