<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { computed } from 'vue';
import type { MediaAsset } from '@/shared/api/mediaApi';
import { formatDateTime } from '@/shared/formatting/date';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { AppIcon } from '@/shared/ui/icons';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { isReady, kindIconName, kindLabelKey } from './driveModel';

const props = defineProps<{
  asset: MediaAsset;
  selected: boolean;
}>();

const emit = defineEmits<{
  toggle: [id: string, selected: boolean];
  preview: [asset: MediaAsset];
  download: [asset: MediaAsset];
  info: [asset: MediaAsset];
  menu: [asset: MediaAsset, event: MouseEvent];
}>();

const { t, locale } = useI18n();

const canShowThumbnail = computed(() =>
  Boolean(
    props.asset.thumbnailUrl &&
    (props.asset.kind === 'image' ||
      props.asset.kind === 'video' ||
      props.asset.kind === 'video_note'),
  ),
);
const processing = computed(
  () => props.asset.mediaState === 'PENDING' || props.asset.mediaState === 'PROCESSING',
);
const processingFailed = computed(() => props.asset.mediaState === 'FAILED');

function formatBytes(bytes: number): string {
  return formatFileSize(bytes, locale.value);
}
</script>

<template>
  <article
    class="cloud-drive__grid-card"
    data-testid="drive-file-card"
    @contextmenu.prevent="emit('menu', props.asset, $event)"
  >
    <div class="cloud-drive__grid-card-top">
      <AppCheckbox
        :id="`drive-grid-select-${asset.id}`"
        :label="asset.originalName"
        hide-label
        :model-value="selected"
        @update:model-value="emit('toggle', asset.id, $event)"
      />
      <span class="cloud-drive__grid-icon">
        <img
          v-if="canShowThumbnail"
          :src="asset.thumbnailUrl ?? undefined"
          :alt="asset.originalName"
          loading="lazy"
          decoding="async"
          class="cloud-drive__grid-thumb"
        />
        <AppIcon
          v-else
          :name="kindIconName(asset.kind)"
          :size="28"
        />
      </span>
      <AppIconButton
        :label="t('admin.actions')"
        size="s"
        @click.stop="emit('menu', asset, $event)"
      >
        <AppIcon
          name="more-horizontal"
          :size="18"
        />
      </AppIconButton>
    </div>
    <button
      type="button"
      class="cloud-drive__grid-open"
      :disabled="!isReady(asset)"
      :aria-label="`${t('media.preview')} ${asset.originalName}`"
      @click="emit('preview', asset)"
    >
      <strong class="cloud-drive__file-name">{{ asset.originalName }}</strong>
      <span class="cloud-drive__file-path">
        {{ t(kindLabelKey(asset.kind)) }} · {{ formatBytes(asset.sizeBytes) }}
      </span>
      <span class="cloud-drive__file-path">
        {{ formatDateTime(asset.updatedAt ?? asset.createdAt) }}
      </span>
      <span
        v-if="processing"
        class="cloud-drive__file-path"
        role="status"
      >
        {{ t('drive.processing') }}
      </span>
      <span
        v-else-if="processingFailed"
        class="cloud-drive__file-path"
        role="status"
      >
        {{ t('drive.processingFailed') }}
      </span>
    </button>
    <div class="cloud-drive__grid-card-actions">
      <AppIconButton
        :label="t('drive.download')"
        size="s"
        :disabled="!isReady(asset)"
        @click="emit('download', asset)"
      >
        <AppIcon
          name="download"
          :size="18"
        />
      </AppIconButton>
      <AppIconButton
        :label="t('drive.fileInfo')"
        size="s"
        @click="emit('info', asset)"
      >
        <AppIcon
          name="info"
          :size="18"
        />
      </AppIconButton>
    </div>
  </article>
</template>

<style scoped>
.cloud-drive__grid-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
  min-width: 0;
  padding: var(--space-10);
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-control-m);
}

.cloud-drive__grid-card-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-6);
}

.cloud-drive__grid-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 44px;
  height: 44px;
  border-radius: var(--radius-control-s);
  background: var(--surface-2);
  color: var(--accent-text);
  overflow: hidden;
}

.cloud-drive__grid-thumb {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.cloud-drive__grid-open {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--space-2);
  min-width: 0;
  padding: 0;
  text-align: left;
}

.cloud-drive__grid-open .cloud-drive__file-name {
  overflow-wrap: anywhere;
}

.cloud-drive__grid-card-actions {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: var(--space-4);
  margin-top: auto;
}

.cloud-drive__file-name {
  color: var(--text-1);
}

.cloud-drive__file-path {
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
}
</style>
