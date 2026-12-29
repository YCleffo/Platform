<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';

const hoverPreviewDelayMs = 4;

const props = withDefaults(
  defineProps<{
    label: string;
    activeKey?: string;
    orientation?: 'vertical' | 'horizontal';
    markerSize?: 's' | 'm';
    hoverPreview?: boolean;
    menu?: boolean;
  }>(),
  { orientation: 'vertical' },
);
const nav = ref<HTMLElement | null>(null);
const linkSelector = props.menu
  ? '[data-menu-id][aria-checked]:not([hidden])'
  : 'a[href]:not([hidden])';
const activeSelector = props.menu ? '[aria-checked="true"]' : '[aria-current="page"]';
const marker = shallowRef<Record<string, string>>();
const hovering = shallowRef<HTMLElement | null>(null);
const focused = shallowRef<HTMLElement | null>(null);
const pointerOnLink = ref(false);
const pressed = ref(false);
const glideSpeed = ref(0);
const horizontal = computed(() => props.orientation === 'horizontal');
const elasticHover = computed(() => !horizontal.value && props.hoverPreview);
let observer: ResizeObserver | undefined;
let linksObserver: MutationObserver | undefined;
let observedLinks = new Set<HTMLElement>();
let pendingHover: { link: HTMLElement; timer: ReturnType<typeof setTimeout> } | undefined;
let lastPointer: { y: number; time: number } | undefined;
let pointerSpeed = 0;

function linkAt(target: EventTarget | null): HTMLElement | null {
  const link = target instanceof Element ? target.closest<HTMLElement>(linkSelector) : null;
  return link && nav.value?.contains(link) && link.getAttribute('aria-disabled') !== 'true'
    ? link
    : null;
}

function position(): void {
  const root = nav.value;
  const links = root?.querySelectorAll<HTMLElement>(linkSelector);
  if (!root || !links || links.length < (props.menu ? 1 : 2)) {
    marker.value = undefined;
    return;
  }
  const active = root.querySelector<HTMLElement>(activeSelector);
  const target = [
    horizontal.value || elasticHover.value ? hovering.value : null,
    horizontal.value || props.menu ? focused.value : null,
    active,
  ].find((item) => item && !item.hidden && root.contains(item));
  if (!target) {
    marker.value = undefined;
    return;
  }
  const length = horizontal.value ? target.offsetWidth : target.offsetHeight;
  const compact = props.markerSize === 's' && !horizontal.value && !props.menu;
  const size = length * (compact ? 0.5 : 0.64);
  const center = (length - size) / 2;
  // A menu scrolls inside its rail. Its last row can sit below the visible viewport.
  const last = links[links.length - 1]!;
  marker.value = {
    ...(props.menu ? { '--nav-marker-bound': `${last.offsetTop + last.offsetHeight}px` } : {}),
    '--nav-marker-x': `${horizontal.value ? target.offsetLeft + center : 0}px`,
    '--nav-marker-y': `${target.offsetTop + (horizontal.value ? target.offsetHeight : center)}px`,
    '--nav-marker-length': `${size}px`,
  };
}

function observeLinks(): void {
  if (!observer || !nav.value) return;
  const next = new Set(nav.value.querySelectorAll<HTMLElement>(linkSelector));
  for (const link of observedLinks) {
    if (!next.has(link)) observer.unobserve(link);
  }
  for (const link of next) {
    if (!observedLinks.has(link)) observer.observe(link);
  }
  observedLinks = next;
}

function trackPointer(event: PointerEvent): void {
  if (!elasticHover.value || event.pointerType === 'touch') return;
  if (props.menu && focused.value && (event.movementX || event.movementY)) onPointerOver(event);
  const elapsed = event.timeStamp - (lastPointer?.time ?? event.timeStamp);
  if (lastPointer && elapsed > 0 && elapsed < 100) {
    const speed = Math.min(1, Math.abs(event.clientY - lastPointer.y) / (elapsed * 1.5));
    pointerSpeed = (pointerSpeed + speed) / 2;
  } else {
    pointerSpeed = 0;
  }
  lastPointer = { y: event.clientY, time: event.timeStamp };
}

function previewLink(link: HTMLElement): void {
  // Sample once per destination so mousemove cannot retime a glide in progress.
  glideSpeed.value = pointerSpeed;
  hovering.value = link;
}

function onPointerOver(event: PointerEvent): void {
  if ((!horizontal.value && !elasticHover.value) || event.pointerType === 'touch') return;
  const link = linkAt(event.target);
  if (horizontal.value) {
    hovering.value = link;
    return;
  }
  if (props.menu) focused.value = null;
  pointerOnLink.value = Boolean(link);
  if (pendingHover?.link === link) return;
  cancelHoverPreview();
  if (!link && props.menu) hovering.value = null;
  if (!link || link === hovering.value) return;

  const motionScale = Number.parseFloat(
    getComputedStyle(link.ownerDocument.documentElement).getPropertyValue('--ui-motion-scale'),
  );
  const delay = hoverPreviewDelayMs * (Number.isFinite(motionScale) ? Math.min(motionScale, 1) : 1);
  if (delay <= 0) {
    previewLink(link);
    return;
  }
  // A brief pass over an item never interrupts the capsule's current glide.
  pendingHover = {
    link,
    timer: setTimeout(() => {
      pendingHover = undefined;
      previewLink(link);
    }, delay),
  };
}

function cancelHoverPreview(): void {
  if (!pendingHover) return;
  clearTimeout(pendingHover.timer);
  pendingHover = undefined;
}

function onPointerDown(event: PointerEvent): void {
  const link = linkAt(event.target);
  if (!link || (!horizontal.value && !elasticHover.value)) return;
  if (elasticHover.value) {
    cancelHoverPreview();
    if (link !== hovering.value) previewLink(link);
  }
  pressed.value = true;
}

function onPointerUp(event: PointerEvent): void {
  if (elasticHover.value && event.pointerType === 'touch') resetPointer();
  else pressed.value = false;
}

function onFocus(event: FocusEvent): void {
  if (!horizontal.value && !props.menu) return;
  const link = linkAt(event.target);
  if (props.menu) resetPointer();
  focused.value = props.menu || link?.matches(':focus-visible') ? link : null;
}

function resetPointer(): void {
  cancelHoverPreview();
  lastPointer = undefined;
  pointerSpeed = 0;
  glideSpeed.value = 0;
  pointerOnLink.value = false;
  hovering.value = null;
  pressed.value = false;
}

watch(
  [() => props.activeKey, () => props.markerSize, horizontal, elasticHover, hovering, focused],
  position,
  {
    flush: 'post',
  },
);
onMounted(() => {
  position();
  if (!nav.value) return;
  if (typeof ResizeObserver !== 'undefined') {
    observer = new ResizeObserver(position);
    observer.observe(nav.value);
    observeLinks();
  }
  linksObserver = new MutationObserver(() => {
    observeLinks();
    position();
  });
  linksObserver.observe(nav.value, {
    subtree: true,
    childList: true,
    attributes: true,
    attributeFilter: props.menu
      ? ['aria-checked', 'aria-disabled', 'hidden']
      : ['href', 'aria-current', 'hidden'],
  });
});
onBeforeUnmount(() => {
  cancelHoverPreview();
  observer?.disconnect();
  observedLinks.clear();
  linksObserver?.disconnect();
});
</script>

<template>
  <component
    :is="menu ? 'ul' : 'nav'"
    ref="nav"
    class="app-nav-rail"
    :class="{ 'app-nav-rail--horizontal': horizontal, 'app-nav-rail--elastic': elasticHover }"
    :aria-label="label"
    @pointerover="onPointerOver"
    @pointermove="trackPointer"
    @pointerleave="resetPointer"
    @pointerdown.left="onPointerDown"
    @pointerup="onPointerUp"
    @pointercancel="resetPointer"
    @focusin="onFocus"
    @focusout="focused = null"
  >
    <component
      :is="menu ? 'li' : 'span'"
      class="app-nav-rail__marker"
      :class="{
        'app-nav-rail__marker--thin': markerSize === 's',
        'app-nav-rail__marker--preview': horizontal ? hovering || focused : pointerOnLink,
        'app-nav-rail__marker--pressed': pressed,
      }"
      :style="[marker, elasticHover && { '--nav-marker-speed': glideSpeed }]"
      :hidden="!marker"
      aria-hidden="true"
    />
    <slot />
  </component>
</template>

<style scoped>
@property --nav-marker-leading-y {
  syntax: '<length>';
  inherits: false;
  initial-value: 0px;
}

@property --nav-marker-trailing-y {
  syntax: '<length>';
  inherits: false;
  initial-value: 0px;
}

@property --nav-marker-size-factor {
  syntax: '<number>';
  inherits: false;
  initial-value: 1;
}

.app-nav-rail {
  position: relative;
}

.app-nav-rail__marker {
  --nav-marker-x: 0px;
  --nav-marker-y: 0px;
  --nav-marker-length: 0px;
  --nav-marker-bound: 100%;
  --nav-marker-scale: 1;
  position: absolute;
  z-index: 1;
  inset-block-start: 0;
  inset-inline-start: 0;
  inline-size: var(--nav-marker-thickness, var(--space-4));
  block-size: var(--nav-marker-length);
  border-radius: var(--radius-control-s);
  background: var(--accent);
  pointer-events: none;
  transform: translate3d(var(--nav-marker-x), var(--nav-marker-y), 0)
    scaleY(var(--nav-marker-scale));
  transition:
    var(--theme-transition),
    inline-size var(--motion-control-duration) var(--motion-segment-ease),
    block-size var(--motion-control-duration) var(--motion-segment-ease),
    transform var(--motion-control-duration) var(--motion-segment-ease);
}

.app-nav-rail--elastic .app-nav-rail__marker {
  /* The two ends converge on the same position, with a bounded stretch while they catch up. */
  --nav-marker-speed: 0;
  --nav-marker-glide-duration: calc(
    var(--motion-enter-duration) * (1.1 - var(--nav-marker-speed) * 0.25)
  );
  --nav-marker-trailing-duration: calc(
    var(--nav-marker-glide-duration) * (1.14 + var(--nav-marker-speed) * 0.24)
  );
  --nav-marker-leading-y: var(--nav-marker-y);
  --nav-marker-trailing-y: var(--nav-marker-y);
  --nav-marker-size-factor: var(--nav-marker-scale);
  --nav-marker-interactive-length: calc(var(--nav-marker-length) * var(--nav-marker-size-factor));
  --nav-marker-size-offset: calc(
    (var(--nav-marker-length) - var(--nav-marker-interactive-length)) / 2
  );
  --nav-marker-extension: calc(var(--nav-marker-length) * 0.24);
  --nav-marker-stretch: clamp(
    calc(-1 * var(--nav-marker-extension)),
    calc(var(--nav-marker-trailing-y) - var(--nav-marker-leading-y)),
    var(--nav-marker-extension)
  );
  --nav-marker-stretched-length: calc(
    var(--nav-marker-interactive-length) +
      max(var(--nav-marker-stretch), -1 * var(--nav-marker-stretch))
  );
  inset-block-start: clamp(
    0px,
    calc(
      var(--nav-marker-leading-y) + min(0px, var(--nav-marker-stretch)) +
        var(--nav-marker-size-offset)
    ),
    calc(var(--nav-marker-bound) - var(--nav-marker-stretched-length))
  );
  block-size: var(--nav-marker-stretched-length);
  transform: none;
  transition:
    var(--theme-transition),
    --nav-marker-leading-y var(--nav-marker-glide-duration) var(--motion-nav-ease),
    --nav-marker-trailing-y var(--nav-marker-trailing-duration) var(--motion-nav-ease),
    --nav-marker-size-factor var(--motion-fast-duration) var(--motion-nav-ease);
}

[role='menu'] > .app-nav-rail__marker {
  inset-inline-start: var(--space-4);
  background: var(--selected-accent);
}

.app-nav-rail__marker--thin {
  --nav-marker-thickness: var(--space-2);
}

[role='menu'] > .app-nav-rail__marker--thin {
  inset-inline-start: var(--space-2);
}

@media (forced-colors: active) {
  .app-nav-rail > .app-nav-rail__marker {
    background: Highlight;
    forced-color-adjust: none;
  }
}

.app-nav-rail--horizontal .app-nav-rail__marker {
  --nav-marker-thickness: var(--space-2);
  inset-inline-start: auto;
  left: 0;
  inline-size: var(--nav-marker-length);
  block-size: var(--nav-marker-thickness);
  transform: translate3d(
      var(--nav-marker-x),
      calc(var(--nav-marker-y) - var(--nav-marker-thickness)),
      0
    )
    scaleX(var(--nav-marker-scale));
}

.app-nav-rail--horizontal .app-nav-rail__marker--thin {
  --nav-marker-thickness: var(--control-stroke);
}

.app-nav-rail__marker--preview {
  --nav-marker-scale: 0.8;
}

.app-nav-rail__marker--pressed {
  --nav-marker-scale: 0.55;
}

.app-nav-rail--elastic .app-nav-rail__marker--preview {
  --nav-marker-scale: 1.1;
}

.app-nav-rail--elastic .app-nav-rail__marker--pressed {
  --nav-marker-scale: 0.72;
}
</style>
