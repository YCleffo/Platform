import { useI18n } from 'vue-i18n';
import type { MediaAsset } from '@/shared/api/mediaApi';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import { isReady } from './driveModel';

export interface DriveContextMenuActions {
  preview: (asset: MediaAsset) => void;
  download: (asset: MediaAsset) => void | Promise<void>;
  info: (asset: MediaAsset) => void;
  canReprocess: (asset: MediaAsset) => boolean;
  reprocess: (asset: MediaAsset) => Promise<void>;
  rename: (asset: MediaAsset) => void;
  move: (asset: MediaAsset) => void;
  copy: (asset: MediaAsset) => void | Promise<void>;
  delete: (asset: MediaAsset) => void;
}

export function useDriveContextMenu(actions: DriveContextMenuActions) {
  const { t } = useI18n();

  function items(asset: MediaAsset): ContextMenuItem[] {
    const ready = isReady(asset);
    return [
      { id: 'preview', label: t('media.preview'), icon: 'eye', disabled: !ready },
      ...(actions.canReprocess(asset)
        ? [{ id: 'reprocess', label: t('drive.reprocess'), icon: 'restart' }]
        : []),
      { id: 'download', label: t('drive.download'), icon: 'download', disabled: !ready },
      { id: 'info', label: t('drive.fileInfo'), icon: 'info' },
      { id: 'sep-1', label: '', kind: 'separator' },
      { id: 'rename', label: t('drive.renameFile'), icon: 'pencil' },
      { id: 'move', label: t('drive.moveFile'), icon: 'move-folder' },
      { id: 'copy-file', label: t('drive.copyFile'), icon: 'copy' },
      { id: 'sep-2', label: '', kind: 'separator' },
      { id: 'delete', label: t('drive.deleteSelected'), icon: 'trash' },
    ];
  }

  function select(item: MenuItem, asset: MediaAsset): void {
    if (item.id === 'preview' && isReady(asset)) actions.preview(asset);
    else if (item.id === 'reprocess') void actions.reprocess(asset);
    else if (item.id === 'download' && isReady(asset)) void actions.download(asset);
    else if (item.id === 'info') actions.info(asset);
    else if (item.id === 'rename') actions.rename(asset);
    else if (item.id === 'move') actions.move(asset);
    else if (item.id === 'copy-file') void actions.copy(asset);
    else if (item.id === 'delete') actions.delete(asset);
  }

  return { items, select };
}
