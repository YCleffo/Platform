import type { MediaAsset } from '@/shared/api/mediaApi';
import type { MediaKind } from '@/shared/ui/media/types';

export type DriveSortField = 'name' | 'size' | 'date';
export type DriveSortDir = 'asc' | 'desc';
export type DriveKindFilter = 'all' | 'image' | 'video' | 'audio' | 'document';
export type DriveViewMode = 'list' | 'grid';

export interface DriveFolder {
  name: string;
  path: string;
}

export interface DriveBreadcrumb {
  name: string;
  path: string;
}

export function getAssetFolder(asset: MediaAsset): string {
  const raw = asset.metadata?.folderPath;
  return typeof raw === 'string' ? raw.replace(/^\/+|\/+$/g, '') : '';
}

export function isReady(asset: MediaAsset): boolean {
  return asset.status === 'READY';
}

export function isPreviewProcessing(asset: MediaAsset): boolean {
  return asset.mediaState === 'PENDING' || asset.mediaState === 'PROCESSING';
}

export function didPreviewFail(asset: MediaAsset): boolean {
  return asset.mediaState === 'FAILED';
}

export function inferMediaKind(file: File): MediaKind {
  const mime = (file.type || '').toLowerCase();
  if (mime.startsWith('image/')) return 'image';
  if (mime.startsWith('video/')) return 'video';
  if (mime.startsWith('audio/')) return 'audio';
  return 'document';
}

export function kindIconName(kind: string): string {
  if (kind === 'image') return 'image';
  if (kind === 'video') return 'video-camera';
  if (kind === 'audio' || kind === 'voice') return 'volume';
  return 'file-text';
}

export function kindLabelKey(kind: string): string {
  if (kind === 'image') return 'drive.kindImage';
  if (kind === 'video') return 'drive.kindVideo';
  if (kind === 'audio' || kind === 'voice') return 'drive.kindAudio';
  return 'drive.kindDocument';
}
