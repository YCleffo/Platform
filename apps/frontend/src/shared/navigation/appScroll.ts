/** The shell owns the outer route viewport, even if a page scrolls in its own panel. */
export function appScrollViewport(): HTMLElement | null {
  return typeof document === 'undefined'
    ? null
    : document.querySelector<HTMLElement>('[data-app-scroll]');
}

export function appScrollContainer(): HTMLElement | null {
  const viewport = appScrollViewport();
  return viewport?.querySelector<HTMLElement>('[data-app-scroll-panel]') ?? viewport;
}
