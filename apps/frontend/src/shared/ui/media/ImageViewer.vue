<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { ChevronLeft, ChevronRight, RotateCw, ZoomIn, ZoomOut } from '@/shared/ui/icons';
import type { MenuItem } from '@/shared/ui/menus/types';
import { imagePreviewUrl } from '@/shared/media/imagePreview';
import { createFileSource, type ViewerFile } from '@/shared/media/fileViewer';
import type { MediaSource } from '@/shared/media/types';

const props = defineProps<{ items: ViewerFile[]; selectedId: string }>();
const emit = defineEmits<{ change: [id: string] }>();
const { t } = useI18n();
const index = computed(() => props.items.findIndex((file) => file.id === props.selectedId));
const urls = ref<Record<string, string>>({});
const status = ref<'loading' | 'ready' | 'error'>('loading');
const zoom = ref(1);
const rotation = ref(0);
const offset = ref({ x: 0, y: 0 });
const stage = ref<HTMLElement>();
const image = ref<HTMLImageElement>();
const retry = ref(0);
const pointers = new Map<number, { x: number; y: number }>();
let start = { x: 0, y: 0 };
let pinched = false;
let reload: (() => void) | undefined;

function reset() {
  zoom.value = 1;
  rotation.value = 0;
  offset.value = { x: 0, y: 0 };
}

function select(delta: number) {
  const count = props.items.length;
  if (count > 1) emit('change', props.items[(index.value + delta + count) % count]!.id);
}

let loadImage: ((file: ViewerFile, refresh?: boolean) => void) | undefined;
const thumbnails = new Map<Element, ViewerFile>();
let observer: IntersectionObserver | undefined;
const preload = ref(new Set<string>());

function observeThumbnail(element: unknown, file: ViewerFile) {
  if (!(element instanceof Element) || thumbnails.has(element)) return;
  thumbnails.set(element, file);
  observer?.observe(element);
}

watch(
  () => props.items,
  (_items, _old, cleanup) => {
    const controller = new AbortController();
    const { signal } = controller;
    const sources = new Map<string, ReturnType<typeof createFileSource>>();
    const pending = new Map<string, Promise<void>>();
    const errors = new Set<string>();
    const resolved = new Map<string, MediaSource>();
    urls.value = {};
    cleanup(() => {
      observer?.disconnect();
      thumbnails.clear();
      preload.value.clear();
      controller.abort();
    });

    loadImage = (file, refresh = false) => {
      if (pending.has(file.id)) return;
      const source =
        sources.get(file.id) ??
        createFileSource(
          file.previewSource ? { ...file, resolveSource: file.previewSource } : file,
          signal,
        );
      sources.set(file.id, source);
      const update = () => {
        if (file.id !== props.selectedId) return;
        if (errors.has(file.id)) status.value = 'error';
        else if (image.value?.complete && image.value.naturalWidth > 0) status.value = 'ready';
        reload =
          !refresh && file.resolveSource
            ? () => {
                reload = undefined;
                loadImage?.(file, true);
              }
            : undefined;
      };
      if (!refresh && urls.value[file.id]) {
        update();
        return;
      }
      const lastUrl = urls.value[file.id];
      pending.set(
        file.id,
        source
          .resolve(refresh ? resolved.get(file.id) : undefined)
          .then(async (value) => {
            const url = await imagePreviewUrl(file, value, source, signal);
            if (signal.aborted) return;
            resolved.set(file.id, value);
            if (refresh && url === lastUrl) errors.add(file.id);
            else errors.delete(file.id);
            urls.value[file.id] = url;
          })
          .catch(() => {
            if (!signal.aborted) errors.add(file.id);
          })
          .finally(() => {
            pending.delete(file.id);
            if (!signal.aborted) update();
          }),
      );
    };
    if (typeof IntersectionObserver !== 'undefined') {
      observer = new IntersectionObserver((entries) => {
        for (const entry of entries) {
          const file = thumbnails.get(entry.target);
          if (!entry.isIntersecting || !file) continue;
          observer?.unobserve(entry.target);
          loadImage?.(file);
        }
      });
      for (const element of thumbnails.keys()) observer.observe(element);
    }
  },
  { immediate: true },
);

watch(
  () => [props.items, props.selectedId, retry.value] as const,
  (_value, previous) => {
    const active = props.items[index.value];
    reload = undefined;
    reset();
    status.value = 'loading';
    if (!active) {
      status.value = 'error';
      return;
    }
    loadImage?.(active, !!previous && previous[2] !== retry.value);
    preload.value.clear();
    const count = props.items.length;
    for (const i of new Set([(index.value + 1) % count, (index.value + count - 1) % count])) {
      const file = props.items[i];
      if (file && file !== active) {
        preload.value.add(file.id);
        loadImage?.(file);
      }
    }
  },
  { immediate: true },
);

function imageError() {
  if (reload) reload();
  else status.value = 'error';
}

function pan(dx: number, dy: number) {
  const rotated = rotation.value % 180 !== 0;
  const width = (rotated ? image.value?.clientHeight : image.value?.clientWidth) ?? 0;
  const height = (rotated ? image.value?.clientWidth : image.value?.clientHeight) ?? 0;
  const boundX = Math.max(0, (width * zoom.value - (stage.value?.clientWidth ?? 0)) / 2);
  const boundY = Math.max(0, (height * zoom.value - (stage.value?.clientHeight ?? 0)) / 2);
  offset.value = {
    x: Math.max(-boundX, Math.min(boundX, offset.value.x + dx)),
    y: Math.max(-boundY, Math.min(boundY, offset.value.y + dy)),
  };
}

function scale(value: number, anchor?: { x: number; y: number }) {
  const next = Math.max(1, Math.min(5, value));
  const box = stage.value?.getBoundingClientRect();
  const previous = zoom.value;
  zoom.value = next;
  if (box && anchor) {
    const x = anchor.x - box.left - box.width / 2;
    const y = anchor.y - box.top - box.height / 2;
    pan((x - offset.value.x) * (1 - next / previous), (y - offset.value.y) * (1 - next / previous));
  } else pan(0, 0);
}

function pointerDown(event: PointerEvent) {
  if (event.button !== 0) return;
  const point = { x: event.clientX, y: event.clientY };
  if (!pointers.size) {
    start = point;
    pinched = false;
  }
  pointers.set(event.pointerId, point);
  (event.currentTarget as HTMLElement).setPointerCapture(event.pointerId);
  if (pointers.size > 1) pinched = true;
}

function pointerMove(event: PointerEvent) {
  const before = pointers.get(event.pointerId);
  if (!before) return;
  const point = { x: event.clientX, y: event.clientY };
  const other = [...pointers.entries()].find(([id]) => id !== event.pointerId)?.[1];
  pointers.set(event.pointerId, point);
  if (other) {
    const distance = Math.hypot(before.x - other.x, before.y - other.y);
    if (distance > 0)
      scale((zoom.value * Math.hypot(point.x - other.x, point.y - other.y)) / distance, {
        x: (point.x + other.x) / 2,
        y: (point.y + other.y) / 2,
      });
    pan((point.x - before.x) / 2, (point.y - before.y) / 2);
  } else if (zoom.value > 1) pan(point.x - before.x, point.y - before.y);
}

function pointerEnd(event: PointerEvent) {
  if (
    !pointers.delete(event.pointerId) ||
    event.type !== 'pointerup' ||
    pinched ||
    zoom.value > 1 ||
    event.pointerType !== 'touch'
  )
    return;
  const dx = event.clientX - start.x;
  if (Math.abs(dx) > 48 && Math.abs(dx) > Math.abs(event.clientY - start.y))
    select(dx < 0 ? 1 : -1);
}

function keydown(event: KeyboardEvent) {
  if (event.altKey || event.ctrlKey || event.metaKey) return;
  const actions: Record<string, () => void> = {
    ArrowLeft: () => (zoom.value > 1 ? pan(48, 0) : select(-1)),
    ArrowRight: () => (zoom.value > 1 ? pan(-48, 0) : select(1)),
    ArrowUp: () => pan(0, 48),
    ArrowDown: () => pan(0, -48),
    '+': () => scale(zoom.value + 0.25),
    '=': () => scale(zoom.value + 0.25),
    '-': () => scale(zoom.value - 0.25),
    '0': reset,
    r: rotate,
  };
  if (!actions[event.key]) return;
  event.preventDefault();
  actions[event.key]!();
}

function rotate() {
  rotation.value = (rotation.value + 90) % 360;
  pan(0, 0);
}

const actions = computed<MenuItem[]>(() => {
  const entries: MenuItem[] = [];
  if (status.value === 'error') {
    entries.push({ id: 'image:retry', label: t('media.retryPreview'), icon: RotateCw });
  } else if (status.value === 'ready') {
    entries.push(
      {
        id: 'image:scale',
        label: t('media.scale', { percent: Math.round(zoom.value * 100) }),
        icon: ZoomIn,
        children: [
          {
            id: 'image:zoom-in',
            label: t('media.zoomIn'),
            icon: ZoomIn,
            disabled: zoom.value >= 5,
          },
          {
            id: 'image:zoom-out',
            label: t('media.zoomOut'),
            icon: ZoomOut,
            disabled: zoom.value <= 1,
          },
          {
            id: 'image:reset',
            label: t('media.resetZoom'),
            icon: RotateCw,
            disabled: zoom.value === 1 && rotation.value === 0,
          },
        ],
      },
      { id: 'image:rotate', label: t('media.rotate'), icon: RotateCw },
    );
  }
  if (props.items.length > 1) {
    entries.push(
      { id: 'image:previous', label: t('media.previous'), icon: ChevronLeft },
      { id: 'image:next', label: t('media.next'), icon: ChevronRight },
    );
  }
  return entries;
});

function action(id: string): void {
  if (id === 'image:zoom-in') scale(zoom.value + 0.25);
  else if (id === 'image:zoom-out') scale(zoom.value - 0.25);
  else if (id === 'image:reset') reset();
  else if (id === 'image:rotate') rotate();
  else if (id === 'image:retry') retry.value++;
  else if (id === 'image:previous') select(-1);
  else if (id === 'image:next') select(1);
}

defineExpose({ actions, action });
</script>

<template>
  <div
    class="app-image-viewer"
    @keydown="keydown"
  >
    <div class="app-image-viewer__status">
      <span aria-live="polite">{{ index + 1 }} / {{ items.length }}</span>
      <output>{{ Math.round(zoom * 100) }}%</output>
    </div>
    <div
      ref="stage"
      class="app-image-viewer__stage"
      tabindex="0"
      :aria-label="t('media.image')"
      @pointerdown="pointerDown"
      @pointermove="pointerMove"
      @pointerup="pointerEnd"
      @pointercancel="pointerEnd"
      @lostpointercapture="pointerEnd"
      @wheel.prevent="
        scale(zoom * Math.exp(-$event.deltaY * 0.002), { x: $event.clientX, y: $event.clientY })
      "
    >
      <p
        v-if="status === 'loading'"
        role="status"
      >
        {{ t('media.loading') }}
      </p>
      <p
        v-else-if="status === 'error'"
        role="alert"
      >
        {{ t('media.unavailable') }}
      </p>
      <Transition name="gallery">
        <img
          v-if="urls[selectedId] && status !== 'error'"
          :key="urls[selectedId]"
          ref="image"
          :src="urls[selectedId]"
          :alt="items[index]?.name || ''"
          :class="{ 'is-loading': status === 'loading' }"
          decoding="async"
          draggable="false"
          referrerpolicy="no-referrer"
          :style="{
            transform:
              'translate(' +
              offset.x +
              'px, ' +
              offset.y +
              'px) rotate(' +
              rotation +
              'deg) scale(' +
              zoom +
              ')',
          }"
          @load="status = 'ready'"
          @error="imageError"
        />
      </Transition>
    </div>
    <div
      v-if="items.length > 1"
      class="app-image-viewer__thumbs"
    >
      <button
        v-for="file in items"
        :key="file.id"
        :ref="(element) => observeThumbnail(element, file)"
        type="button"
        :aria-label="file.name"
        :aria-current="file.id === selectedId ? 'true' : undefined"
        @click="emit('change', file.id)"
      >
        <img
          v-if="urls[file.id]"
          :src="urls[file.id]"
          alt=""
          :loading="preload.has(file.id) ? 'eager' : 'lazy'"
          referrerpolicy="no-referrer"
        />
        <span>{{ file.name }}</span>
      </button>
    </div>
  </div>
</template>

<style scoped>
.app-image-viewer {
  display: grid;
  gap: var(--space-8);
}
.app-image-viewer__status {
  display: flex;
  justify-content: space-between;
  gap: var(--space-8);
  color: var(--text-2);
  font-variant-numeric: tabular-nums;
}
.app-image-viewer__stage {
  position: relative;
  display: grid;
  place-items: center;
  overflow: hidden;
  height: clamp(180px, 60dvh, 960px);
  background: var(--surface-2);
  border-radius: var(--radius-card-m);
  touch-action: none;
}
.app-image-viewer__stage img {
  position: absolute;
  max-width: 100%;
  max-height: 100%;
  user-select: none;
}
.app-image-viewer__stage .is-loading {
  visibility: hidden;
}
.app-image-viewer__thumbs {
  display: flex;
  gap: var(--space-8);
  overflow-x: auto;
}
.app-image-viewer__thumbs button {
  display: grid;
  gap: var(--space-4);
  place-items: center;
  min-width: 80px;
  max-width: 128px;
  min-height: 48px;
  color: var(--text-1);
  background: var(--surface-2);
  border: 1px solid var(--border);
  border-radius: var(--radius-card-s);
}
.app-image-viewer__thumbs button[aria-current] {
  border-color: var(--accent);
}
.app-image-viewer__thumbs img {
  width: 64px;
  height: 40px;
  object-fit: cover;
}
.app-image-viewer__thumbs span {
  max-width: 100%;
  overflow-wrap: anywhere;
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
}
.gallery-enter-active,
.gallery-leave-active {
  transition:
    var(--theme-transition),
    opacity var(--motion-enter-duration) var(--motion-ease);
}
.gallery-enter-from,
.gallery-leave-to {
  opacity: 0;
}
@media (prefers-reduced-motion: reduce) {
  .gallery-enter-active,
  .gallery-leave-active {
    transition: none;
  }
}
</style>
