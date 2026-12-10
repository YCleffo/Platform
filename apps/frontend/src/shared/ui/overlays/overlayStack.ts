export interface OverlayLayer {
  kind: 'modal' | 'picker' | 'menu';
  content: () => HTMLElement | null;
  anchor?: () => HTMLElement | null;
  inside?: (target: Node) => boolean;
  outside: (blocked: boolean) => void;
  escape: (event: KeyboardEvent) => void;
  /** Close without navigating Back and return whether the next menu can reuse the entry. */
  replace?: () => boolean;
}

interface Entry {
  layer: OverlayLayer;
  exiting: boolean;
  order: number;
}

const stack: Entry[] = [];
function topLayer(): OverlayLayer | undefined {
  for (let index = stack.length - 1; index >= 0; index--) {
    const entry = stack[index]!;
    if (!entry.exiting) return entry.layer;
  }
}
export type ReleaseOverlay = ((exiting?: boolean) => void) & {
  order: number;
  reusesHistoryEntry: boolean;
};

function onClick(event: MouseEvent): void {
  const top = topLayer();
  const target = event.target;
  if (!top || !(target instanceof Node) || event.defaultPrevented) return;
  // Dialog actions can trigger a temporary download link attached to body.
  // That synthetic click is not a gesture to dismiss the dialog.
  if (!event.isTrusted && target instanceof HTMLAnchorElement && target.hasAttribute('download'))
    return;
  const content = top.content();
  if (!content || content.contains(target) || top.inside?.(target)) return;

  const active = stack.filter((entry) => !entry.exiting);
  const parent = active.at(-2)?.layer;
  const trigger =
    target instanceof Element && target.closest('button[data-dropdown-trigger]:not(:disabled)');
  // A sibling trigger opens normally and registration replaces the old menu.
  // Do not let a click reach a trigger behind the containing dialog or picker.
  if (top.kind === 'menu' && trigger && (!parent || parent.content()?.contains(trigger))) return;

  // Other outside gestures belong to the top layer only when overlays are nested.
  const blocked = active.some((entry) => entry.layer.kind === 'modal') || active.length > 1;
  if (blocked) {
    event.preventDefault();
    event.stopImmediatePropagation();
  }
  top.outside(blocked);
}

function onKeydown(event: KeyboardEvent): void {
  const top = topLayer();
  if (!top || event.key !== 'Escape' || event.defaultPrevented) return;
  event.preventDefault();
  event.stopImmediatePropagation();
  top.escape(event);
}

/** All dialogs, pickers, and menus arbitrate outside click and Escape here. */
export function registerOverlay(layer: OverlayLayer): ReleaseOverlay {
  let reusesHistoryEntry = false;
  if (layer.kind === 'menu') {
    const anchor = layer.anchor?.();
    for (const entry of [...stack].reverse()) {
      if (
        entry.layer.kind === 'menu' &&
        (entry.exiting || !anchor || !entry.layer.content()?.contains(anchor))
      )
        if (entry.layer.replace?.()) reusesHistoryEntry = true;
    }
  }

  if (!stack.length) {
    document.addEventListener('click', onClick, true);
    // Let focused controls handle Escape first, for example a search pane inside
    // a preview. Unhandled Escape still belongs exclusively to the top overlay.
    document.documentElement.addEventListener('keydown', onKeydown);
  }
  const order =
    layer.kind === 'modal' ? 1 + stack.reduce((max, entry) => Math.max(max, entry.order), 0) : 0;
  const entry: Entry = { layer, exiting: false, order };
  stack.push(entry);

  const release = (exiting = false) => {
    const index = stack.indexOf(entry);
    if (index < 0) return;
    if (exiting) {
      entry.exiting = true;
      return;
    }
    stack.splice(index, 1);
    if (!stack.length) {
      document.removeEventListener('click', onClick, true);
      document.documentElement.removeEventListener('keydown', onKeydown);
    }
  };
  return Object.assign(release, { order, reusesHistoryEntry });
}
