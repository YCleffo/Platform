import { onUpdated, watch } from 'vue';
import { useAppearance } from '@/app/appearance';

/** Smoothly moves flex groups between rows. The host owns their relative positioning. */
export function useOverflowMotion(
  host: () => HTMLElement | null,
  animateBlock: () => boolean = () => true,
): void {
  const { reducedMotion } = useAppearance();
  let measure = () => {};
  let cancel = () => {};
  onUpdated(() => measure());
  watch(reducedMotion, (reduced) => {
    if (reduced) cancel();
  });

  watch(
    host,
    (element, _, cleanup) => {
      if (!element || typeof ResizeObserver === 'undefined' || !element.animate) return;
      const observed = new Set<HTMLElement>();
      const moves = new Map<HTMLElement, Animation>();
      type Position = { x: number; y: number; height: number };
      let previous: Map<HTMLElement, Position> | undefined;
      let previousHeight = 0;
      let resize: Animation | undefined;

      function stop(): void {
        resize?.cancel();
        resize = undefined;
        for (const move of moves.values()) move.cancel();
        moves.clear();
      }

      function update(): void {
        const current = new Map<HTMLElement, Position>();
        for (const child of element!.children) {
          if (!(child instanceof HTMLElement) || !child.offsetHeight) continue;
          current.set(child, {
            x: child.offsetLeft,
            y: child.offsetTop,
            height: child.offsetHeight,
          });
          if (!observed.has(child)) {
            observer.observe(child);
            observed.add(child);
          }
        }
        for (const child of observed) {
          if (current.has(child)) continue;
          observer.unobserve(child);
          observed.delete(child);
          moves.get(child)?.cancel();
          moves.delete(child);
        }

        const height = Math.max(0, ...[...current.values()].map(({ y, height }) => y + height));
        const last = previous;
        const lastHeight = previousHeight;
        previous = current;
        previousHeight = height;
        if (
          !last ||
          !height ||
          !lastHeight ||
          reducedMotion.value ||
          (height === lastHeight &&
            ![...current].some(([child, pos]) => last.get(child)?.y !== pos.y))
        )
          return;

        const style = getComputedStyle(element!);
        const time = style.animationDuration;
        const duration = Number.parseFloat(time) * (time.endsWith('ms') ? 1 : 1000);
        if (!(duration > 0)) return;
        const timing = { duration, easing: style.animationTimingFunction };

        if (animateBlock() && height !== lastHeight) {
          const from = resize ? element!.getBoundingClientRect().height : lastHeight;
          resize?.cancel();
          const animation = element!.animate(
            [
              { height: `${from}px`, overflow: 'clip' },
              { height: `${height}px`, overflow: 'clip' },
            ],
            timing,
          );
          resize = animation;
          animation.onfinish = () => {
            if (resize === animation) resize = undefined;
          };
        }

        for (const [child, next] of current) {
          const old = last.get(child);
          if (!old || (old.x === next.x && old.y === next.y)) continue;
          const running = moves.get(child);
          const [currentX = 0, currentY = 0] = running
            ? getComputedStyle(child)
                .translate.split(' ')
                .map((value) => Number.parseFloat(value) || 0)
            : [];
          running?.cancel();
          const animation = child.animate(
            [
              { translate: `${old.x - next.x + currentX}px ${old.y - next.y + currentY}px` },
              { translate: '0px 0px' },
            ],
            timing,
          );
          moves.set(child, animation);
          animation.onfinish = () => {
            if (moves.get(child) === animation) moves.delete(child);
          };
        }
      }

      // Container queries and child controls can settle in several Vue updates
      // before the first layout. Only animate positions the user could have seen.
      const observer = new ResizeObserver(() => {
        update();
        measure = update;
      });
      observer.observe(element);
      cancel = stop;
      cleanup(() => {
        observer.disconnect();
        stop();
        measure = () => {};
        cancel = () => {};
      });
    },
    { flush: 'post' },
  );
}
