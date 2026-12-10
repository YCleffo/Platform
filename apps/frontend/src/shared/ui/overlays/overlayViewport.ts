/** Layout-viewport coordinates for overlays positioned with `position: fixed`. */
export function readOverlayViewport() {
  const viewport = window.visualViewport;
  const left = viewport?.offsetLeft ?? 0;
  const top = viewport?.offsetTop ?? 0;
  const width = viewport?.width ?? (document.documentElement.clientWidth || window.innerWidth);
  const height = viewport?.height ?? (document.documentElement.clientHeight || window.innerHeight);

  return { left, top, width, height, right: left + width, bottom: top + height };
}

export const ANCHORED_PANEL_MARGIN = 12;
export const ANCHORED_PANEL_GAP = 6;

/** At least as wide as its anchor when viewport gutters permit it. */
export function anchoredPanelWidth(anchor: number, minimum: number, viewport: number): number {
  return Math.max(0, Math.min(Math.max(anchor, minimum), viewport - 2 * ANCHORED_PANEL_MARGIN));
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

  const modal = anchor.closest('[aria-modal="true"]');
  for (const chrome of document.querySelectorAll<HTMLElement>('[data-overlay-occluder]')) {
    if (chrome.contains(anchor) || chrome.closest('[aria-modal="true"]') !== modal) continue;
    const style = getComputedStyle(chrome);
    if (style.position !== 'fixed' && style.position !== 'sticky') continue;
    const area = chrome.getBoundingClientRect();
    if (area.left <= left && area.right >= right && area.top <= top && area.bottom >= bottom) {
      return false;
    }
  }
  return true;
}
