<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import type { MediaAsset } from '@/shared/api/mediaApi';
import { formatDateTime } from '@/shared/formatting/date';
import { formatFileSize } from '@/shared/formatting/fileSize';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import { getAssetFolder } from './driveModel';

defineProps<{ asset: MediaAsset | null }>();
const open = defineModel<boolean>('open', { default: false });

const { locale } = useI18n();

function formatBytes(bytes: number): string {
  return formatFileSize(bytes, locale.value);
}
</script>

<template>
  <AppDialog
    v-model="open"
    :title="$t('drive.fileInfo')"
    size="m"
  >
    <dl
      v-if="asset"
      class="cloud-drive__info-list"
    >
      <div class="cloud-drive__info-row">
        <dt>{{ $t('drive.fileName') }}</dt>
        <dd>{{ asset.originalName }}</dd>
      </div>
      <div class="cloud-drive__info-row">
        <dt>{{ $t('drive.mimeType') }}</dt>
        <dd>{{ asset.verifiedMime || asset.originalMime }}</dd>
      </div>
      <div class="cloud-drive__info-row">
        <dt>{{ $t('drive.fileSize') }}</dt>
        <dd>{{ formatBytes(asset.sizeBytes) }}</dd>
      </div>
      <div class="cloud-drive__info-row">
        <dt>{{ $t('drive.folderPath') }}</dt>
        <dd>{{ getAssetFolder(asset) ? `/${getAssetFolder(asset)}` : '/' }}</dd>
      </div>
      <div class="cloud-drive__info-row">
        <dt>{{ $t('drive.status') }}</dt>
        <dd>{{ asset.status }}</dd>
      </div>
      <div
        v-if="asset.width && asset.height"
        class="cloud-drive__info-row"
      >
        <dt>{{ $t('drive.dimensions') }}</dt>
        <dd>{{ asset.width }} × {{ asset.height }}</dd>
      </div>
      <div
        v-if="asset.durationSeconds"
        class="cloud-drive__info-row"
      >
        <dt>{{ $t('drive.duration') }}</dt>
        <dd>{{ asset.durationSeconds.toFixed(1) }}s</dd>
      </div>
      <div class="cloud-drive__info-row">
        <dt>{{ $t('drive.sha256') }}</dt>
        <dd class="cloud-drive__mono">{{ asset.sha256 }}</dd>
      </div>
      <div class="cloud-drive__info-row">
        <dt>{{ $t('drive.createdAt') }}</dt>
        <dd>{{ formatDateTime(asset.createdAt) }}</dd>
      </div>
    </dl>
  </AppDialog>
</template>

<style scoped>
.cloud-drive__info-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}

.cloud-drive__info-row {
  display: flex;
  justify-content: space-between;
  gap: var(--space-12);
  border-bottom: 1px solid var(--border);
  padding-bottom: var(--space-6);
}

.cloud-drive__info-row dt {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
}

.cloud-drive__info-row dd {
  color: var(--text-1);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
  word-break: break-all;
}

.cloud-drive__mono {
  font-family: var(--font-mono);
}
</style>
