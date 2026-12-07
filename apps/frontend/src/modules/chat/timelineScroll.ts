export type TimelineAnchor = { id: string; offset: number };

const DEFAULT_BOTTOM_TOLERANCE = 48;

export function isNearTimelineBottom(
  box: HTMLElement,
  tolerance = DEFAULT_BOTTOM_TOLERANCE,
): boolean {
  return box.scrollHeight - box.scrollTop - box.clientHeight < tolerance;
}

export function readTimelineAnchor(box: HTMLElement | null): TimelineAnchor | null {
  if (!box) return null;
  const boxTop = box.getBoundingClientRect().top;
  const nodes = box.querySelectorAll<HTMLElement>('[data-message-id]');
  for (const node of nodes) {
    const rect = node.getBoundingClientRect();
    if (rect.height <= 0 && rect.top === 0) continue;
    if (rect.bottom > boxTop + 1 && node.dataset.messageId) {
      return { id: node.dataset.messageId, offset: rect.top - boxTop };
    }
  }
  return null;
}

export function restoreTimelineAnchor(
  box: HTMLElement | null,
  anchor: TimelineAnchor | null,
): boolean {
  if (!anchor || !box) return false;
  const node = box.querySelector<HTMLElement>(`[data-message-id="${anchor.id}"]`);
  if (!node) return false;
  const boxTop = box.getBoundingClientRect().top;
  const currentOffset = node.getBoundingClientRect().top - boxTop;
  const delta = currentOffset - anchor.offset;
  if (Math.abs(delta) < 1) return true;
  box.scrollTop += delta;
  return true;
}
