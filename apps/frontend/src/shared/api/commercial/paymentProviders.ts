import type { SellerProfile } from '@/shared/types';
import type { HttpClient } from '../http';
import {
  isBoolean,
  isNullableString,
  isNumber,
  isRecord,
  isSellerProfile,
  isString,
} from '../guards';

export interface PaymentProviderSettings {
  provider: string;
  enabled: boolean;
  revision: number;
  shop_id: string | null;
  has_key: boolean;
  verified_at: string | null;
  test: boolean | null;
  methods: string[];
  vat_code: number | null;
  tax_system_code: number | null;
  payment_subject: string | null;
  fiscal_provider: string | null;
  publication_id: string | null;
  seller: SellerProfile | null;
}

export type PaymentProviderUpdate =
  | { enabled: false; revision: number }
  | {
      action: 'publish_documents';
      revision: 0;
      publication_id: string | null;
      seller: SellerProfile;
    }
  | {
      enabled: true;
      revision: number;
      shop_id: string;
      secret_key?: string;
      test: boolean;
      vat_code: number;
      tax_system_code: number;
      payment_subject: string;
      seller: SellerProfile;
    };

function isProvider(value: unknown): value is PaymentProviderSettings {
  return (
    isRecord(value) &&
    isString(value.provider) &&
    isBoolean(value.enabled) &&
    isNumber(value.revision) &&
    Number.isSafeInteger(value.revision) &&
    value.revision >= 0 &&
    isNullableString(value.shop_id) &&
    isBoolean(value.has_key) &&
    isNullableString(value.verified_at) &&
    (value.test === null || isBoolean(value.test)) &&
    Array.isArray(value.methods) &&
    value.methods.every(isString) &&
    (value.vat_code === null || isNumber(value.vat_code)) &&
    (value.tax_system_code === null || isNumber(value.tax_system_code)) &&
    isNullableString(value.payment_subject) &&
    isNullableString(value.fiscal_provider) &&
    isNullableString(value.publication_id) &&
    (value.seller === null || isSellerProfile(value.seller))
  );
}

export function createPaymentProviderApi(http: HttpClient) {
  return {
    list: (signal: AbortSignal) =>
      http.get<{ items: PaymentProviderSettings[] }>('/operator/payment-providers', {
        signal,
        validate: (value) =>
          isRecord(value) && Array.isArray(value.items) && value.items.every(isProvider),
      }),
    update: (
      code: string,
      input: PaymentProviderUpdate,
      idempotencyKey: string,
      signal: AbortSignal,
    ) =>
      http.put<PaymentProviderSettings>(
        `/operator/payment-providers/${encodeURIComponent(code)}`,
        input,
        {
          idempotencyKey,
          signal,
          validate: (value) => isProvider(value) && value.provider === code,
        },
      ),
  };
}
