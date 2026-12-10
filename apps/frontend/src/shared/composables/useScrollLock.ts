import { appScrollContainer } from '@/shared/navigation/appScroll';

let lockCount = 0;
let previousOverflow = '';
let previousPaddingRight = '';
let lockedByUs = false;
let lockedContent: HTMLElement | null = null;
let previousContentOverflow = '';

/** Nested-safe scroll lock for overlays; restores the previous overflow and inline padding. */
export function lockScroll(): void {
  if (lockCount === 0) {
    lockedContent = appScrollContainer();
    if (lockedContent) {
      previousContentOverflow = lockedContent.style.overflowY;
      lockedContent.style.overflowY = 'hidden';
    }
    previousOverflow = document.body.style.overflow;
    previousPaddingRight = document.body.style.paddingRight;
    const scrollbar = Math.max(0, window.innerWidth - document.documentElement.clientWidth);
    if (scrollbar > 0) {
      const current = Number.parseFloat(getComputedStyle(document.body).paddingRight) || 0;
      document.body.style.paddingRight = `${current + scrollbar}px`;
    }
    document.body.style.overflow = 'hidden';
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
  if (lockedContent) lockedContent.style.overflowY = previousContentOverflow;
  lockedContent = null;
  previousContentOverflow = '';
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
