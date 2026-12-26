import { computed, ref, watch, type ComputedRef } from 'vue';
import type { SellerProfile } from '@/shared/types';

export const fields = ['name', 'inn', 'ogrn', 'address', 'email', 'phone', 'website'] as const;

export function useMerchantProfile(
  selected: ComputedRef<{ seller: SellerProfile | null } | undefined>,
) {
  const seller = ref<SellerProfile>({
    name: '',
    inn: '',
    ogrn: '',
    address: '',
    email: '',
    phone: '',
    website: '',
  });
  const confirmed = ref(false);
  const sellerDirty = computed(() =>
    fields.some((field) => seller.value[field] !== (selected.value?.seller?.[field] ?? '')),
  );
  const sellerValid = computed(
    () => confirmed.value && fields.every((field) => seller.value[field].trim()),
  );
  watch(
    selected,
    (item) => {
      confirmed.value = false;
      for (const field of fields) seller.value[field] = item?.seller?.[field] ?? '';
    },
    { immediate: true, flush: 'sync' },
  );
  return { seller, confirmed, sellerDirty, sellerValid };
}
