<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import type { MediaAsset } from '@/shared/api/mediaApi';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { formatDateTime } from '@/shared/formatting/date';
import { isPlayableMedia } from '@/shared/media/assetPlayback';
import AppFileIdentity from '@/shared/ui/media/AppFileIdentity.vue';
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
  <AppFileIdentity
    :name="asset.originalName"
    :file="localFile"
    :mime="asset.verifiedMime || asset.originalMime"
    :kind="asset.kind === 'image' || isPlayableMedia(asset.kind) ? asset.kind : undefined"
    :thumbnail-url="asset.thumbnailUrl || asset.previewUrl"
    :grid="grid"
    :disabled="!isReady(asset)"
    @preview="$emit('preview', asset)"
  >
    <small v-if="grid">
      {{ t(kindLabelKey(asset.kind)) }} · {{ formatFileSize(asset.sizeBytes, locale) }}
    </small>
    <small v-if="grid">{{ formatDateTime(asset.updatedAt ?? asset.createdAt, locale) }}</small>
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
  </AppFileIdentity>
</template>
