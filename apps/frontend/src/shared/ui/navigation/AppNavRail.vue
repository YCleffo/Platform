<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';

const props = withDefaults(
  defineProps<{ label: string; activeKey?: string; orientation?: 'vertical' | 'horizontal' }>(),
  { orientation: 'vertical' },
);
const nav = ref<HTMLElement | null>(null);
const marker = shallowRef<Record<string, string>>();
const hovering = shallowRef<HTMLElement | null>(null);
const focused = shallowRef<HTMLElement | null>(null);
const pressed = ref(false);
let observer: ResizeObserver | undefined;
let linksObserver: MutationObserver | undefined;

function linkAt(target: EventTarget | null): HTMLElement | null {
  const link = target instanceof Element ? target.closest<HTMLElement>('a[href]') : null;
  return link && nav.value?.contains(link) ? link : null;
}

function position(): void {
  const root = nav.value;
  const active = root?.querySelector<HTMLElement>('[aria-current="page"]');
  const target = [hovering.value, focused.value, active].find(
    (item) => item && root?.contains(item),
  );
  if (!root || !target || root.querySelectorAll('a[href]:not([hidden])').length < 2) {
    marker.value = undefined;
    return;
  }
  const horizontal = props.orientation === 'horizontal';
  const length = horizontal ? target.offsetWidth : target.offsetHeight;
  const size = length * 0.64;
  const center = (length - size) / 2;
  marker.value = {
    '--nav-marker-x': `${horizontal ? target.offsetLeft + center : 0}px`,
    '--nav-marker-y': `${target.offsetTop + (horizontal ? target.offsetHeight : center)}px`,
    '--nav-marker-length': `${size}px`,
  };
}

function onPointerOver(event: PointerEvent): void {
  if (event.pointerType === 'touch') return;
  hovering.value = linkAt(event.target);
}

function onFocus(event: FocusEvent): void {
  const link = linkAt(event.target);
  focused.value = link?.matches(':focus-visible') ? link : null;
}

function resetPointer(): void {
  hovering.value = null;
  pressed.value = false;
}

watch([() => props.activeKey, () => props.orientation, hovering, focused], position, {
  flush: 'post',
});
onMounted(() => {
  position();
  if (!nav.value) return;
  if (typeof ResizeObserver !== 'undefined') {
    observer = new ResizeObserver(position);
    observer.observe(nav.value);
  }
  linksObserver = new MutationObserver(position);
  linksObserver.observe(nav.value, {
    subtree: true,
    childList: true,
    attributes: true,
    attributeFilter: ['href', 'aria-current', 'hidden'],
  });
});
onBeforeUnmount(() => {
  observer?.disconnect();
  linksObserver?.disconnect();
});
</script>

<template>
  <nav
    ref="nav"
    class="app-nav-rail"
    :class="{ 'app-nav-rail--horizontal': orientation === 'horizontal' }"
    :aria-label="label"
    @pointerover="onPointerOver"
    @pointerleave="resetPointer"
    @pointerdown.left="pressed = Boolean(linkAt($event.target))"
    @pointerup="pressed = false"
    @pointercancel="resetPointer"
    @focusin="onFocus"
    @focusout="focused = null"
  >
    <span
      class="app-nav-rail__marker"
      :class="{
        'app-nav-rail__marker--preview': hovering || focused,
        'app-nav-rail__marker--pressed': pressed,
      }"
      :style="marker"
      :hidden="!marker"
      aria-hidden="true"
    />
    <slot />
  </nav>
</template>

<style scoped>
.app-nav-rail {
  position: relative;
}

.app-nav-rail__marker {
  --nav-marker-x: 0px;
  --nav-marker-y: 0px;
  --nav-marker-length: 0px;
  --nav-marker-scale: 1;
  position: absolute;
  z-index: 1;
  inset-block-start: 0;
  inset-inline-start: 0;
  inline-size: var(--space-4);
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

.app-nav-rail--horizontal .app-nav-rail__marker {
  inset-inline-start: auto;
  left: 0;
  inline-size: var(--nav-marker-length);
  block-size: var(--space-2);
  transform: translate3d(var(--nav-marker-x), calc(var(--nav-marker-y) - var(--space-2)), 0)
    scaleX(var(--nav-marker-scale));
}

.app-nav-rail__marker--preview {
  --nav-marker-scale: 0.8;
}

.app-nav-rail__marker--pressed {
  --nav-marker-scale: 0.55;
}
</style>
