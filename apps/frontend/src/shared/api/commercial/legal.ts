import type { HttpClient } from '../http';
import { isRecord, isSellerProfile, isString, isUuid } from '../guards';

import type { SellerProfile } from '@/shared/types';
export interface PublicationSummary {
  id: string;
  seller: SellerProfile;
  published_at: string;
}

export const documentCodes = [
  'offer',
  'refunds',
  'recurring',
  'privacy',
  'cookies',
  'consent',
] as const;
export type LegalDocumentCode = (typeof documentCodes)[number];
export interface LegalDocument {
  title: string;
  sections: { title: string; paragraphs: string[] }[];
}
export interface LegalPublication extends PublicationSummary {
  documents: Record<LegalDocumentCode, LegalDocument>;
}

function isSummary(value: unknown): value is PublicationSummary {
  return (
    isRecord(value) &&
    isUuid(value.id) &&
    isSellerProfile(value.seller) &&
    isString(value.published_at)
  );
}

function isDocument(value: unknown): value is LegalDocument {
  return (
    isRecord(value) &&
    isString(value.title) &&
    Array.isArray(value.sections) &&
    value.sections.length > 0 &&
    value.sections.every(
      (section) =>
        isRecord(section) &&
        isString(section.title) &&
        Array.isArray(section.paragraphs) &&
        section.paragraphs.length > 0 &&
        section.paragraphs.every(isString),
    )
  );
}

function isPublication(value: unknown): value is LegalPublication {
  if (!isRecord(value) || !isRecord(value.documents)) return false;
  const documents = value.documents;
  return isSummary(value) && documentCodes.every((code) => isDocument(documents[code]));
}

export function createCommercialLegalApi(http: HttpClient) {
  return {
    list: (signal?: AbortSignal) =>
      http.get<{ items: PublicationSummary[] }>('/legal', {
        auth: false,
        signal,
        validate: (value) =>
          isRecord(value) && Array.isArray(value.items) && value.items.every(isSummary),
      }),
    publication: (id: string, locale: string, signal?: AbortSignal) =>
      http.get<LegalPublication>(`/legal/${encodeURIComponent(id)}`, {
        auth: false,
        signal,
        query: { locale: locale.startsWith('ru') ? 'ru' : 'en' },
        validate: (value) => isPublication(value) && value.id === id,
      }),
  };
}
