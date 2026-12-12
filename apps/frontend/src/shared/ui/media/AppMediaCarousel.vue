<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatPercent } from '@/shared/formatting/number';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import {
  ChevronLeft,
  ChevronRight,
  ExitFullscreen,
  FlipHorizontal,
  Fullscreen,
  Pause,
  Play,
  RotateCw,
  ZoomIn,
  ZoomOut,
  AppIcon,
} from '@/shared/ui/icons';
import { fileCapability, isCarouselMedia, type ViewerFile } from '@/shared/media/fileViewer';
import { mediaController } from '@/shared/media/mediaController';
import MediaPlayer from './MediaPlayer.vue';
import { useCarouselImages } from './useCarouselImages';

const props = withDefaults(
  defineProps<{
    items: readonly ViewerFile[];
    label?: string;
    arrows?: boolean;
    swipe?: boolean;
    counter?: boolean;
    thumbnails?: boolean;
    zoom?: boolean;
    fullscreen?: boolean;
    hideControls?: boolean;
    loop?: boolean;
    slideshow?: boolean;
    hostFullscreen?: boolean;
  }>(),
  {
    arrows: true,
    swipe: true,
    counter: true,
    zoom: true,
    fullscreen: true,
    hideControls: true,
    slideshow: true,
  },
);
const selection = defineModel<string | undefined>();
const hostExpanded = defineModel<boolean>('expanded', { default: false });
const emit = defineEmits<{ change: [item: ViewerFile, index: number] }>();
const { t, locale } = useI18n();

const items = computed(() => props.items.filter(isCarouselMedia));
const index = computed(() =>
  Math.max(
    0,
    items.value.findIndex(({ id }) => id === selection.value),
  ),
);
const active = computed(() => items.value[index.value]);
const kind = computed(() => active.value && fileCapability(active.value));
const root = ref<HTMLElement>();
const stage = ref<HTMLElement>();
const fallbackTarget = ref<HTMLElement>();
const nativeFullscreen = ref(false);
const fallbackFullscreen = ref(false);
const expanded = computed(
  () => nativeFullscreen.value || fallbackFullscreen.value || hostExpanded.value,
);
const touchControls = ref(false);
const scale = ref(1);
const rotate = ref(0);
const mirrored = ref(false);
const offset = ref({ x: 0, y: 0 });
const drag = ref(0);
const cursor = ref(index.value);
const jumping = ref(false);
let requested: { id: string; step: number } | undefined;
const wrap = (i: number, count: number) => ((i % count) + count) % count;
const slides = computed(() => {
  const count = items.value.length;
  return (count > 1 ? [-1, 0, 1] : [0]).flatMap((step) => {
    const i = index.value + step;
    const file = items.value[props.loop ? wrap(i, count) : i];
    return file ? [{ slot: cursor.value + step, file, current: step === 0 }] : [];
  });
});
const imageFiles = computed(() => {
  const count = items.value.length;
  if (!count) return [];
  return [
    ...new Set(
      [index.value, index.value - 1, index.value + 1].map((i) =>
        props.loop ? (i + count) % count : i,
      ),
    ),
  ].flatMap((i) => {
    const file = items.value[i];
    return file && fileCapability(file) === 'image' ? [file] : [];
  });
});
const { previews, retry, imageError, dispose } = useCarouselImages(imageFiles);
const preview = computed(() => active.value && previews.value.get(active.value.id));
const readyUrls = ref(new Set<string>());
const imageReady = computed(() => !!preview.value?.url && readyUrls.value.has(preview.value.url));
const zoomable = computed(() => props.zoom && kind.value === 'image' && imageReady.value);
const hasImages = computed(() => items.value.some((file) => fileCapability(file) === 'image'));
const atStart = computed(() => index.value === 0 && !props.loop);
const atEnd = computed(() => index.value === items.value.length - 1 && !props.loop);
const canPlaySlideshow = computed(() => props.slideshow && items.value.length > 1);
const playingSlideshow = ref(false);
const slideIntervalMs = 5_000;

function choose(next: number, step = Math.sign(next - index.value)): void {
  const item = items.value[next];
  if (!item || index.value === next) return;
  requested = { id: item.id, step };
  selection.value = item.id;
  emit('change', item, next);
}

function advance(step: number): void {
  const count = items.value.length;
  if (count < 2) return;
  const next = index.value + step;
  choose(props.loop ? (next + count) % count : next, step);
}

function pauseSlideshow(): void {
  playingSlideshow.value = false;
}

function manualAdvance(step: number): void {
  pauseSlideshow();
  advance(step);
}

function manualChoose(next: number): void {
  pauseSlideshow();
  choose(next);
}

function toggleSlideshow(): void {
  if (playingSlideshow.value) {
    pauseSlideshow();
    return;
  }
  if (!canPlaySlideshow.value || kind.value !== 'image') return;
  if (atEnd.value) choose(0);
  playingSlideshow.value = true;
}

watch([playingSlideshow, canPlaySlideshow, kind, index, atEnd], (_, _previous, cleanup) => {
  if (!playingSlideshow.value) return;
  if (!canPlaySlideshow.value || kind.value !== 'image' || atEnd.value) {
    pauseSlideshow();
    return;
  }
  const timer = window.setTimeout(() => advance(1), slideIntervalMs);
  cleanup(() => window.clearTimeout(timer));
});

function pauseWhenHidden(): void {
  if (document.hidden) pauseSlideshow();
}

function reset(): void {
  scale.value = 1;
  rotate.value = 0;
  mirrored.value = false;
  offset.value = { x: 0, y: 0 };
}

watch(
  [index, () => active.value?.id],
  ([next, id], [previous]) => {
    const delta = next - previous;
    const step = requested?.id === id ? (requested?.step ?? delta) : delta;
    requested = undefined;
    const neighbor =
      Math.abs(step) === 1 &&
      (props.loop ? wrap(previous + step, items.value.length) === next : previous + step === next);
    jumping.value = !neighbor;
    cursor.value = neighbor ? cursor.value + step : next;
    const inlineVideo = mediaController.inlineVideoTarget.value;
    if (inlineVideo && stage.value?.contains(inlineVideo)) mediaController.pause();
    reset();
    clearPointers();
  },
  { flush: 'sync' },
);
watch(previews, (current) => {
  const urls = new Set([...current.values()].map(({ url }) => url));
  for (const url of readyUrls.value) if (!urls.has(url)) readyUrls.value.delete(url);
});

function markReady(event: Event): void {
  const url = (event.target as HTMLImageElement).getAttribute('src');
  if (url) readyUrls.value.add(url);
  pan();
}

type Point = { x: number; y: number };
function pan(dx = 0, dy = 0): void {
  const sideways = rotate.value % 180 !== 0;
  const image = stage.value?.querySelector<HTMLImageElement>(
    '.app-media-carousel__slide--current > img',
  );
  const width = (sideways ? image?.clientHeight : image?.clientWidth) ?? 0;
  const height = (sideways ? image?.clientWidth : image?.clientHeight) ?? 0;
  const maxX = Math.max(0, (width * scale.value - (stage.value?.clientWidth ?? 0)) / 2);
  const maxY = Math.max(0, (height * scale.value - (stage.value?.clientHeight ?? 0)) / 2);
  offset.value = {
    x: Math.max(-maxX, Math.min(maxX, offset.value.x + dx)),
    y: Math.max(-maxY, Math.min(maxY, offset.value.y + dy)),
  };
}

function zoomTo(value: number, anchor?: Point): void {
  if (!zoomable.value) return;
  pauseSlideshow();
  const previous = scale.value;
  const next = Math.max(1, Math.min(5, value));
  const box = stage.value?.getBoundingClientRect();
  scale.value = next;
  if (box && anchor) {
    pan(
      (anchor.x - box.left - box.width / 2 - offset.value.x) * (1 - next / previous),
      (anchor.y - box.top - box.height / 2 - offset.value.y) * (1 - next / previous),
    );
  } else pan();
}

function rotateImage(): void {
  pauseSlideshow();
  rotate.value = (rotate.value + 90) % 360;
  pan();
}

function mirrorImage(): void {
  pauseSlideshow();
  mirrored.value = !mirrored.value;
}

function resetImage(): void {
  pauseSlideshow();
  reset();
}

const pointers = new Map<number, Point>();
const dragging = ref(false);
let start: Point | undefined;
let startedAt = 0;
let gesture: 'waiting' | 'swipe' | 'pinch' | 'pan' = 'waiting';
let blockClickUntil = 0;
let lastTap: { point: Point; time: number } | undefined;
const pointOf = ({ clientX: x, clientY: y }: MouseEvent): Point => ({ x, y });
const distance = (a: Point, b: Point) => Math.hypot(a.x - b.x, a.y - b.y);
const midpoint = (a: Point, b: Point) => ({ x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 });
const control =
  'button, a[href], input, textarea, select, [role="slider"], [contenteditable="true"]';

function capture(id: number): void {
  try {
    stage.value?.setPointerCapture?.(id);
  } catch {
    /* The pointer has already ended. */
  }
}

function clearPointers(): void {
  const ids = [...pointers.keys()];
  pointers.clear();
  for (const id of ids) {
    if (stage.value?.hasPointerCapture?.(id)) stage.value.releasePointerCapture(id);
  }
  start = undefined;
  lastTap = undefined;
  gesture = 'waiting';
  dragging.value = false;
  drag.value = 0;
}

function pointerDown(event: PointerEvent): void {
  blockClickUntil = 0;
  if (event.button !== 0 || (!props.swipe && !zoomable.value) || !active.value) return;
  if (event.target instanceof Element && event.target.closest(control)) return;
  if (pointers.size >= (zoomable.value ? 2 : 1)) return;
  pauseSlideshow();
  const point = pointOf(event);
  if (!pointers.size) {
    start = point;
    startedAt = performance.now();
    gesture = zoomable.value && scale.value > 1 ? 'pan' : 'waiting';
  }
  pointers.set(event.pointerId, point);
  if (pointers.size === 2) {
    gesture = 'pinch';
    drag.value = 0;
    for (const id of pointers.keys()) capture(id);
  } else if (gesture === 'pan' || kind.value === 'image') capture(event.pointerId);
}

function pointerMove(event: PointerEvent): void {
  const before = pointers.get(event.pointerId);
  if (!before || !start) return;
  if (event.pointerType === 'mouse' && !(event.buttons & 1)) {
    clearPointers();
    return;
  }
  const point = pointOf(event);
  pointers.set(event.pointerId, point);
  if (gesture === 'pinch') {
    const other = [...pointers.entries()].find(([id]) => id !== event.pointerId)?.[1];
    if (other) {
      const gap = distance(before, other);
      if (gap > 0) zoomTo((scale.value * distance(point, other)) / gap, midpoint(before, other));
      pan((point.x - before.x) / 2, (point.y - before.y) / 2);
    } else if (scale.value > 1) pan(point.x - before.x, point.y - before.y);
  } else if (gesture === 'pan') {
    if (distance(start, point) > 5) dragging.value = true;
    pan(point.x - before.x, point.y - before.y);
  } else if (props.swipe && items.value.length > 1) {
    const dx = point.x - start.x;
    const dy = point.y - start.y;
    if (gesture === 'waiting' && Math.abs(dx) > 8 && Math.abs(dx) > Math.abs(dy) * 1.15) {
      gesture = 'swipe';
      dragging.value = true;
      capture(event.pointerId);
    }
    if (gesture === 'swipe') {
      const edge = dx > 0 ? atStart.value : atEnd.value;
      jumping.value = false;
      const width = stage.value?.clientWidth ?? 0;
      drag.value = Math.max(-width, Math.min(width, dx)) * (edge ? 0.24 : 1);
    }
  }
}

function pointerEnd(event: PointerEvent): void {
  if (!pointers.delete(event.pointerId)) return;
  if (event.type !== 'pointerup') {
    clearPointers();
    return;
  }
  if (pointers.size) return;
  const point = pointOf(event);
  const dx = point.x - (start?.x ?? point.x);
  const dy = point.y - (start?.y ?? point.y);
  const now = performance.now();
  const moved = gesture === 'swipe' || gesture === 'pinch' || dragging.value;
  if (gesture === 'swipe') {
    const width = stage.value?.clientWidth ?? 0;
    const flick = Math.abs(dx) >= 24 && Math.abs(dx) / Math.max(1, now - startedAt) > 0.55;
    if (
      Math.abs(dx) > Math.abs(dy) &&
      (flick || Math.abs(dx) >= Math.max(40, Math.min(100, width * 0.18)))
    )
      manualAdvance(dx < 0 ? 1 : -1);
  }
  if (moved) {
    blockClickUntil = now + 350;
    lastTap = undefined;
  } else if (event.pointerType === 'touch' && zoomable.value && Math.hypot(dx, dy) < 10) {
    if (lastTap && now - lastTap.time < 300 && distance(lastTap.point, point) < 24) {
      zoomTo(scale.value > 1 ? 1 : 2, point);
      lastTap = undefined;
    } else lastTap = { point, time: now };
  }
  start = undefined;
  gesture = 'waiting';
  dragging.value = false;
  drag.value = 0;
}

function guardClick(event: MouseEvent): void {
  if (event.detail === 0 || performance.now() > blockClickUntil) return;
  blockClickUntil = 0;
  event.preventDefault();
  event.stopPropagation();
}

function wheel(event: WheelEvent): void {
  if (!zoomable.value || (!event.ctrlKey && !event.altKey) || (event.metaKey && !event.ctrlKey))
    return;
  event.preventDefault();
  const delta = event.deltaY * (event.deltaMode === 1 ? 16 : event.deltaMode === 2 ? 120 : 1);
  zoomTo(scale.value * Math.exp(-delta * 0.002), pointOf(event));
}

function keydown(event: KeyboardEvent): void {
  if (event.target !== stage.value || event.altKey || event.ctrlKey || event.metaKey) return;
  const horizontal = scale.value > 1 ? (step: number) => pan(-48 * step, 0) : manualAdvance;
  const actions: Record<string, () => void> = {
    ArrowLeft: () => horizontal(-1),
    ArrowRight: () => horizontal(1),
    Home: () => manualChoose(0),
    End: () => manualChoose(items.value.length - 1),
  };
  if (zoomable.value)
    Object.assign(actions, {
      '+': () => zoomTo(scale.value + 0.25),
      '=': () => zoomTo(scale.value + 0.25),
      '-': () => zoomTo(scale.value - 0.25),
      '0': resetImage,
      r: rotateImage,
      ...(scale.value > 1 ? { ArrowUp: () => pan(0, 48), ArrowDown: () => pan(0, -48) } : {}),
    });
  if (!actions[event.key]) return;
  event.preventDefault();
  actions[event.key]!();
}

function syncFullscreen(): void {
  nativeFullscreen.value = !!root.value && document.fullscreenElement === root.value;
  pan();
}

async function toggleFullscreen(): Promise<void> {
  if (nativeFullscreen.value) {
    await document.exitFullscreen().catch(() => undefined);
    return;
  }
  if (fallbackFullscreen.value) {
    fallbackFullscreen.value = false;
    return;
  }
  if (hostExpanded.value) {
    hostExpanded.value = false;
    return;
  }
  if (document.fullscreenEnabled && root.value?.requestFullscreen && !document.fullscreenElement) {
    try {
      await root.value.requestFullscreen();
      return;
    } catch {
      /* Use the Platform dialog. */
    }
  }
  if (props.hostFullscreen) hostExpanded.value = true;
  else fallbackFullscreen.value = true;
}

onMounted(() => {
  document.addEventListener('fullscreenchange', syncFullscreen);
  document.addEventListener('visibilitychange', pauseWhenHidden);
  window.addEventListener('blur', clearPointers);
});
watch(stage, (element, _old, cleanup) => {
  if (!element || typeof ResizeObserver === 'undefined') return;
  const observer = new ResizeObserver(() => pan());
  observer.observe(element);
  cleanup(() => observer.disconnect());
});
onBeforeUnmount(() => {
  document.removeEventListener('fullscreenchange', syncFullscreen);
  document.removeEventListener('visibilitychange', pauseWhenHidden);
  window.removeEventListener('blur', clearPointers);
  clearPointers();
  dispose();
});
</script>

<template>
  <div class="app-media-carousel-host">
    <AppDialog
      v-if="!hostFullscreen"
      v-model="fallbackFullscreen"
      size="full"
      :title="label || t('media.carousel')"
    >
      <div ref="fallbackTarget" />
    </AppDialog>
    <Teleport
      :to="fallbackTarget || 'body'"
      :disabled="!fallbackFullscreen || !fallbackTarget"
    >
      <section
        ref="root"
        class="app-media-carousel"
        data-no-page-swipe
        :class="{
          'app-media-carousel--expanded': expanded,
          'app-media-carousel--hide-controls': hideControls && !touchControls,
        }"
        :aria-label="label || t('media.carousel')"
        @pointerdown="touchControls = $event.pointerType === 'touch'"
        @pointermove="touchControls = $event.pointerType === 'touch'"
        @wheel="wheel"
      >
        <template v-if="active">
          <div class="app-media-carousel__frame">
            <div
              ref="stage"
              class="app-media-carousel__stage"
              :class="{
                'app-media-carousel__stage--zoomed': zoomable && scale > 1,
                'app-media-carousel__stage--dragging': dragging,
                'app-media-carousel__stage--sideways': rotate % 180 !== 0,
                'app-media-carousel__stage--pinch': zoomable,
                'app-media-carousel__stage--static': !swipe && !zoomable,
              }"
              tabindex="0"
              role="group"
              :aria-label="
                t('media.carouselSlide', {
                  current: index + 1,
                  total: items.length,
                  name: active.name,
                })
              "
              @keydown="keydown"
              @pointerdown="pointerDown"
              @pointermove="pointerMove"
              @pointerup="pointerEnd"
              @pointercancel="pointerEnd"
              @lostpointercapture.self="pointerEnd"
              @pointerleave="
                (event) => {
                  if (pointers.has(event.pointerId) && !stage?.hasPointerCapture?.(event.pointerId))
                    clearPointers();
                }
              "
              @click.capture="guardClick"
              @dblclick="
                (event) => {
                  if (zoomable && !touchControls) zoomTo(scale > 1 ? 1 : 2, pointOf(event));
                }
              "
            >
              <div
                class="app-media-carousel__track"
                :class="{ 'app-media-carousel__track--direct': dragging || jumping }"
                :style="{ translate: `calc(${-cursor * 100}% + ${drag}px) 0` }"
              >
                <div
                  v-for="{ file, slot, current } in slides"
                  :key="`${slot}:${file.id}`"
                  class="app-media-carousel__slide"
                  :class="{ 'app-media-carousel__slide--current': current }"
                  :style="{ left: `${slot * 100}%` }"
                  :inert="!current"
                  :aria-hidden="!current || undefined"
                >
                  <template v-if="fileCapability(file) === 'image'">
                    <img
                      v-if="previews.get(file.id)?.url"
                      :src="previews.get(file.id)?.url"
                      :alt="current ? file.name : ''"
                      :style="
                        current
                          ? {
                              transform:
                                'translate(' +
                                offset.x +
                                'px, ' +
                                offset.y +
                                'px) scaleX(' +
                                (mirrored ? -1 : 1) +
                                ') rotate(' +
                                rotate +
                                'deg) scale(' +
                                scale +
                                ')',
                            }
                          : undefined
                      "
                      draggable="false"
                      referrerpolicy="no-referrer"
                      @load="markReady"
                      @error="imageError(file.id)"
                    />
                    <div
                      v-if="current && preview?.failed"
                      class="app-media-carousel__message"
                    >
                      <p role="alert">{{ t('media.unavailable') }}</p>
                      <AppButton
                        variant="secondary"
                        size="s"
                        @click="retry(file.id)"
                      >
                        {{ t('media.retryPreview') }}
                      </AppButton>
                    </div>
                    <p
                      v-else-if="current && !imageReady"
                      role="status"
                    >
                      {{ t('media.loading') }}
                    </p>
                  </template>
                  <MediaPlayer
                    v-else-if="current"
                    :file="file"
                    presentation="carousel"
                  />
                  <AppIcon
                    v-else
                    name="video-camera"
                    :size="28"
                  />
                </div>
              </div>
            </div>
            <div
              v-if="fullscreen || (counter && items.length > 1) || canPlaySlideshow"
              class="app-media-carousel__corner"
            >
              <output
                v-if="counter && items.length > 1"
                class="app-media-carousel__counter"
                :aria-live="playingSlideshow ? 'off' : 'polite'"
              >
                {{ index + 1 }} / {{ items.length }}
              </output>
              <AppIconButton
                v-if="canPlaySlideshow"
                class="app-media-carousel__control"
                variant="secondary"
                size="s"
                :label="t(playingSlideshow ? 'media.pauseSlideshow' : 'media.startSlideshow')"
                :disabled="kind !== 'image'"
                @click="toggleSlideshow"
              >
                <component
                  :is="playingSlideshow ? Pause : Play"
                  :size="18"
                />
              </AppIconButton>
              <AppIconButton
                v-if="fullscreen"
                class="app-media-carousel__control"
                variant="secondary"
                size="s"
                :label="t(expanded ? 'media.exitFullscreen' : 'media.fullscreen')"
                @click="toggleFullscreen"
              >
                <component
                  :is="expanded ? ExitFullscreen : Fullscreen"
                  :size="18"
                />
              </AppIconButton>
            </div>
            <template v-if="arrows && items.length > 1">
              <AppIconButton
                class="app-media-carousel__control app-media-carousel__arrow app-media-carousel__arrow--start"
                variant="secondary"
                size="s"
                :label="t('media.previous')"
                :disabled="atStart"
                @click="manualAdvance(-1)"
              >
                <ChevronLeft :size="18" />
              </AppIconButton>
              <AppIconButton
                class="app-media-carousel__control app-media-carousel__arrow app-media-carousel__arrow--end"
                variant="secondary"
                size="s"
                :label="t('media.next')"
                :disabled="atEnd"
                @click="manualAdvance(1)"
              >
                <ChevronRight :size="18" />
              </AppIconButton>
            </template>
          </div>
          <div
            v-if="zoom && hasImages"
            class="app-media-carousel__control app-media-carousel__zoom"
            :class="{ 'app-media-carousel__zoom--unavailable': !zoomable }"
            :inert="!zoomable"
          >
            <AppIconButton
              :label="t('media.zoomOut')"
              :disabled="scale <= 1"
              size="s"
              @click="zoomTo(scale - 0.25)"
            >
              <ZoomOut :size="18" />
            </AppIconButton>
            <AppButton
              variant="ghost"
              size="s"
              :label="t('media.resetZoom')"
              @click="resetImage"
            >
              {{ formatPercent(Math.round(scale * 100), locale) }}
            </AppButton>
            <AppIconButton
              :label="t('media.zoomIn')"
              :disabled="scale >= 5"
              size="s"
              @click="zoomTo(scale + 0.25)"
            >
              <ZoomIn :size="18" />
            </AppIconButton>
            <AppIconButton
              :label="t('media.mirrorImage')"
              :aria-pressed="mirrored"
              size="s"
              @click="mirrorImage"
            >
              <FlipHorizontal :size="18" />
            </AppIconButton>
            <AppIconButton
              :label="t('media.rotate')"
              size="s"
              @click="rotateImage"
            >
              <RotateCw :size="18" />
            </AppIconButton>
          </div>
          <div
            v-if="thumbnails && items.length > 1"
            class="app-media-carousel__thumbs app-scroll-surface--compact"
          >
            <AppButton
              v-for="(file, position) in items"
              :key="file.id"
              size="s"
              :variant="file.id === active.id ? 'soft' : 'secondary'"
              :label="file.name"
              :aria-current="file.id === active.id ? 'true' : undefined"
              @click="manualChoose(position)"
            >
              <img
                v-if="previews.get(file.id)?.url"
                :src="previews.get(file.id)?.url"
                alt=""
                loading="lazy"
                referrerpolicy="no-referrer"
              />
              <AppIcon
                v-else
                :name="fileCapability(file) === 'image' ? 'image' : 'video-camera'"
                :size="18"
              />
              <span>{{ position + 1 }}</span>
            </AppButton>
          </div>
        </template>
        <AppEmptyState
          v-else
          :title="t('media.carouselEmpty')"
        />
      </section>
    </Teleport>
  </div>
</template>

<style scoped>
.app-media-carousel-host,
.app-media-carousel {
  min-inline-size: 0;
}
.app-media-carousel {
  display: grid;
  gap: var(--gap-s);
}
.app-media-carousel:fullscreen {
  align-content: center;
  padding: var(--space-12);
  background: var(--bg);
}
.app-media-carousel__frame {
  position: relative;
}
.app-media-carousel__stage {
  position: relative;
  display: grid;
  container-type: size;
  overflow: clip;
  place-items: stretch;
  block-size: clamp(180px, 52dvh, 760px);
  background: var(--surface-2);
  border-radius: var(--radius-card-m);
  touch-action: pan-y pinch-zoom;
}
.app-media-carousel--expanded .app-media-carousel__stage {
  block-size: max(180px, calc(100dvh - var(--control-size-l) * 3 - var(--space-24)));
}
.app-media-carousel__stage--static {
  touch-action: auto;
}
.app-media-carousel__stage--pinch {
  touch-action: pan-y;
}
.app-media-carousel__stage--zoomed {
  touch-action: none;
  cursor: grab;
}
.app-media-carousel__stage--dragging {
  cursor: grabbing;
}
.app-media-carousel__track {
  position: absolute;
  inset: 0;
  transition:
    var(--theme-transition),
    translate var(--motion-control-duration) var(--motion-ease);
}
.app-media-carousel__track--direct {
  transition: none;
}
.app-media-carousel__slide {
  position: absolute;
  inset-block: 0;
  inline-size: 100%;
  display: grid;
  place-items: center;
  min-inline-size: 0;
  min-block-size: 0;
  padding-inline: var(--space-4);
}
.app-media-carousel__slide > img {
  position: absolute;
  inset: 50% auto auto 50%;
  translate: -50% -50%;
  max-inline-size: 100%;
  max-block-size: 100%;
  user-select: none;
}
.app-media-carousel__stage--sideways .app-media-carousel__slide--current > img {
  max-inline-size: 100cqh;
  max-block-size: 100cqw;
}
.app-media-carousel__zoom--unavailable {
  visibility: hidden;
}
.app-media-carousel__message {
  padding: var(--space-16);
  text-align: center;
}
.app-media-carousel__corner {
  position: absolute;
  inset: var(--space-8) var(--space-8) auto;
  display: flex;
  align-items: flex-start;
  justify-content: flex-end;
  gap: var(--gap-xs);
  pointer-events: none;
}
.app-media-carousel__corner > button {
  pointer-events: auto;
}
.app-media-carousel__counter {
  margin-inline-end: auto;
  padding: var(--space-4) var(--space-8);
  border-radius: var(--radius-control-m);
  background: var(--surface);
  color: var(--text-1);
  font-variant-numeric: tabular-nums;
}
.app-media-carousel__arrow {
  position: absolute;
  inset-block-start: 50%;
  translate: 0 -50%;
}
.app-media-carousel__arrow--start {
  inset-inline-start: var(--space-8);
}
.app-media-carousel__arrow--end {
  inset-inline-end: var(--space-8);
}
.app-media-carousel__zoom {
  justify-self: center;
  display: flex;
  justify-content: center;
  flex-wrap: wrap;
  gap: var(--gap-xs);
}
.app-media-carousel__thumbs {
  display: flex;
  align-items: center;
  gap: var(--gap-xs);
  overflow-x: auto;
}
.app-media-carousel__thumbs img {
  inline-size: var(--control-size-s);
  block-size: var(--space-24);
  object-fit: cover;
  border-radius: var(--radius-control-s);
}
.app-media-carousel__control {
  transition:
    var(--theme-transition),
    opacity var(--motion-control-duration) var(--motion-ease);
}
@media (hover: hover) and (pointer: fine) {
  .app-media-carousel--hide-controls:not(:hover, :has(:focus-visible))
    .app-media-carousel__control {
    opacity: 0;
    pointer-events: none;
  }
}
</style>
