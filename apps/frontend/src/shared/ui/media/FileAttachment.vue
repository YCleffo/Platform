<script setup lang="ts">
import { AppIcon } from '@/shared/ui/icons';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppFilePreview from './AppFilePreview.vue';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import {
  canDownloadViewerFile,
  hasViewerSource,
  useFileViewer,
  useViewerDownload,
  type ViewerFile,
} from '@/shared/media/fileViewer';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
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
    disabled?: boolean;
    fullWidth?: boolean;
    compactActions?: boolean;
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

const i18n = useI18n();
const t = i18n.t;
const viewer = useFileViewer();

const displayName = computed(
  () => props.file?.name || props.name || props.asset?.originalName || t('media.viewerFile'),
);

const resolvedMime = computed(
  () =>
    props.file?.mime ||
    props.mime ||
    props.asset?.verifiedMime ||
    props.asset?.originalMime ||
    'application/octet-stream',
);

const displaySize = computed(() => {
  const size = props.file?.sizeBytes ?? props.sizeBytes ?? props.asset?.sizeBytes;
  return size === undefined ? '' : formatFileSize(size, i18n.locale?.value);
});

const downloadUrl = computed(() => props.url || props.asset?.playbackUrl || '');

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
const ready = computed(() => !props.asset || props.asset.status === 'READY');
const canPreview = computed(
  () =>
    ready.value &&
    props.previewable &&
    (hasViewerSource(descriptor.value) || Boolean(descriptor.value.previewSource)),
);
const canDownload = computed(() => ready.value && canDownloadViewerFile(descriptor.value));
const previewByName = computed(() => props.compactActions && canPreview.value);
const isUnavailable = computed(() => !canPreview.value && !canDownload.value);
const { downloading, downloadError, download } = useViewerDownload(() =>
  canDownload.value ? descriptor.value : undefined,
);

function openPreview(): void {
  if (canPreview.value && !props.disabled) viewer.open(descriptor.value, props.collection);
}
</script>

<template>
  <div
    class="app-file-attachment"
    :class="{
      'app-file-attachment--unavailable': isUnavailable,
      'app-file-attachment--full': fullWidth,
    }"
  >
    <AppFilePreview
      class="app-file-attachment__thumbnail"
      :name="displayName"
      :mime="resolvedMime"
      :kind="file?.kind || asset?.kind"
      :thumbnail-url="asset?.thumbnailUrl"
      thumbnail-only
    />

    <component
      :is="previewByName ? 'button' : 'div'"
      class="app-file-attachment__info"
      v-tooltip="previewByName"
      v-bind="
        previewByName
          ? {
              type: 'button',
              disabled,
              'data-context-long-press': '',
              'aria-label': `${t('media.preview')} ${displayName}`,
              onClick: openPreview,
            }
          : {}
      "
    >
      <span
        class="app-file-attachment__name"
        :title="previewByName ? undefined : displayName"
      >
        {{ displayName }}
      </span>
      <span
        v-if="isUnavailable || displaySize"
        class="app-file-attachment__size"
      >
        {{ isUnavailable ? t('media.unavailable') : displaySize }}
      </span>
    </component>

    <div
      v-if="(!compactActions && (canPreview || canDownload)) || $slots.actions"
      class="app-file-attachment__actions"
    >
      <AppIconButton
        v-if="!compactActions && canPreview"
        :label="`${t('media.preview')} ${displayName}`"
        :disabled="disabled"
        size="s"
        @click="openPreview"
      >
        <AppIcon
          name="eye"
          size="var(--icon-s)"
        />
      </AppIconButton>

      <AppIconButton
        v-if="!compactActions && canDownload"
        :label="`${t('media.download')} ${displayName}`"
        :disabled="disabled || downloading"
        :aria-busy="downloading || undefined"
        size="s"
        @click="download"
      >
        <AppIcon
          :name="downloading ? 'spinner' : 'download'"
          size="var(--icon-s)"
        />
      </AppIconButton>
      <slot name="actions" />
    </div>

    <span
      v-if="downloadError"
      class="app-file-attachment__error"
      role="alert"
    >
      {{ t('media.unavailable') }}
    </span>
  </div>
</template>

<style scoped>
.app-file-attachment {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-12);
  background-color: var(--card);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-card-m);
  padding: var(--space-10) var(--space-12);
  max-width: min(380px, 100%);
  min-width: 0;
  box-sizing: border-box;
  box-shadow: var(--shadow-soft);
}

.app-file-attachment--full {
  width: 100%;
  max-width: none;
}

.app-file-attachment--unavailable {
  opacity: 0.75;
}

.app-file-attachment__thumbnail {
  flex: 0 0 var(--space-40);
  inline-size: var(--space-40);
}

.app-file-attachment__info {
  display: flex;
  flex-direction: column;
  min-width: 0;
  flex: 1 1 6ch;
}

button.app-file-attachment__info {
  text-align: start;
  cursor: pointer;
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
  margin-inline-start: auto;
}

.app-file-attachment__error {
  flex: 0 0 100%;
  color: var(--danger-text);
}
</style>
