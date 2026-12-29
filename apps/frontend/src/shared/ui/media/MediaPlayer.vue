<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import {
  createFileSource,
  fileCapability,
  useFileViewer,
  type ViewerFile,
} from '@/shared/media/fileViewer';
import { imagePreviewUrl } from '@/shared/media/imagePreview';
import type { MediaAsset, MediaKind } from './types';
import AudioPlayer from './AudioPlayer.vue';
import VoiceMessagePlayer from './VoiceMessagePlayer.vue';
import VideoPlayer from './VideoPlayer.vue';
import VideoNotePlayer from './VideoNotePlayer.vue';
import FileAttachment from './FileAttachment.vue';

const props = defineProps<{
  asset?: MediaAsset | null;
  src?: string;
  kind?: MediaKind;
  name?: string;
  sizeBytes?: number;
  mime?: string;
  file?: ViewerFile;
  collection?: ViewerFile[];
  /** The surrounding context menu owns download. Keep preview and playback inline. */
  compactActions?: boolean;
  expandable?: boolean;
  presentation?: 'inline' | 'viewer' | 'carousel';
}>();
const emit = defineEmits<{ start: [] }>();

const viewer = useFileViewer();
const { t } = useI18n();
const root = ref<HTMLElement>();
const thumbnail = ref('');
const descriptor = computed<ViewerFile>(
  () =>
    props.file ?? {
      id: props.asset?.id ?? props.src ?? 'media',
      src: props.src || props.asset?.playbackUrl,
      kind: props.kind || props.asset?.kind,
      mime: props.mime || props.asset?.verifiedMime || props.asset?.originalMime,
      name: props.name || props.asset?.originalName || t('media.preview'),
      sizeBytes: props.sizeBytes ?? props.asset?.sizeBytes,
      durationHint: props.asset?.durationSeconds ?? undefined,
      downloadable: !props.expandable,
    },
);
const resolvedKind = computed(() => fileCapability(descriptor.value));
const resolvedSrc = computed(() => descriptor.value.src || '');
const resolvedName = computed(() => descriptor.value.name);
function openPreview() {
  viewer.open(descriptor.value, props.collection);
}

function start(): void {
  descriptor.value.onStart?.();
  emit('start');
}

watch([root, descriptor], ([element, file], _old, cleanup) => {
  thumbnail.value = '';
  if (!element || fileCapability(file) !== 'image') return;
  const controller = new AbortController();
  const load = () => {
    const source = createFileSource(
      file.previewSource ? { ...file, resolveSource: file.previewSource } : file,
      controller.signal,
    );
    void source
      .resolve()
      .then((resolved) => imagePreviewUrl(file, resolved, source, controller.signal))
      .then((url) => {
        if (!controller.signal.aborted) thumbnail.value = url;
      })
      .catch(() => undefined);
  };
  if (typeof IntersectionObserver !== 'undefined') {
    const observer = new IntersectionObserver(([intersection]) => {
      if (!intersection?.isIntersecting) return;
      observer.disconnect();
      load();
    });
    observer.observe(element);
    cleanup(() => {
      observer.disconnect();
      controller.abort();
    });
  } else {
    load();
    cleanup(() => controller.abort());
  }
});
</script>

<template>
  <div
    ref="root"
    class="app-media-player"
    :class="{
      'app-media-player--viewer': presentation === 'viewer',
      'app-media-player--carousel': presentation === 'carousel',
    }"
  >
    <VoiceMessagePlayer
      v-if="resolvedKind === 'voice'"
      :asset="asset"
      :src="resolvedSrc"
      :track-key="descriptor.trackKey"
      :resolve-source="descriptor.resolveSource"
      :resolve-waveform="descriptor.resolveWaveform"
      :duration-hint="descriptor.durationHint"
      :title="resolvedName"
      @start="start"
    />

    <AudioPlayer
      v-else-if="resolvedKind === 'audio'"
      :asset="asset"
      :src="resolvedSrc"
      :track-key="descriptor.trackKey"
      :resolve-source="descriptor.resolveSource"
      :resolve-waveform="descriptor.resolveWaveform"
      :duration-hint="descriptor.durationHint"
      :title="resolvedName"
      :waveform-on-mount="presentation === 'viewer'"
      :show-download="
        !compactActions && presentation !== 'viewer' && descriptor.downloadable !== false
      "
      :download-file="descriptor.download"
      @start="start"
    />

    <VideoNotePlayer
      v-else-if="resolvedKind === 'video_note'"
      :asset="asset"
      :src="resolvedSrc"
      :track-key="descriptor.trackKey"
      :resolve-source="descriptor.resolveSource"
      :duration-hint="descriptor.durationHint"
      :title="resolvedName"
      :show-fullscreen="presentation !== 'carousel'"
      @start="start"
    />

    <button
      v-else-if="resolvedKind === 'image'"
      type="button"
      class="app-media-player__image-wrapper"
      :data-context-long-press="compactActions ? '' : undefined"
      :aria-label="t('media.preview') + ' ' + resolvedName"
      @click="openPreview"
    >
      <img
        v-if="thumbnail"
        :src="thumbnail"
        :alt="resolvedName"
        loading="lazy"
        referrerpolicy="no-referrer"
        class="app-media-player__image"
        @error="thumbnail = ''"
      />
      <span v-else>{{ resolvedName }}</span>
    </button>

    <div
      v-else-if="resolvedKind === 'video'"
      class="app-media-player__video-wrapper"
    >
      <VideoPlayer
        :asset="asset"
        :src="resolvedSrc"
        :track-key="descriptor.trackKey"
        :resolve-source="descriptor.resolveSource"
        :duration-hint="descriptor.durationHint"
        :title="resolvedName"
        :contained="presentation === 'carousel'"
        :show-fullscreen="presentation !== 'carousel'"
        @start="start"
      />
    </div>

    <FileAttachment
      v-else
      :asset="asset"
      :url="resolvedSrc"
      :name="resolvedName"
      :size-bytes="sizeBytes"
      :mime="mime"
      :file="descriptor"
      :collection="collection"
      :compact-actions="compactActions ? 'external' : false"
    />
    <AppButton
      icon="eye"
      :label="t('media.preview')"
      v-if="expandable && (resolvedKind === 'audio' || resolvedKind === 'video')"
      @click="openPreview"
    />
  </div>
</template>

<style scoped>
.app-media-player {
  display: inline-block;
  max-width: 100%;
}

.app-media-player--viewer {
  display: block;
}

.app-media-player--carousel {
  display: grid;
  justify-items: center;
  inline-size: 100%;
  block-size: 100%;
  min-block-size: 0;
  min-inline-size: 0;
}

.app-media-player--carousel .app-media-player__video-wrapper {
  inline-size: 100%;
  block-size: 100%;
  min-block-size: 0;
}

.app-media-player__image-wrapper {
  max-width: min(320px, 100%);
  max-height: 240px;
  border-radius: var(--radius-card-m);
  overflow: hidden;
  background: var(--card);
  border: var(--control-stroke) solid var(--border);
  cursor: pointer;
  color: var(--text-1);
}

.app-media-player__image {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.app-media-player__video-wrapper {
  max-width: min(420px, 100%);
}

.app-media-player--viewer .app-media-player__video-wrapper {
  max-width: 100%;
}
</style>
