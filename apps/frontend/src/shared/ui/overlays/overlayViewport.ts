/** Layout-viewport coordinates for overlays positioned with `position: fixed`. */
export function readOverlayViewport() {
  const viewport = window.visualViewport;
  const left = viewport?.offsetLeft ?? 0;
  const top = viewport?.offsetTop ?? 0;
  const width = viewport?.width ?? (document.documentElement.clientWidth || window.innerWidth);
  const height = viewport?.height ?? (document.documentElement.clientHeight || window.innerHeight);

  return { left, top, width, height, right: left + width, bottom: top + height };
}

/** Observe zoom, soft-keyboard and viewport changes. Anchored panels also follow scrollports. */
export function observeOverlayViewport(onChange: EventListener, onScroll?: EventListener) {
  const viewport = window.visualViewport;
  window.addEventListener('resize', onChange);
  viewport?.addEventListener('resize', onChange);
  viewport?.addEventListener('scroll', onChange);
  if (onScroll) window.addEventListener('scroll', onScroll, { capture: true, passive: true });
  return () => {
    window.removeEventListener('resize', onChange);
    viewport?.removeEventListener('resize', onChange);
    viewport?.removeEventListener('scroll', onChange);
    if (onScroll) window.removeEventListener('scroll', onScroll, true);
  };
}

export const ANCHORED_PANEL_MARGIN = 12;
export const ANCHORED_PANEL_GAP = 6;

/** At least as wide as its anchor when viewport gutters permit it. */
export function anchoredPanelWidth(anchor: number, minimum: number, viewport: number): number {
  return Math.max(0, Math.min(Math.max(anchor, minimum), viewport - 2 * ANCHORED_PANEL_MARGIN));
}

/** Coordinates relative to an overlay covering the visual viewport. */
export function anchoredPanelPosition(
  viewport: ReturnType<typeof readOverlayViewport>,
  anchor: DOMRect,
  panel: HTMLElement,
  align: 'center' | 'end',
  scrollport: HTMLElement | null = null,
) {
  const margin = ANCHORED_PANEL_MARGIN;
  const gap = ANCHORED_PANEL_GAP;
  const width = Math.min(panel.offsetWidth, viewport.width - 2 * margin);
  const x = anchor.right - viewport.left - (align === 'end' ? width : (width + anchor.width) / 2);
  const below = viewport.bottom - anchor.bottom - margin - gap;
  const above = anchor.top - viewport.top - margin - gap;
  // An asynchronously populated list can grow after a previous layout capped the panel.
  const overflow = scrollport ? Math.max(0, scrollport.scrollHeight - scrollport.clientHeight) : 0;
  const flip = below < panel.offsetHeight + overflow && above > below;
  const available = flip ? above : below;
  return {
    left: Math.max(margin, Math.min(x, viewport.width - width - margin)) + 'px',
    top: flip ? 'auto' : anchor.bottom - viewport.top + gap + 'px',
    bottom: flip ? viewport.bottom - anchor.top + gap + 'px' : 'auto',
    width: width + 'px',
    maxHeight: Math.max(0, available) + 'px',
  };
}

/** Fixed or sticky shell elements in the same modal and fullscreen scope. */
export function readOverlayOccluders(anchor: HTMLElement) {
  const modal = anchor.closest('[aria-modal="true"]');
  const fullscreen = document.fullscreenElement;
  return Array.from(document.querySelectorAll<HTMLElement>('[data-overlay-occluder]')).flatMap(
    (element) => {
      if (element.closest('[aria-modal="true"]') !== modal) return [];
      if (fullscreen?.contains(anchor) && !fullscreen.contains(element)) return [];
      const style = getComputedStyle(element);
      if (!['fixed', 'sticky'].includes(style.position) || style.visibility === 'hidden') return [];
      const rect = element.getBoundingClientRect();
      return rect.width && rect.height ? [{ element, rect }] : [];
    },
  );
}

/** Visible area of an anchored control after scrollport and shell clipping. */
export function isOverlayAnchorVisible(anchor: HTMLElement): boolean {
  if (!anchor.isConnected) return false;
  const viewport = readOverlayViewport();
  const rect = anchor.getBoundingClientRect();
  let top = Math.max(viewport.top, rect.top);
  let bottom = Math.min(viewport.bottom, rect.bottom);
  let left = Math.max(viewport.left, rect.left);
  let right = Math.min(viewport.right, rect.right);
  const clips = /^(auto|scroll|hidden|clip|overlay)$/;

  for (
    let parent = anchor.parentElement;
    parent && parent !== document.body;
    parent = parent.parentElement
  ) {
    const style = getComputedStyle(parent);
    if (!clips.test(style.overflowX) && !clips.test(style.overflowY)) continue;
    const bounds = parent.getBoundingClientRect();
    if (clips.test(style.overflowX)) {
      const start = bounds.left + parent.clientLeft;
      left = Math.max(left, start);
      right = Math.min(right, start + parent.clientWidth);
    }
    if (clips.test(style.overflowY)) {
      const start = bounds.top + parent.clientTop;
      top = Math.max(top, start);
      bottom = Math.min(bottom, start + parent.clientHeight);
    }
    if (left >= right || top >= bottom) return false;
  }
  if (left >= right || top >= bottom) return false;

  for (const { element, rect: area } of readOverlayOccluders(anchor)) {
    if (element.contains(anchor)) continue;
    if (area.left <= left && area.right >= right && area.top <= top && area.bottom >= bottom) {
      return false;
    }
  }
  return true;
}
