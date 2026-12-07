<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AudioPlayer from './AudioPlayer.vue';
import DocumentPreview from './DocumentPreview.vue';
import ImageViewer from './ImageViewer.vue';
import VideoPlayer from './VideoPlayer.vue';
import {
  closeFileViewer,
  downloadViewerFile,
  fileCapability,
  fileViewerSession,
} from '@/shared/media/fileViewer';

const { t, locale } = useI18n();
const index = ref(0);
const file = computed(() => fileViewerSession.value?.files[index.value]);
const images = computed(
  () => fileViewerSession.value?.files.filter((entry) => fileCapability(entry) === 'image') ?? [],
);
const kind = computed(() => (file.value ? fileCapability(file.value) : 'unsupported'));
const video = computed(() => kind.value === 'video' || kind.value === 'video_note');
const audio = computed(() => kind.value === 'audio' || kind.value === 'voice');
const full = ref(false);
const downloading = ref(false);
const downloadError = ref(false);
let request: AbortController | undefined;

watch(
  fileViewerSession,
  (session) => {
    index.value = session?.index ?? 0;
    full.value = false;
  },
  { immediate: true, flush: 'sync' },
);

watch(
  file,
  () => {
    request?.abort();
    request = undefined;
    downloading.value = false;
    downloadError.value = false;
  },
  { flush: 'sync' },
);

const formattedSize = computed(() => {
  const size = file.value?.sizeBytes;
  return size !== undefined
    ? new Intl.NumberFormat(locale.value, { style: 'unit', unit: 'byte' }).format(size)
    : '';
});
function select(id: string) {
  const next = fileViewerSession.value?.files.findIndex((entry) => entry.id === id) ?? -1;
  if (next >= 0) index.value = next;
}
async function download() {
  if (!file.value || request) return;
  const controller = new AbortController();
  request = controller;
  downloading.value = true;
  downloadError.value = false;
  try {
    await downloadViewerFile(file.value, controller.signal);
  } catch {
    if (!controller.signal.aborted) downloadError.value = true;
  } finally {
    if (request === controller) {
      request = undefined;
      downloading.value = false;
    }
  }
}
</script>

<template>
  <AppDialog
    :model-value="!!file"
    :title="file?.name ?? t('media.preview')"
    :size="full || kind === 'image' ? 'full' : 'l'"
    @update:model-value="
      (value) => {
        if (!value) closeFileViewer();
      }
    "
  >
    <template #toolbar>
      <template v-if="file">
        <label v-if="(fileViewerSession?.files.length ?? 0) > 1">
          {{ t('media.viewerFile') }}
          <select
            :value="file.id"
            @change="select(($event.target as HTMLSelectElement).value)"
          >
            <option
              v-for="entry in fileViewerSession?.files"
              :key="entry.id"
              :value="entry.id"
            >
              {{ entry.name }}
            </option>
          </select>
        </label>
        <span
          v-if="file.mime || formattedSize"
          class="file-metadata"
        >
          {{ [file.mime, formattedSize].filter(Boolean).join(' · ') }}
        </span>
        <AppButton
          v-if="kind !== 'image' && !video"
          @click="full = !full"
        >
          {{ t(full ? 'media.exitFullscreen' : 'media.fullscreen') }}
        </AppButton>
        <AppButton
          v-if="file.downloadable !== false && (file.src || file.resolveSource || file.download)"
          :disabled="downloading"
          @click="download"
        >
          {{ t(downloading ? 'media.loading' : 'media.download') }}
        </AppButton>
        <span
          v-if="downloadError"
          role="alert"
        >
          {{ t('media.unavailable') }}
        </span>
      </template>
    </template>
    <div
      v-if="file"
      class="app-media-preview-dialog"
    >
      <ImageViewer
        v-if="kind === 'image'"
        :items="images"
        :selected-id="file.id"
        @change="select"
      />
      <VideoPlayer
        v-else-if="video"
        :key="file.id"
        :src="file.src"
        :track-key="file.trackKey"
        :resolve-source="file.resolveSource"
        :title="file.name"
        @start="file.onStart?.()"
      />
      <AudioPlayer
        v-else-if="audio"
        :key="file.id"
        :src="file.src"
        :track-key="file.trackKey"
        :resolve-source="file.resolveSource"
        :resolve-waveform="file.resolveWaveform"
        waveform-on-mount
        :title="file.name"
        @start="file.onStart?.()"
      />
      <DocumentPreview
        v-else
        :key="file.id"
        :file="file"
      />
    </div>
  </AppDialog>
</template>

<style scoped>
.app-media-preview-dialog {
  min-height: 160px;
}
.file-metadata {
  color: var(--text-2);
  overflow-wrap: anywhere;
}
label {
  min-width: 0;
  display: flex;
  align-items: center;
  gap: var(--space-8);
}
select {
  min-width: 0;
  max-width: 100%;
  color: var(--text-1);
  background: var(--surface-2);
  border: 1px solid var(--border);
  padding: var(--space-8);
}
</style>
