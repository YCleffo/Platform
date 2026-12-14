import { isRecord } from '@/shared/api/guards';
import type { AppDataTableSort } from './tableTypes';

export const collectionPageSizes = [10, 25, 50, 100] as const;
export const defaultCollectionPageSize = 25;

export function readCollectionPageSize(value: unknown): number {
  return collectionPageSizes.find((size) => size === value) ?? defaultCollectionPageSize;
}

export function readCollectionOffset(value: unknown): number {
  return typeof value === 'number' && Number.isSafeInteger(value) && value > 0 ? value : 0;
}

export function readCollectionPagination(value: unknown) {
  return {
    size: readCollectionPageSize(isRecord(value) ? value.size : undefined),
    offset: readCollectionOffset(isRecord(value) ? value.offset : undefined),
  };
}

export function readCollectionSort<Key extends string>(
  value: unknown,
  allowed: readonly Key[],
): (AppDataTableSort & { key: Key }) | null {
  if (!isRecord(value) || (value.direction !== 'asc' && value.direction !== 'desc')) return null;
  const key = allowed.find((option) => option === value.key);
  return key === undefined ? null : { key, direction: value.direction };
}
