import { computed, reactive, ref, watch, type ComputedRef } from 'vue';
import { commercialAccount } from '@/core/api';
import type { CommercialBillingApi } from '@/shared/api/commercial/billing';
import type { BillingState } from '@/shared/api/commercial/billingState';
import type { CommercialAccountDetail } from '@/shared/types';

export interface BillingProfileDraft {
  legal_name: string;
  country_code: string;
  contact_name: string;
  contact_email: string;
  tax_identifier: string;
  city: string;
  line1: string;
  postal_code: string;
}

export interface BillingProfileOptions {
  accountId: ComputedRef<string>;
  billingApi: CommercialBillingApi;
  detail: ComputedRef<CommercialAccountDetail | null>;
  canManage: ComputedRef<boolean>;
  perform: (action: () => Promise<void>, successMessage?: string) => Promise<void>;
  refreshAccount: (id: string) => Promise<void>;
  translate: (key: string) => string;
}

function emptyProfile(): BillingProfileDraft {
  return {
    legal_name: '',
    country_code: 'RU',
    contact_name: '',
    contact_email: '',
    tax_identifier: '',
    city: '',
    line1: '',
    postal_code: '',
  };
}

export function useBillingProfile(options: BillingProfileOptions) {
  const { accountId, billingApi, detail, canManage, perform, refreshAccount, translate } = options;
  const profile = reactive<BillingProfileDraft>(emptyProfile());
  const profileErrorKey = ref<string | null>(null);
  const profileError = computed(() =>
    profileErrorKey.value ? translate(profileErrorKey.value) : null,
  );
  const profileKey = ref<string | null>(null);

  watch(
    profile,
    () => {
      profileKey.value = null;
    },
    { deep: true },
  );

  function resetProfile(): void {
    profileErrorKey.value = null;
    profile.legal_name = detail.value?.legal_name ?? detail.value?.display_name ?? '';
    profile.contact_email = '';
    profile.contact_name = '';
    profile.tax_identifier = '';
    profile.country_code = 'RU';
    profile.city = '';
    profile.line1 = '';
    profile.postal_code = '';
  }

  function applySavedProfile(saved: BillingState['billing_profile']): void {
    if (!saved) {
      return;
    }
    profile.legal_name = saved.legal_name;
    profile.country_code = saved.country_code;
    profile.contact_name = saved.contact_name ?? '';
    profile.contact_email = saved.contact_email ?? '';
    profile.tax_identifier = saved.tax_identifier ?? '';
    for (const field of ['city', 'line1', 'postal_code'] as const) {
      profile[field] = typeof saved.address[field] === 'string' ? saved.address[field] : '';
    }
  }

  async function saveProfile(): Promise<void> {
    if (!canManage.value) {
      return;
    }
    profileErrorKey.value = null;
    if (profile.legal_name.trim() === '' || profile.country_code.trim().length !== 2) {
      profileErrorKey.value = 'billing.profileRequired';
      return;
    }
    await perform(async () => {
      await billingApi.saveBillingProfile(accountId.value, {
        legal_name: profile.legal_name.trim(),
        country_code: profile.country_code.trim().toUpperCase(),
        contact_name: profile.contact_name.trim() || null,
        contact_email: profile.contact_email.trim() || null,
        tax_identifier: profile.tax_identifier.trim() || null,
        address: {
          city: profile.city.trim(),
          line1: profile.line1.trim(),
          postal_code: profile.postal_code.trim(),
        },
      });
      await refreshAccount(accountId.value);
    }, translate('billing.profileSaved'));
  }

  async function reviewCatalog(): Promise<void> {
    await perform(async () => {
      await commercialAccount.reviewCatalog(accountId.value);
      await refreshAccount(accountId.value);
    }, translate('billing.catalogReviewed'));
  }

  return {
    profile,
    profileError,
    resetProfile,
    applySavedProfile,
    saveProfile,
    reviewCatalog,
  };
}
