<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import type { MediaAsset } from '@/shared/api/mediaApi';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { formatDateTime } from '@/shared/formatting/date';
import { isPlayableMedia } from '@/shared/media/assetPlayback';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import AppFilePreview from '@/shared/ui/media/AppFilePreview.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import {
  getAssetFolder,
  isReady,
  isPreviewProcessing,
  didPreviewFail,
  kindLabelKey,
} from './driveModel';

defineProps<{
  asset: MediaAsset;
  localFile?: File;
  currentFolder: string;
  grid?: boolean;
}>();
defineEmits<{ preview: [asset: MediaAsset] }>();
const { t, locale } = useI18n();
</script>

<template>
  <button
    type="button"
    class="drive-file-link"
    :class="{ 'drive-file-link--grid': grid }"
    v-tooltip="true"
    data-context-long-press
    :aria-label="`${t('media.preview')} ${asset.originalName}`"
    :disabled="!isReady(asset)"
    @click="$emit('preview', asset)"
  >
    <AppFilePreview
      :file="localFile"
      :name="asset.originalName"
      :mime="asset.verifiedMime || asset.originalMime"
      :kind="asset.kind === 'image' || isPlayableMedia(asset.kind) ? asset.kind : undefined"
      :thumbnail-url="asset.thumbnailUrl || asset.previewUrl"
      thumbnail-only
    />
    <span class="drive-file-link__details">
      <strong>{{ asset.originalName }}</strong>
      <small v-if="grid">
        {{ t(kindLabelKey(asset.kind)) }} · {{ formatFileSize(asset.sizeBytes, locale) }}
      </small>
      <small v-if="grid">{{ formatDateTime(asset.updatedAt ?? asset.createdAt) }}</small>
      <small v-if="getAssetFolder(asset) !== currentFolder">/{{ getAssetFolder(asset) }}</small>
      <AppBadge
        v-if="isPreviewProcessing(asset)"
        variant="info"
        size="s"
      >
        {{ t('drive.processing') }}
      </AppBadge>
      <AppBadge
        v-else-if="didPreviewFail(asset)"
        variant="warning"
        size="s"
      >
        {{ t('drive.processingFailed') }}
      </AppBadge>
    </span>
  </button>
</template>

<style scoped>
.drive-file-link {
  display: grid;
  grid-template-columns: var(--control-size-m) minmax(0, 1fr);
  align-items: center;
  gap: var(--space-8);
  padding: 0;
  min-width: 0;
  max-width: 100%;
  text-align: start;
  color: var(--text-1);
  border-radius: var(--radius-control-s);
}

.drive-file-link:not(:disabled):hover strong,
.drive-file-link:focus-visible strong {
  text-decoration: underline;
}

.drive-file-link--grid {
  grid-template-columns: minmax(0, 1fr);
  inline-size: 100%;
}

.drive-file-link__details {
  display: grid;
  min-width: 0;
  justify-items: start;
  gap: var(--space-2);
  white-space: normal;
  overflow-wrap: anywhere;
}

.drive-file-link__details strong {
  max-inline-size: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.drive-file-link__details small {
  color: var(--text-2);
}
</style>
