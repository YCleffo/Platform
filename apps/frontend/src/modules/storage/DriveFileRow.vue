<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import type { MediaAsset } from '@/shared/api/mediaApi';
import { formatDateTime } from '@/shared/formatting/date';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { AppIcon } from '@/shared/ui/icons';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { getAssetFolder, isReady, kindIconName, kindLabelKey } from './driveModel';

const props = defineProps<{
  asset: MediaAsset;
  selected: boolean;
}>();

const emit = defineEmits<{
  toggle: [id: string, selected: boolean];
  preview: [asset: MediaAsset];
  download: [asset: MediaAsset];
  menu: [asset: MediaAsset, event: MouseEvent];
}>();

const { t, locale } = useI18n();

function formatBytes(bytes: number): string {
  return formatFileSize(bytes, locale.value);
}
</script>

<template>
  <tr
    data-testid="drive-file-row"
    @contextmenu.prevent="emit('menu', props.asset, $event)"
  >
    <td class="cloud-drive__check-col">
      <AppCheckbox
        :id="`drive-select-${asset.id}`"
        :label="asset.originalName"
        hide-label
        :model-value="selected"
        @update:model-value="emit('toggle', asset.id, $event)"
      />
    </td>
    <td class="cloud-drive__file-cell">
      <div class="cloud-drive__file-cell-inner">
        <AppIcon
          :name="kindIconName(asset.kind)"
          :size="20"
          class="cloud-drive__file-icon"
        />
        <div class="cloud-drive__file-meta">
          <strong class="cloud-drive__file-name">{{ asset.originalName }}</strong>
          <span class="cloud-drive__file-path">
            {{ getAssetFolder(asset) ? `/${getAssetFolder(asset)}` : '/' }} ·
            {{ asset.verifiedMime || asset.originalMime }}
          </span>
        </div>
      </div>
    </td>
    <td class="cloud-drive__muted-cell cloud-drive__col-secondary">
      {{ formatBytes(asset.sizeBytes) }}
    </td>
    <td class="cloud-drive__col-secondary">
      <AppBadge
        variant="neutral"
        size="s"
      >
        {{ t(kindLabelKey(asset.kind)) }}
      </AppBadge>
    </td>
    <td class="cloud-drive__muted-cell cloud-drive__col-secondary">
      {{ formatDateTime(asset.updatedAt ?? asset.createdAt) }}
    </td>
    <td class="cloud-drive__align-right">
      <div class="cloud-drive__btn-group">
        <AppIconButton
          :label="t('media.preview')"
          size="s"
          :disabled="!isReady(asset)"
          @click="emit('preview', asset)"
        >
          <AppIcon
            name="eye"
            :size="18"
          />
        </AppIconButton>
        <AppIconButton
          :label="t('drive.download')"
          class="cloud-drive__row-action"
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
    </td>
  </tr>
</template>

<style scoped>
.cloud-drive__table td {
  padding: var(--space-10) var(--space-12);
  border-bottom: 1px solid var(--border);
  text-align: left;
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
}

.cloud-drive__check-col {
  width: 36px;
}

.cloud-drive__file-cell {
  min-width: 0;
}

.cloud-drive__file-cell-inner {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
}

.cloud-drive__file-icon {
  flex: none;
}

.cloud-drive__file-meta {
  min-width: 0;
  overflow-wrap: anywhere;
  display: flex;
  flex-direction: column;
}

.cloud-drive__file-name {
  color: var(--text-1);
}

.cloud-drive__file-path,
.cloud-drive__muted-cell {
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
}

.cloud-drive__align-right {
  text-align: right;
}

.cloud-drive__btn-group {
  display: inline-flex;
  flex-wrap: wrap;
  gap: var(--space-6);
  justify-content: flex-end;
}

@media (max-width: 767px) {
  .cloud-drive__table td {
    padding: var(--space-8);
  }
  .cloud-drive__check-col {
    width: 48px;
  }
  .cloud-drive__align-right {
    width: 84px;
  }
  .cloud-drive__col-secondary,
  .cloud-drive__row-action {
    display: none;
  }
}
</style>
