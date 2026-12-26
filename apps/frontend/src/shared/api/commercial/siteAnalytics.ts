import type { HttpClient } from '../http';
import {
  isBoolean,
  isNullableString,
  isNumber,
  isRecord,
  isSellerProfile,
  isString,
  isUuid,
} from '../guards';
import type { SellerProfile } from '@/shared/types';

export interface PublicCounter {
  provider: string;
  counter_id: string;
  revision: number;
  publication_id: string;
  website: string;
}

export interface AnalyticsSettings {
  provider: string;
  revision: number;
  enabled: boolean;
  counter_id: string | null;
  property_id: string | null;
  report_enabled: boolean;
  publication_id: string | null;
  seller: SellerProfile | null;
}

export type AnalyticsUpdate =
  | { enabled: false; revision: number }
  | {
      enabled: true;
      revision: number;
      counter_id: string;
      property_id: string | null;
      report_key?: string;
      clear_report_key?: boolean;
      seller: SellerProfile;
    };

export interface TrafficCounts {
  visits: number;
  users: number;
  pageviews: number;
}
export interface TrafficRow extends TrafficCounts {
  label: string;
}
export interface TrafficReport {
  provider: string;
  from: string;
  until: string;
  totals: TrafficCounts;
  timeline: TrafficRow[];
  pages: TrafficRow[];
  sources: TrafficRow[];
}

function isCounter(value: unknown): value is PublicCounter {
  return (
    isRecord(value) &&
    isString(value.provider) &&
    isString(value.counter_id) &&
    isNumber(value.revision) &&
    Number.isSafeInteger(value.revision) &&
    value.revision > 0 &&
    isUuid(value.publication_id) &&
    isString(value.website)
  );
}

function isSettings(value: unknown): value is AnalyticsSettings {
  return (
    isRecord(value) &&
    isString(value.provider) &&
    isBoolean(value.enabled) &&
    isNumber(value.revision) &&
    Number.isSafeInteger(value.revision) &&
    value.revision >= 0 &&
    isNullableString(value.counter_id) &&
    isNullableString(value.property_id) &&
    isBoolean(value.report_enabled) &&
    (value.publication_id === null || isUuid(value.publication_id)) &&
    (value.seller === null || isSellerProfile(value.seller))
  );
}

function validCounts(value: unknown): boolean {
  return (
    isRecord(value) &&
    ['visits', 'users', 'pageviews'].every((key) => {
      const count = value[key];
      return isNumber(count) && count >= 0 && Number.isSafeInteger(count);
    })
  );
}

function isReport(value: unknown): value is TrafficReport {
  return (
    isRecord(value) &&
    isString(value.provider) &&
    isString(value.from) &&
    isString(value.until) &&
    validCounts(value.totals) &&
    [value.timeline, value.pages, value.sources].every(
      (list) =>
        Array.isArray(list) &&
        list.every((row) => isRecord(row) && isString(row.label) && validCounts(row)),
    )
  );
}

export function createPublicAnalyticsApi(http: HttpClient) {
  return {
    counters: (signal: AbortSignal) =>
      http.get<{ items: PublicCounter[] }>('/site-analytics', {
        auth: false,
        signal,
        validate: (value) =>
          isRecord(value) && Array.isArray(value.items) && value.items.every(isCounter),
      }),
    grant: (counter: PublicCounter, id: string, signal: AbortSignal) =>
      http.post<{ expires_at: string }>(
        '/site-analytics/consents',
        {
          id,
          provider: counter.provider,
          revision: counter.revision,
          publication_id: counter.publication_id,
        },
        {
          auth: false,
          signal,
          validate: (value) =>
            isRecord(value) &&
            isString(value.expires_at) &&
            Date.parse(value.expires_at) > Date.now(),
        },
      ),
    withdraw: (id: string) =>
      http.request<void>('/site-analytics/consents', {
        auth: false,
        method: 'DELETE',
        body: { id },
      }),
  };
}

export function createSiteAnalyticsApi(http: HttpClient) {
  return {
    list: (signal: AbortSignal) =>
      http.get<{ items: AnalyticsSettings[] }>('/operator/site-analytics', {
        signal,
        validate: (value) =>
          isRecord(value) && Array.isArray(value.items) && value.items.every(isSettings),
      }),
    update: (code: string, input: AnalyticsUpdate, idempotencyKey: string, signal: AbortSignal) =>
      http.put<AnalyticsSettings>(`/operator/site-analytics/${encodeURIComponent(code)}`, input, {
        signal,
        idempotencyKey,
        validate: (value) => isSettings(value) && value.provider === code,
      }),
    report: (code: string, days: number, signal: AbortSignal) =>
      http.get<TrafficReport>(`/operator/site-analytics/${encodeURIComponent(code)}/report`, {
        signal,
        query: { days },
        retryTransient: false,
        validate: (value) => isReport(value) && value.provider === code,
      }),
  };
}
