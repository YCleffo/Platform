/** Only the public/commercial app shell owns an inner route scroll container. */
export function appScrollContainer(): HTMLElement | null {
  return typeof document === 'undefined'
    ? null
    : document.querySelector<HTMLElement>('[data-app-scroll]');
}
