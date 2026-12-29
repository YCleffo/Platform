<script setup lang="ts">
import { AppIcon } from '@/shared/ui/icons';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import AppFileIdentity from './AppFileIdentity.vue';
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
    /** The host owns the menu for embedded media, e.g. chat messages. */
    compactActions?: boolean | 'external';
    removeLabel?: string;
    removeDisabled?: boolean;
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

const emit = defineEmits<{ remove: [] }>();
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
const previewByName = computed(
  () => Boolean(props.compactActions || props.removeLabel) && canPreview.value,
);
const isUnavailable = computed(() => !canPreview.value && !canDownload.value);
const { downloading, downloadError, download } = useViewerDownload(() =>
  canDownload.value ? descriptor.value : undefined,
);

const showDownload = computed(
  () => canDownload.value && (props.compactActions !== 'external' || !canPreview.value),
);
const actions = computed<ContextMenuItem[]>(() => {
  if (!props.removeLabel) return [];
  const items: ContextMenuItem[] = [];
  if (canPreview.value) items.push({ id: 'preview', icon: 'eye', label: t('media.preview') });
  if (showDownload.value)
    items.push({
      id: 'download',
      icon: 'download',
      label: t('media.download'),
      disabled: downloading.value,
    });
  items.push({
    id: 'remove',
    icon: 'trash',
    label: props.removeLabel,
    danger: true,
    disabled: props.removeDisabled || downloading.value,
  });
  return items;
});

function runAction({ id }: MenuItem): void {
  if (props.disabled) return;
  if (id === 'preview') openPreview();
  if (id === 'download' && showDownload.value && !downloading.value) void download();
  if (id === 'remove' && props.removeLabel && !props.removeDisabled && !downloading.value)
    emit('remove');
}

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
    <AppFileIdentity
      class="app-file-attachment__identity"
      :name="displayName"
      :mime="resolvedMime"
      :kind="file?.kind || asset?.kind"
      :thumbnail-url="asset?.thumbnailUrl"
      :interactive="previewByName"
      :disabled="disabled"
      @preview="openPreview"
    >
      <small v-if="isUnavailable || displaySize">
        {{ isUnavailable ? t('media.unavailable') : displaySize }}
      </small>
    </AppFileIdentity>

    <AppContextMenu
      v-if="actions.length"
      :items="actions"
      :label="t('menus.actionsFor', { name: displayName })"
      :disabled="disabled"
      :contextual="false"
      show-trigger
      @select="runAction"
    />
    <div
      v-else-if="(!compactActions && canPreview) || showDownload"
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
        v-if="showDownload"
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
  color: var(--text-2);
}

.app-file-attachment__identity {
  flex: 1 1 min(100%, 9em);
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
