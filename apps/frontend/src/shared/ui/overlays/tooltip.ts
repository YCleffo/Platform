import type { DirectiveBinding, ObjectDirective } from 'vue';
import {
  isOverlayAnchorVisible,
  readOverlayOccluders,
  readOverlayViewport,
} from './overlayViewport';
import './tooltip.css';

type Content = string | boolean | undefined;

const margin = 8;
const gap = 8;
const delayedOpenMs = 500;
const triggers = new WeakMap<
  HTMLElement,
  { update: (content: Content) => void; destroy: () => void }
>();
let dismissActive: (() => void) | undefined;
let nextId = 0;

function positionTooltip(trigger: HTMLElement, bubble: HTMLElement, preferRight: boolean): boolean {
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
  const occluders = readOverlayOccluders(trigger);
  const containing = occluders.find(({ element }) => element.contains(trigger))?.rect ?? anchor;
  const centerX = Math.max(
    left + margin,
    Math.min(anchor.left + (anchor.width - box.width) / 2, right - margin - box.width),
  );
  const centerY = Math.max(
    top + margin,
    Math.min(anchor.top + (anchor.height - box.height) / 2, bottom - margin - box.height),
  );
  const vertical = [
    { x: centerX, y: containing.bottom + gap },
    { x: centerX, y: containing.top - gap - box.height },
  ];
  const horizontal = [
    { x: containing.right + gap, y: centerY },
    { x: containing.left - gap - box.width, y: centerY },
  ];
  const candidates = preferRight ? [...horizontal, ...vertical] : [...vertical, ...horizontal];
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
  bubble.dataset.below = String(position === vertical[0]);
  return true;
}

function connectTooltip(
  trigger: HTMLElement,
  content: Content,
  preferRight: boolean,
  press: boolean,
  delayed: boolean,
) {
  const lifetime = new AbortController();
  let active: AbortController | undefined;
  let bubble: HTMLElement | undefined;
  let described: HTMLElement | undefined;
  let frame = 0;
  let closeTimer = 0;
  let openTimer = 0;
  let hoveringTrigger = false;
  let hoveringBubble = false;
  let keyboardFocus = false;

  const getContent = () => (content === true ? trigger.getAttribute('aria-label') : content) || '';

  function hide() {
    cancelShow();
    clearTimeout(closeTimer);
    cancelAnimationFrame(frame);
    frame = 0;
    active?.abort();
    active = undefined;
    clearDescription();
    bubble?.remove();
    bubble = undefined;
    hoveringBubble = false;
    if (dismissActive === hide) dismissActive = undefined;
  }

  function cancelShow() {
    clearTimeout(openTimer);
    openTimer = 0;
  }

  function requestShow() {
    if (!delayed || bubble) {
      show();
    } else if (!openTimer) {
      openTimer = window.setTimeout(() => {
        openTimer = 0;
        if (hoveringTrigger || keyboardFocus) show();
      }, delayedOpenMs);
    }
  }

  function reposition() {
    frame = 0;
    if (bubble && !positionTooltip(trigger, bubble, preferRight)) hide();
  }

  function schedulePosition() {
    if (bubble && !frame) frame = requestAnimationFrame(reposition);
  }

  function scheduleHide() {
    clearTimeout(closeTimer);
    closeTimer = window.setTimeout(() => {
      if (!hoveringTrigger && !hoveringBubble && !keyboardFocus) hide();
    }, 150);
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
    if (text === target.getAttribute('aria-label') || text === target.textContent?.trim()) {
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
    clearTimeout(closeTimer);
    const message = getContent();
    if (!message) return;
    if (bubble) {
      syncDescription();
      return;
    }

    dismissActive?.();
    dismissActive = hide;
    active = new AbortController();
    const { signal } = active;
    bubble = document.createElement('span');
    bubble.className = 'app-tooltip__bubble';
    bubble.id = `app-tooltip-${++nextId}`;
    bubble.setAttribute('role', 'tooltip');
    bubble.textContent = message;
    const fullscreen = document.fullscreenElement;
    const host = fullscreen?.contains(trigger) ? fullscreen : document.body;
    host.append(bubble);
    reposition();
    if (!bubble) return;
    syncDescription();

    bubble.addEventListener(
      'pointerenter',
      () => {
        hoveringBubble = true;
        clearTimeout(closeTimer);
      },
      { signal },
    );
    bubble.addEventListener(
      'pointerleave',
      () => {
        hoveringBubble = false;
        scheduleHide();
      },
      { signal },
    );
    window.addEventListener('scroll', schedulePosition, { capture: true, passive: true, signal });
    window.addEventListener('resize', schedulePosition, { signal });
    window.visualViewport?.addEventListener('resize', schedulePosition, { signal });
    window.visualViewport?.addEventListener('scroll', schedulePosition, { signal });
    document.addEventListener('fullscreenchange', hide, { signal });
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

    const resize = new ResizeObserver(schedulePosition);
    resize.observe(trigger);
    resize.observe(bubble);
    const intersection = new IntersectionObserver(([entry]) => {
      if (!signal.aborted && entry && !entry.isIntersecting) hide();
    });
    intersection.observe(trigger);
    signal.addEventListener(
      'abort',
      () => {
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
      requestShow();
    },
    { signal },
  );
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
    () => {
      hoveringTrigger = false;
      if (!keyboardFocus) cancelShow();
      scheduleHide();
    },
    { signal },
  );
  trigger.addEventListener(
    'focusin',
    (event) => {
      if (!(event.target instanceof HTMLElement) || !event.target.matches(':focus-visible')) return;
      keyboardFocus = true;
      requestShow();
    },
    { signal },
  );
  trigger.addEventListener(
    'focusout',
    () => {
      keyboardFocus = false;
      if (!hoveringTrigger && !hoveringBubble) hide();
    },
    { signal },
  );

  return {
    update(value: Content) {
      content = value;
      if (!bubble) return;
      const message = getContent();
      if (!message) hide();
      else if (bubble.textContent !== message) {
        bubble.textContent = message;
        syncDescription();
        schedulePosition();
      }
    },
    destroy() {
      hide();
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
      connectTooltip(
        trigger,
        value,
        Boolean(modifiers.right),
        Boolean(modifiers.press),
        Boolean(modifiers.delayed),
      ),
    );
}

export const vTooltip: ObjectDirective<HTMLElement, Content> = {
  mounted: syncTooltip,
  updated: syncTooltip,
  beforeUnmount: disconnectTooltip,
};
