import { vi } from 'vitest';

/** Change a component's available width without changing the viewport or matchMedia. */
export function mockContentWidth(selector: string, initial: number) {
  let width = initial;
  const subscribers = new Set<() => void>();
  vi.stubGlobal(
    'ResizeObserver',
    class implements ResizeObserver {
      private readonly targets = new Set<Element>();
      constructor(private readonly callback: ResizeObserverCallback) {}

      private notify = () => {
        const entries = [...this.targets].map(
          (target) =>
            ({
              target,
              contentRect: new DOMRect(0, 0, width, 200),
            }) as ResizeObserverEntry,
        );
        if (entries.length) this.callback(entries, this);
      };

      observe(target: Element) {
        if (!target.matches(selector)) return;
        this.targets.add(target);
        subscribers.add(this.notify);
        this.notify();
      }

      unobserve(target: Element) {
        this.targets.delete(target);
        if (!this.targets.size) this.disconnect();
      }

      disconnect() {
        subscribers.delete(this.notify);
        this.targets.clear();
      }
    },
  );
  return (next: number) => {
    width = next;
    for (const notify of [...subscribers]) notify();
    return new Promise<void>((resolve) => requestAnimationFrame(() => resolve()));
  };
}
