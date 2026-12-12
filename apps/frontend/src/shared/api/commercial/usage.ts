import type { HttpClient } from '@/shared/api/http';
import type { AccountUsage, EffectiveEntitlements } from '@/shared/types';
import { isAccountUsage, isEffectiveEntitlements } from '../guards';

export interface CommercialUsageApi {
  entitlements(accountId: string, signal?: AbortSignal): Promise<EffectiveEntitlements>;
  usage(accountId: string, signal?: AbortSignal): Promise<AccountUsage>;
}

export function createCommercialUsageApi(http: HttpClient): CommercialUsageApi {
  return {
    entitlements: (accountId, signal) =>
      http.get<EffectiveEntitlements>(`/accounts/${encodeURIComponent(accountId)}/entitlements`, {
        signal,
        validate: isEffectiveEntitlements,
      }),
    usage: (accountId, signal) =>
      http.get<AccountUsage>(`/accounts/${encodeURIComponent(accountId)}/usage`, {
        signal,
        validate: isAccountUsage,
      }),
  };
}
