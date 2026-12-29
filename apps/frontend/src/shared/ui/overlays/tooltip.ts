import type { DirectiveBinding, ObjectDirective } from 'vue';
import {
  isOverlayAnchorVisible,
  observeOverlayViewport,
  readOverlayOccluders,
  readOverlayViewport,
} from './overlayViewport';
import './tooltip.css';

type Content = string | boolean | undefined;
interface TooltipOptions {
  right: boolean;
  press: boolean;
  delayed: boolean;
  cursor: boolean;
  overflow: boolean;
}

const margin = 8;
const gap = 8;
const headerGap = 4;
const triggers = new WeakMap<
  HTMLElement,
  { update: (content: Content) => void; destroy: () => void }
>();
let dismissActive: ((animate?: boolean) => void) | undefined;
let leaving: { trigger: HTMLElement; node: HTMLElement } | undefined;
let nextId = 0;

function clearLeaving(trigger?: HTMLElement) {
  if (!leaving || (trigger && leaving.trigger !== trigger)) return;
  leaving.node.remove();
  leaving = undefined;
}

/** Close both the active hint and its fading predecessor when a control moves. */
export function dismissTooltip(): void {
  dismissActive?.(false);
  clearLeaving();
}

function fadeOut(trigger: HTMLElement, node: HTMLElement) {
  clearLeaving();
  node.setAttribute('aria-hidden', 'true');
  node.classList.add('app-tooltip__bubble--leaving');
  const fade = node
    .getAnimations?.()
    .find(
      (animation) =>
        'transitionProperty' in animation && animation.transitionProperty === 'opacity',
    );
  if (!fade) {
    node.remove();
    return;
  }
  const entry = { trigger, node };
  leaving = entry;
  const done = () => {
    node.remove();
    if (leaving === entry) leaving = undefined;
  };
  void fade.finished.then(done, done);
}

function positionTooltip(
  trigger: HTMLElement,
  bubble: HTMLElement,
  options: TooltipOptions,
  cursorX?: number,
): boolean {
  if (options.overflow) {
    // The link owns hover and keyboard focus, but its label may have a smaller grid cell.
    const label = trigger.querySelector<HTMLElement>('[data-tooltip-label]') ?? trigger;
    if (label.scrollWidth <= label.clientWidth) return false;
  }
  const { left, top, right, bottom, width, height } = readOverlayViewport();
  const anchor = trigger.getBoundingClientRect();

  if (
    width <= 2 * margin ||
    height <= 2 * margin ||
    !anchor.width ||
    !anchor.height ||
    anchor.right <= left ||
    anchor.left >= right ||
    anchor.bottom <= top ||
    anchor.top >= bottom ||
    !isOverlayAnchorVisible(trigger)
  )
    return false;

  bubble.style.setProperty(
    '--app-tooltip-max-width',
    `${Math.min(width * 0.6, width - 2 * margin)}px`,
  );
  bubble.style.setProperty('--app-tooltip-max-height', `${height - 2 * margin}px`);
  const box = bubble.getBoundingClientRect();
  const overlays = readOverlayOccluders(trigger);
  const header = overlays.find(
    ({ element }) => element.matches('header') && element.contains(trigger),
  );
  const occluders = header ? overlays.filter((entry) => entry !== header) : overlays;
  const anchorGap = header ? headerGap : gap;
  const containing = occluders.find(({ element }) => element.contains(trigger))?.rect ?? anchor;
  const anchorX = options.cursor
    ? cursorX === undefined
      ? anchor.left
      : cursorX + anchorGap
    : anchor.left + (anchor.width - box.width) / 2;
  const bubbleX = Math.max(left + margin, Math.min(anchorX, right - margin - box.width));
  const centerY = Math.max(
    top + margin,
    Math.min(anchor.top + (anchor.height - box.height) / 2, bottom - margin - box.height),
  );
  const below = { x: bubbleX, y: containing.bottom + anchorGap };
  const above = { x: bubbleX, y: containing.top - anchorGap - box.height };
  const vertical = options.cursor ? [above, below] : [below, above];
  const horizontal = [
    { x: containing.right + anchorGap, y: centerY },
    { x: containing.left - anchorGap - box.width, y: centerY },
  ];
  const candidates = options.right ? [...horizontal, ...vertical] : [...vertical, ...horizontal];
  const position = candidates.find(
    ({ x, y }) =>
      x >= left + margin &&
      x + box.width <= right - margin &&
      y >= top + margin &&
      y + box.height <= bottom - margin &&
      !occluders.some(
        ({ rect }) =>
          x < rect.right &&
          x + box.width > rect.left &&
          y < rect.bottom &&
          y + box.height > rect.top,
      ),
  );
  if (!position) return false;
  bubble.style.left = `${position.x}px`;
  bubble.style.top = `${position.y}px`;
  return true;
}

function connectTooltip(trigger: HTMLElement, content: Content, options: TooltipOptions) {
  const { cursor, delayed, press } = options;
  const lifetime = new AbortController();
  let active: AbortController | undefined;
  let bubble: HTMLElement | undefined;
  let described: HTMLElement | undefined;
  let frame = 0;
  let openTimer = 0;
  let hoveringTrigger = false;
  let keyboardFocus = false;
  let cursorX: number | undefined;

  const getContent = () => (content === true ? trigger.getAttribute('aria-label') : content) || '';

  function hide(animate = true) {
    cancelShow();
    cancelAnimationFrame(frame);
    frame = 0;
    active?.abort();
    active = undefined;
    clearDescription();
    const closed = bubble;
    bubble = undefined;
    if (dismissActive === hide) dismissActive = undefined;
    if (closed) {
      if (animate) fadeOut(trigger, closed);
      else closed.remove();
    }
  }

  function start(): AbortSignal {
    if (active) return active.signal;
    dismissActive?.(false);
    dismissActive = hide;
    active = new AbortController();
    const { signal } = active;
    document.addEventListener(
      'keydown',
      (event) => {
        if (event.key === 'Escape') hide();
      },
      { capture: true, signal },
    );
    document.addEventListener(
      'pointerdown',
      (event) => {
        if (!(press && event.target instanceof Node && trigger.contains(event.target))) hide();
      },
      { capture: true, signal },
    );
    window.addEventListener('blur', () => hide(false), { signal });
    return signal;
  }

  function cancelShow() {
    clearTimeout(openTimer);
    openTimer = 0;
  }

  function requestShow(fromKeyboard = false) {
    if (bubble || (fromKeyboard && !delayed)) {
      show();
    } else if (!openTimer) {
      start();
      const delayToken = delayed ? '--tooltip-long-open-delay' : '--tooltip-open-delay';
      const rawDelay = getComputedStyle(document.documentElement)
        .getPropertyValue(delayToken)
        .trim();
      const parsedDelay = parseFloat(rawDelay);
      const delay = Number.isFinite(parsedDelay)
        ? rawDelay.endsWith('s') && !rawDelay.endsWith('ms')
          ? parsedDelay * 1000
          : parsedDelay
        : 0;
      openTimer = window.setTimeout(() => {
        openTimer = 0;
        if (hoveringTrigger || keyboardFocus) show();
      }, delay);
    }
  }

  function reposition() {
    frame = 0;
    if (bubble && !positionTooltip(trigger, bubble, options, cursorX)) hide(false);
  }

  function schedulePosition() {
    if (bubble && !frame) frame = requestAnimationFrame(reposition);
  }

  function clearDescription() {
    if (!described || !bubble) return;
    const ids = described
      .getAttribute('aria-describedby')
      ?.split(/\s+/)
      .filter((id) => id && id !== bubble?.id);
    if (ids?.length) described.setAttribute('aria-describedby', ids.join(' '));
    else described.removeAttribute('aria-describedby');
    described = undefined;
  }

  function syncDescription() {
    if (!bubble) return;
    const target =
      document.activeElement instanceof HTMLElement && trigger.contains(document.activeElement)
        ? document.activeElement
        : trigger;
    const text = bubble.textContent;
    if (described && described !== target) clearDescription();
    const labelledBy = target.getAttribute('aria-labelledby')?.trim().split(/\s+/);
    if (
      text === target.getAttribute('aria-label') ||
      text === target.textContent?.trim() ||
      labelledBy?.some((id) => document.getElementById(id)?.textContent?.trim() === text)
    ) {
      clearDescription();
      return;
    }
    if (!target.matches('button, a[href], input, [tabindex]') || described === target) return;
    const description = target.getAttribute('aria-describedby');
    target.setAttribute(
      'aria-describedby',
      description ? description + ' ' + bubble.id : bubble.id,
    );
    described = target;
  }

  function show() {
    const message = getContent();
    if (!message) {
      hide(false);
      return;
    }
    if (bubble) {
      syncDescription();
      return;
    }

    cancelShow();
    const signal = start();
    clearLeaving();
    bubble = document.createElement('span');
    bubble.className = 'app-tooltip__bubble';
    bubble.id = `app-tooltip-${++nextId}`;
    bubble.setAttribute('role', 'tooltip');
    const label = document.createElement('span');
    label.className = 'app-tooltip__content';
    label.textContent = message;
    bubble.append(label);
    const fullscreen = document.fullscreenElement;
    const host = fullscreen?.contains(trigger) ? fullscreen : document.body;
    host.append(bubble);
    reposition();
    if (!bubble) return;
    syncDescription();

    const stopViewport = observeOverlayViewport(schedulePosition, schedulePosition);
    document.addEventListener('fullscreenchange', () => hide(false), { signal });

    const resize = new ResizeObserver(schedulePosition);
    resize.observe(trigger);
    resize.observe(bubble);
    const intersection = new IntersectionObserver(([entry]) => {
      if (!signal.aborted && entry && !entry.isIntersecting) hide(false);
    });
    intersection.observe(trigger);
    signal.addEventListener(
      'abort',
      () => {
        stopViewport();
        resize.disconnect();
        intersection.disconnect();
      },
      { once: true },
    );
  }

  const { signal } = lifetime;
  trigger.addEventListener(
    'pointerenter',
    (event) => {
      if (event.pointerType === 'touch') return;
      hoveringTrigger = true;
      if (cursor) cursorX = event.clientX;
      requestShow();
    },
    { signal },
  );
  if (cursor) {
    trigger.addEventListener(
      'pointermove',
      (event) => {
        if (!hoveringTrigger || event.pointerType === 'touch') return;
        cursorX = event.clientX;
        schedulePosition();
      },
      { passive: true, signal },
    );
  }
  if (press) {
    trigger.addEventListener(
      'click',
      () => {
        if (bubble && !hoveringTrigger && !keyboardFocus) hide();
        else show();
      },
      { signal },
    );
  }
  trigger.addEventListener(
    'pointerleave',
    (event) => {
      if (event.pointerType === 'touch') return;
      hoveringTrigger = false;
      cursorX = undefined;
      if (!keyboardFocus) hide();
      else if (cursor) schedulePosition();
    },
    { signal },
  );
  trigger.addEventListener(
    'focusin',
    (event) => {
      if (!(event.target instanceof HTMLElement) || !event.target.matches(':focus-visible')) return;
      keyboardFocus = true;
      requestShow(true);
    },
    { signal },
  );
  trigger.addEventListener(
    'focusout',
    () => {
      keyboardFocus = false;
      if (!hoveringTrigger) hide();
    },
    { signal },
  );

  return {
    update(value: Content) {
      content = value;
      const label = bubble?.firstElementChild;
      if (!label) return;
      const message = getContent();
      if (!message) hide();
      else if (label.textContent !== message) {
        label.textContent = message;
        syncDescription();
        schedulePosition();
      }
    },
    destroy() {
      hide(false);
      clearLeaving(trigger);
      lifetime.abort();
    },
  };
}

function disconnectTooltip(trigger: HTMLElement) {
  triggers.get(trigger)?.destroy();
  triggers.delete(trigger);
}

function syncTooltip(trigger: HTMLElement, { value, modifiers }: DirectiveBinding<Content>) {
  if (!value) {
    disconnectTooltip(trigger);
    return;
  }
  const existing = triggers.get(trigger);
  if (existing) existing.update(value);
  else
    triggers.set(
      trigger,
      connectTooltip(trigger, value, {
        right: Boolean(modifiers.right),
        press: Boolean(modifiers.press),
        delayed: Boolean(modifiers.delayed),
        cursor: Boolean(modifiers.cursor),
        overflow: Boolean(modifiers.overflow),
      }),
    );
}

export const vTooltip: ObjectDirective<HTMLElement, Content> = {
  mounted: syncTooltip,
  updated: syncTooltip,
  beforeUnmount: disconnectTooltip,
};
