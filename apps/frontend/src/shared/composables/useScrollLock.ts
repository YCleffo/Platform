import { appScrollContainer, appScrollViewport } from '@/shared/navigation/appScroll';
import { isInsideActiveOverlay } from '@/shared/ui/overlays/overlayStack';

let lockCount = 0;
let previousOverflow = '';
let previousPaddingRight = '';
let lockedByUs = false;
let releaseScrollports: (() => void)[] = [];

function freezeScrollport(element: HTMLElement): () => void {
  const top = element.scrollTop;
  function restorePosition(): void {
    const availableTop = Math.min(top, Math.max(0, element.scrollHeight - element.clientHeight));
    if (element.scrollTop !== availableTop) element.scrollTop = availableTop;
  }
  element.setAttribute('data-app-scroll-locked', '');
  element.addEventListener('scroll', restorePosition, { passive: true });
  return () => {
    element.removeEventListener('scroll', restorePosition);
    element.removeAttribute('data-app-scroll-locked');
  };
}

function stopBackgroundWheel(event: WheelEvent): void {
  if (!event.ctrlKey && event.target instanceof Node && !isInsideActiveOverlay(event.target))
    event.preventDefault();
}

/** Freeze overlay background interaction without changing app scrollport geometry. */
export function lockScroll(): void {
  if (lockCount === 0) {
    for (const element of new Set([appScrollViewport(), appScrollContainer()])) {
      if (element) releaseScrollports.push(freezeScrollport(element));
    }
    previousOverflow = document.body.style.overflow;
    previousPaddingRight = document.body.style.paddingRight;
    const scrollbar = Math.max(0, window.innerWidth - document.documentElement.clientWidth);
    if (scrollbar > 0) {
      const current = Number.parseFloat(getComputedStyle(document.body).paddingRight) || 0;
      document.body.style.paddingRight = `${current + scrollbar}px`;
    }
    document.body.style.overflow = 'hidden';
    document.addEventListener('wheel', stopBackgroundWheel, { capture: true, passive: false });
    lockedByUs = true;
  }
  lockCount += 1;
}

export function unlockScroll(): void {
  if (lockCount === 0) {
    return;
  }
  lockCount -= 1;
  if (lockCount === 0) {
    document.body.style.overflow = previousOverflow;
    document.body.style.paddingRight = previousPaddingRight;
    previousOverflow = '';
    previousPaddingRight = '';
    unlockContent();
    lockedByUs = false;
  }
}

function unlockContent(): void {
  document.removeEventListener('wheel', stopBackgroundWheel, true);
  releaseScrollports.forEach((release) => release());
  releaseScrollports = [];
}

/** Testing helper: clears nested-lock bookkeeping between isolated mounts. */
export function resetScrollLock(): void {
  lockCount = 0;
  previousOverflow = '';
  previousPaddingRight = '';
  unlockContent();
  if (lockedByUs) {
    document.body.style.overflow = '';
    document.body.style.paddingRight = '';
    lockedByUs = false;
  }
}
