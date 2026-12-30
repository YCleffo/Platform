<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useAppearance } from '@/app/appearance';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { AppIcon } from '@/shared/ui/icons';
import { drawScene, sceneColors, type SceneState } from './orbit';

const props = defineProps<{ layer: number }>();
const canvas = ref<HTMLCanvasElement>();
const supported = ref(true);
const paused = ref(false);
const { appearance, reducedMotion, transparencyRestricted } = useAppearance();
const target = { x: 0, y: 0 };
const scene: SceneState = { time: 0, pointer: { ...target }, layer: props.layer };
let ctx: CanvasRenderingContext2D | null = null;
let colors: ReturnType<typeof sceneColors>;
let resize: ResizeObserver | undefined;
let visibility: IntersectionObserver | undefined;
let palette: MutationObserver | undefined;
let visible = false;
let frame: number | undefined;
let previous: number | undefined;

function track(event: PointerEvent) {
  if (!canvas.value || event.pointerType === 'touch' || paused.value || reducedMotion.value) return;
  const box = canvas.value.getBoundingClientRect();
  target.x = (2 * (event.clientX - box.left)) / box.width - 1;
  target.y = (2 * (event.clientY - box.top)) / box.height - 1;
}
function reset() {
  target.x = target.y = 0;
}
function stop() {
  if (frame !== undefined) cancelAnimationFrame(frame);
  frame = previous = undefined;
}
function paint() {
  if (!ctx) return;
  drawScene(ctx, scene, colors, appearance.reduceTransparency || transparencyRestricted.value);
}
function tick(now: number) {
  const dt = (Math.min(now - (previous ?? now), 50) / 1000) * appearance.animationSpeed;
  previous = now;
  const easing = 1 - Math.exp(-dt * 7);
  scene.time += dt;
  scene.pointer.x += (target.x - scene.pointer.x) * easing;
  scene.pointer.y += (target.y - scene.pointer.y) * easing;
  scene.layer += (props.layer - scene.layer) * easing;
  paint();
  frame = requestAnimationFrame(tick);
}
function updatePlayback() {
  stop();
  if (ctx && visible && !document.hidden && !paused.value && !reducedMotion.value) {
    frame = requestAnimationFrame(tick);
  }
}
function updatePalette() {
  if (!ctx) return;
  const next = sceneColors(ctx.canvas);
  if (Object.entries(next).every(([key, color]) => color === colors[key as keyof typeof colors]))
    return;
  colors = next;
  paint();
}
function fit() {
  if (!ctx) return;
  const ratio = Math.min(window.devicePixelRatio, 2);
  const element = ctx.canvas;
  const width = Math.round(element.clientWidth * ratio);
  const height = Math.round(element.clientHeight * ratio);
  if (!width || !height || (element.width === width && element.height === height)) return;
  // Setting either dimension clears the backing buffer, even when the value is unchanged.
  if (element.width !== width) element.width = width;
  if (element.height !== height) element.height = height;
  paint();
}

watch(paused, updatePlayback);
watch(reducedMotion, (reduced) => {
  if (reduced) {
    reset();
    scene.time = 0;
    scene.layer = props.layer;
    scene.pointer = { ...target };
    paint();
  }
  updatePlayback();
});
watch(
  () => props.layer,
  (layer) => {
    if (paused.value || reducedMotion.value) {
      scene.layer = layer;
      paint();
    }
  },
);
watch([transparencyRestricted, () => appearance.reduceTransparency], paint);
onMounted(() => {
  const element = canvas.value!;
  ctx = element.getContext('2d');
  if (!ctx) {
    supported.value = false;
    return;
  }
  // With view transitions the root palette changes after the theme preference.
  // Paint with the committed colors, including when playback is paused.
  colors = sceneColors(element);
  palette = new MutationObserver(updatePalette);
  palette.observe(document.documentElement, {
    attributes: true,
    attributeFilter: ['data-theme', 'style'],
  });
  resize = new ResizeObserver(fit);
  resize.observe(element);
  visibility = new IntersectionObserver(([entry]) => {
    visible = Boolean(entry?.isIntersecting);
    updatePlayback();
  });
  visibility.observe(element);
  document.addEventListener('visibilitychange', updatePlayback);
  element.addEventListener('contextrestored', paint);
  fit();
});
onBeforeUnmount(() => {
  stop();
  document.removeEventListener('visibilitychange', updatePlayback);
  ctx?.canvas.removeEventListener('contextrestored', paint);
  palette?.disconnect();
  visibility?.disconnect();
  resize?.disconnect();
  ctx = null;
});
</script>

<template>
  <div
    v-if="supported"
    class="platform-scene"
  >
    <canvas
      ref="canvas"
      aria-hidden="true"
      @pointermove="track"
      @pointerleave="reset"
    />
    <AppIconButton
      v-if="!reducedMotion"
      class="platform-scene__playback"
      :label="$t(paused ? 'platform.play' : 'platform.pause')"
      round
      @click="paused = !paused"
    >
      <AppIcon
        :name="paused ? 'play' : 'pause'"
        size="var(--icon-s)"
      />
    </AppIconButton>
  </div>
</template>

<style scoped>
.platform-scene {
  position: relative;
  inline-size: min(100%, 500px);
  justify-self: center;
  aspect-ratio: 600 / 460;
}
.platform-scene canvas {
  position: absolute;
  inset: 0;
  inline-size: 100%;
  block-size: 100%;
}
.platform-scene__playback {
  position: absolute;
  inset-block-end: 0;
  inset-inline-end: 0;
}
@media (min-width: 768px) {
  .platform-scene {
    inline-size: 100%;
  }
}
</style>
