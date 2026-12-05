<script setup lang="ts">
import { AppIcon } from '@/shared/ui/icons';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { computed, onScopeDispose, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { downloadViewerFile, useFileViewer, type ViewerFile } from '@/shared/media/fileViewer';
import { formatFileSize } from '@/shared/formatting/fileSize';
import type { MediaAsset } from './types';

const props = withDefaults(
  defineProps<{
    name?: string;
    sizeBytes?: number;
    mime?: string;
    url?: string;
    asset?: MediaAsset | null;
    previewable?: boolean;
    file?: ViewerFile;
    collection?: ViewerFile[];
  }>(),
  {
    name: undefined,
    sizeBytes: undefined,
    mime: undefined,
    url: undefined,
    asset: null,
    previewable: true,
  },
);

const emit = defineEmits<{
  (e: 'preview'): void;
}>();

const i18n = useI18n();
const t = i18n.t;
const viewer = useFileViewer();
const downloadError = ref(false);
const downloading = ref(false);
let request: AbortController | undefined;
onScopeDispose(() => request?.abort());

const displayName = computed(
  () => props.file?.name || props.name || props.asset?.originalName || 'file',
);

const resolvedMime = computed(
  () =>
    props.mime ||
    props.asset?.verifiedMime ||
    props.asset?.originalMime ||
    'application/octet-stream',
);

const displaySize = computed(() =>
  formatFileSize(
    props.file?.sizeBytes ?? props.sizeBytes ?? props.asset?.sizeBytes ?? 0,
    i18n.locale?.value,
  ),
);

const downloadUrl = computed(() => props.url || props.asset?.playbackUrl || '');

const isUnavailable = computed(
  () =>
    (!downloadUrl.value && !props.file?.resolveSource && !props.file?.src) ||
    props.asset?.status === 'EXPIRED' ||
    props.asset?.status === 'FAILED' ||
    props.asset?.status === 'CANCELLED' ||
    props.asset?.status === 'QUARANTINED',
);

function openPreview(): void {
  if (isUnavailable.value || !props.previewable) return;
  emit('preview');
  viewer.open(descriptor.value, props.collection);
}
const descriptor = computed<ViewerFile>(
  () =>
    props.file ?? {
      id: props.asset?.id ?? downloadUrl.value,
      src: downloadUrl.value,
      name: displayName.value,
      mime: resolvedMime.value,
      sizeBytes: props.sizeBytes ?? props.asset?.sizeBytes,
    },
);

async function download() {
  if (request) return;
  const controller = new AbortController();
  request = controller;
  downloading.value = true;
  downloadError.value = false;
  try {
    await downloadViewerFile(descriptor.value, controller.signal);
  } catch {
    if (!controller.signal.aborted) downloadError.value = true;
  } finally {
    request = undefined;
    downloading.value = false;
  }
}
</script>

<template>
  <div
    class="app-file-attachment"
    :class="{ 'app-file-attachment--unavailable': isUnavailable }"
  >
    <div class="app-file-attachment__icon-wrapper">
      <AppIcon
        name="file-text"
        :size="20"
      />
    </div>

    <div class="app-file-attachment__info">
      <span
        class="app-file-attachment__name"
        :title="displayName"
      >
        {{ displayName }}
      </span>
      <span class="app-file-attachment__size">
        {{ isUnavailable ? t('media.unavailable') : displaySize }}
      </span>
    </div>

    <div class="app-file-attachment__actions">
      <AppIconButton
        v-if="previewable && !isUnavailable"
        :label="`${t('media.preview')} ${displayName}`"
        size="s"
        @click="openPreview"
      >
        <AppIcon
          name="eye"
          :size="16"
        />
      </AppIconButton>

      <AppIconButton
        v-if="!isUnavailable"
        :label="`${t('media.download')} ${displayName}`"
        :disabled="downloading"
        size="s"
        @click="download"
      >
        <AppIcon
          name="download"
          :size="16"
        />
      </AppIconButton>
    </div>

    <span
      v-if="downloadError"
      role="alert"
    >
      {{ t('media.unavailable') }}
    </span>
  </div>
</template>

<style scoped>
.app-file-attachment {
  display: flex;
  align-items: center;
  gap: var(--space-12);
  background-color: var(--card);
  border: 1px solid var(--border);
  border-radius: var(--radius-card-m, 12px);
  padding: var(--space-10) var(--space-12);
  max-width: 380px;
  box-sizing: border-box;
  box-shadow: var(--shadow-soft);
}

.app-file-attachment--unavailable {
  opacity: 0.75;
}

.app-file-attachment__icon-wrapper {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 38px;
  height: 38px;
  border-radius: var(--radius-card-s, 8px);
  background: var(--surface-2);
  color: var(--accent);
  flex-shrink: 0;
}

.app-file-attachment__info {
  display: flex;
  flex-direction: column;
  min-width: 0;
  flex: 1;
}

.app-file-attachment__name {
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  color: var(--text-1);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.app-file-attachment__size {
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  color: var(--text-2);
  margin-top: var(--space-2);
}

.app-file-attachment__actions {
  display: flex;
  align-items: center;
  gap: var(--space-4);
}
</style>
