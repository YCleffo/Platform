/** Layout-viewport coordinates for overlays positioned with `position: fixed`. */
export function readOverlayViewport() {
  const viewport = window.visualViewport;
  const left = viewport?.offsetLeft ?? 0;
  const top = viewport?.offsetTop ?? 0;
  const width = viewport?.width ?? (document.documentElement.clientWidth || window.innerWidth);
  const height = viewport?.height ?? (document.documentElement.clientHeight || window.innerHeight);

  return { left, top, width, height, right: left + width, bottom: top + height };
}
