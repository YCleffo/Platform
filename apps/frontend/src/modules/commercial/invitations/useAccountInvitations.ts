import type { Ref } from 'vue';
import { commercialInvitation } from '@/core/api';
import { useCommercialPage } from '@/core/account/useCommercialPage';

export function useAccountInvitations(accountId: Ref<string>, enabled: Ref<boolean>) {
  const { items: invitations, ...state } = useCommercialPage(
    (limit, offset, signal) => commercialInvitation.list(accountId.value, limit, offset, signal),
    { accountId, enabled },
  );
  return { invitations, ...state };
}
