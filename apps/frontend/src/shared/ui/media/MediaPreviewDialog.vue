<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useToast } from '@/shared/composables/useToast';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppMenu from '@/shared/ui/menus/AppMenu.vue';
import type { MenuItem } from '@/shared/ui/menus/types';
import { Download, ExitFullscreen, FileText, Fullscreen, MoreHorizontal } from '@/shared/ui/icons';
import DocumentPreview from './DocumentPreview.vue';
import AppMediaCarousel from './AppMediaCarousel.vue';
import MediaPlayer from './MediaPlayer.vue';
import { isPlayableMedia } from '@/shared/media/assetPlayback';
import {
  closeFileViewer,
  canDownloadViewerFile,
  fileCapability,
  isCarouselMedia,
  fileViewerSession,
  useViewerDownload,
} from '@/shared/media/fileViewer';

const { t } = useI18n();
const toast = useToast();
const menuId = `viewer-actions-${useId()}`;
const menuOpen = ref(false);
const anchor = ref<HTMLElement>();
const documentPreview = ref<InstanceType<typeof DocumentPreview>>();
const activePreview = computed(() => documentPreview.value);
const index = ref(0);
const file = computed(() => fileViewerSession.value?.files[index.value]);
const visual = computed(() => !!file.value && isCarouselMedia(file.value));
const selection = computed({
  get: () => file.value?.id,
  set: (id: string | undefined) => {
    const next = fileViewerSession.value?.files.findIndex((entry) => entry.id === id) ?? -1;
    if (next >= 0) index.value = next;
  },
});
const kind = computed(() => (file.value ? fileCapability(file.value) : 'unsupported'));
const playable = computed(() => isPlayableMedia(kind.value));
const wideWorkspace = computed(
  () =>
    fileViewerSession.value?.files.some((entry) => !isPlayableMedia(fileCapability(entry))) ??
    false,
);
const full = ref(false);
const { downloading, downloadError, download } = useViewerDownload(() => file.value);

watch(
  fileViewerSession,
  (session) => {
    index.value = session?.index ?? 0;
    const initialFile = session?.files[session.index];
    full.value = !!initialFile && fileCapability(initialFile) === 'image';
    menuOpen.value = false;
  },
  { immediate: true, flush: 'sync' },
);

watch(downloadError, (failed) => {
  if (failed) toast.error(t('media.unavailable'));
});

const actions = computed<MenuItem[]>(() => {
  const current = file.value;
  if (!current) return [];
  const items: MenuItem[] = [];
  const files = fileViewerSession.value?.files ?? [];
  if (files.length > 1)
    items.push({
      id: 'files',
      label: t('media.viewerFile'),
      icon: FileText,
      children: files.map((entry, position) => ({
        id: `file:${position}`,
        label: entry.name,
        checkType: 'radio',
        checked: position === index.value,
      })),
    });
  if (canDownloadViewerFile(current)) {
    items.push({
      id: 'download',
      label: t('media.download'),
      icon: Download,
      disabled: downloading.value,
    });
  }
  if (!visual.value) {
    items.push({
      id: 'fullscreen',
      label: t(full.value ? 'media.exitFullscreen' : 'media.fullscreen'),
      icon: full.value ? ExitFullscreen : Fullscreen,
    });
  }
  const previewActions = activePreview.value?.actions ?? [];
  if (items.length && previewActions.length)
    items.push({ id: 'preview-separator', label: '', kind: 'separator' });
  items.push(...previewActions);
  return items;
});

function toggleMenu(event: MouseEvent | KeyboardEvent) {
  anchor.value = event.currentTarget as HTMLElement;
  menuOpen.value = !menuOpen.value;
}

function handleAction(item: MenuItem) {
  if (item.id === 'download') void download();
  else if (item.id === 'fullscreen') full.value = !full.value;
  else if (item.id.startsWith('file:')) {
    const position = Number(item.id.slice(5));
    if (fileViewerSession.value?.files[position]) index.value = position;
  } else activePreview.value?.action(item.id);
}
</script>

<template>
  <AppDialog
    :model-value="!!file"
    :title="file?.name ?? t('media.preview')"
    :size="full ? 'full' : wideWorkspace ? 'xl' : 'l'"
    @update:model-value="
      (value) => {
        if (!value) closeFileViewer();
      }
    "
  >
    <template #header-actions>
      <AppIconButton
        v-if="file"
        class="viewer-actions"
        :label="t('media.viewerActions')"
        variant="soft"
        :disabled="!actions.length"
        aria-haspopup="menu"
        :aria-expanded="menuOpen"
        :aria-controls="menuOpen ? menuId : undefined"
        @click="toggleMenu"
        @keydown.down.prevent="!menuOpen && toggleMenu($event)"
      >
        <MoreHorizontal
          size="var(--icon-m)"
          aria-hidden="true"
        />
      </AppIconButton>
      <AppMenu
        :id="menuId"
        v-model="menuOpen"
        :label="t('media.viewerActions')"
        :items="actions"
        :anchor="anchor"
        close-on-anchor
        @select="handleAction"
      />
    </template>
    <div
      v-if="file"
      class="app-media-preview-dialog"
    >
      <AppMediaCarousel
        v-if="visual && fileViewerSession"
        v-model="selection"
        v-model:expanded="full"
        :items="fileViewerSession.files"
        host-fullscreen
        thumbnails
        loop
      />
      <MediaPlayer
        v-else-if="playable"
        :key="file.id"
        :file="file"
        presentation="viewer"
      />
      <DocumentPreview
        v-else
        ref="documentPreview"
        :key="file.id"
        :file="file"
        @focus-actions="anchor?.focus({ preventScroll: true })"
      />
    </div>
  </AppDialog>
</template>

<style scoped>
.app-media-preview-dialog {
  min-height: 160px;
}
</style>
