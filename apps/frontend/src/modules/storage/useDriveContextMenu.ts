import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import type { MediaAsset } from '@/shared/api/mediaApi';
import type { MenuItem } from '@/shared/ui/menus/types';
import { isReady } from './driveModel';

export interface DriveContextMenuActions {
  preview: (asset: MediaAsset) => void;
  download: (asset: MediaAsset) => void | Promise<void>;
  info: (asset: MediaAsset) => void;
  rename: (asset: MediaAsset) => void;
  move: (asset: MediaAsset) => void;
  copy: (asset: MediaAsset) => void | Promise<void>;
  delete: (asset: MediaAsset) => void;
}

export function useDriveContextMenu(actions: DriveContextMenuActions) {
  const { t } = useI18n();

  const target = ref<MediaAsset | null>(null);
  const open = ref(false);
  const anchor = ref<HTMLElement | null>(null);
  const point = ref<{ x: number; y: number } | null>(null);
  const source = ref<HTMLElement | null>(null);

  const items = computed<MenuItem[]>(() => {
    const asset = target.value;
    const ready = asset ? isReady(asset) : false;
    return [
      { id: 'preview', label: t('media.preview'), disabled: !ready },
      { id: 'download', label: t('drive.download'), disabled: !ready },
      { id: 'info', label: t('drive.fileInfo') },
      { id: 'sep-1', label: '', kind: 'separator' },
      { id: 'rename', label: t('drive.renameFile') },
      { id: 'move', label: t('drive.moveFile') },
      { id: 'copy', label: t('drive.copyFile') },
      { id: 'sep-2', label: '', kind: 'separator' },
      { id: 'delete', label: t('drive.deleteSelected') },
    ];
  });

  function openMenu(asset: MediaAsset, event?: MouseEvent): void {
    if (event?.type === 'contextmenu') {
      if (event.shiftKey || event.defaultPrevented) return;
      event.preventDefault();
    }
    target.value = asset;
    anchor.value = null;
    point.value = null;
    const trigger = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    source.value =
      trigger?.closest<HTMLElement>('[data-row-key], .cloud-drive__grid-card') ?? trigger;
    if (event?.type === 'contextmenu') {
      point.value = { x: event.clientX, y: event.clientY };
    } else anchor.value = trigger;
    open.value = true;
  }

  function select(item: MenuItem): void {
    const asset = target.value;
    if (!asset) return;
    if (item.id === 'preview') actions.preview(asset);
    else if (item.id === 'download') void actions.download(asset);
    else if (item.id === 'info') actions.info(asset);
    else if (item.id === 'rename') actions.rename(asset);
    else if (item.id === 'move') actions.move(asset);
    else if (item.id === 'copy') void actions.copy(asset);
    else if (item.id === 'delete') actions.delete(asset);
  }

  return {
    target,
    open,
    anchor,
    point,
    source,
    items,
    openMenu,
    select,
  };
}
