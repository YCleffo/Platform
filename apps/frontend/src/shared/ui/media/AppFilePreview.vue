<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { fileCapability } from '@/shared/media/fileViewer';
import { AppIcon } from '@/shared/ui/icons';
import type { MediaKind } from './types';

const props = defineProps<{
  name: string;
  file?: Blob | null;
  mime?: string;
  kind?: MediaKind;
  sizeBytes?: number;
  thumbnailUrl?: string | null;
  thumbnailOnly?: boolean;
}>();

const { locale } = useI18n();
const capability = computed(() =>
  fileCapability({ name: props.name, mime: props.mime || props.file?.type, kind: props.kind }),
);
const video = computed(() => capability.value === 'video' || capability.value === 'video_note');
const audio = computed(() => capability.value === 'audio' || capability.value === 'voice');
const icon = computed(() => {
  if (video.value) return 'video-camera';
  if (audio.value) return 'volume';
  if (capability.value === 'image') return 'image';
  return 'file-text';
});
const localUrl = ref('');
const loaded = ref(false);
const failed = ref(false);
const src = computed(() => props.thumbnailUrl || localUrl.value);
const videoFrame = computed(() => video.value && !props.thumbnailUrl);
const sizeText = computed(() => {
  const size = props.sizeBytes ?? props.file?.size;
  return size === undefined ? '' : formatFileSize(size, locale.value);
});

watch(
  [() => props.file, capability, () => props.thumbnailUrl],
  async ([file, kind, thumbnailUrl], _, onCleanup) => {
    let active = true;
    let url = '';
    onCleanup(() => {
      active = false;
      if (url) URL.revokeObjectURL(url);
    });
    loaded.value = false;
    failed.value = false;
    localUrl.value = '';
    if (!file || thumbnailUrl) return;
    try {
      let preview: Blob | null = null;
      if (kind === 'image' || kind === 'video' || kind === 'video_note') preview = file;
      else if (kind === 'audio' || kind === 'voice') {
        const { readAudioArtwork } = await import('@/shared/media/audioArtwork');
        if (!active) return;
        preview = await readAudioArtwork(file);
      }
      if (active && preview) {
        url = URL.createObjectURL(preview);
        localUrl.value = url;
      }
    } catch {
      if (active) failed.value = true;
    }
  },
  { immediate: true },
);

function seekVideo(event: Event): void {
  const element = event.target as HTMLVideoElement;
  if (Number.isFinite(element.duration) && element.duration > 0.1) {
    element.currentTime = Math.min(0.15, element.duration / 2);
  }
}
</script>

<template>
  <div
    class="app-file-preview"
    :class="{ 'app-file-preview--thumbnail': thumbnailOnly }"
  >
    <div
      class="app-file-preview__media"
      aria-hidden="true"
    >
      <AppIcon
        v-if="!loaded || failed"
        :name="icon"
        :size="thumbnailOnly ? 'var(--icon-m)' : 'var(--icon-xl)'"
      />
      <video
        v-if="src && !failed && videoFrame"
        :key="src"
        :src="src"
        :class="{ 'app-file-preview__asset--ready': loaded }"
        class="app-file-preview__asset"
        preload="metadata"
        muted
        playsinline
        @loadedmetadata="seekVideo"
        @loadeddata="loaded = true"
        @seeked="loaded = true"
        @error="failed = true"
      />
      <img
        v-else-if="src && !failed"
        :key="src"
        :src="src"
        :class="{ 'app-file-preview__asset--ready': loaded }"
        class="app-file-preview__asset"
        alt=""
        loading="lazy"
        decoding="async"
        @load="loaded = true"
        @error="failed = true"
      />
    </div>
    <div
      v-if="!thumbnailOnly"
      class="app-file-preview__caption"
    >
      <span
        class="app-file-preview__name"
        :title="name"
      >
        {{ name }}
      </span>
      <span
        v-if="sizeText"
        class="app-file-preview__size"
      >
        {{ sizeText }}
      </span>
    </div>
    <div
      v-if="$slots.actions"
      class="app-file-preview__actions"
    >
      <slot name="actions" />
    </div>
  </div>
</template>

<style scoped>
.app-file-preview {
  position: relative;
  display: grid;
  grid-template-rows: minmax(0, 1fr) auto;
  box-sizing: border-box;
  aspect-ratio: 1;
  inline-size: 100%;
  min-inline-size: 0;
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-control-m);
  background: var(--surface);
  transition: var(--theme-transition);
}

.app-file-preview--thumbnail {
  border: 0;
  grid-template-rows: minmax(0, 1fr);
}

.app-file-preview__media {
  display: grid;
  position: relative;
  place-items: center;
  min-block-size: 0;
  min-inline-size: 0;
  border-radius: inherit;
  overflow: hidden;
  background: var(--surface-2);
  color: var(--accent-text);
  transition: var(--theme-transition);
}

.app-file-preview__asset {
  position: absolute;
  inset: 0;
  inline-size: 100%;
  block-size: 100%;
  object-fit: contain;
  visibility: hidden;
}

.app-file-preview__asset--ready {
  visibility: visible;
}

.app-file-preview__caption {
  display: grid;
  gap: var(--space-2);
  min-inline-size: 0;
  padding: var(--space-6) var(--space-8);
}

.app-file-preview__name {
  min-inline-size: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  color: var(--text-1);
}

.app-file-preview__size {
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  color: var(--text-2);
}

.app-file-preview__actions {
  position: absolute;
  inset-block-start: var(--space-4);
  inset-inline-end: var(--space-4);
}
</style>
