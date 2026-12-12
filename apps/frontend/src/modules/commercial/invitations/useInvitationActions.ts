import type { Ref, WatchSource } from 'vue';
import { commercialInvitation } from '@/core/api';
import type { CreateInvitationPayload } from '@/shared/types';
import { useAccountAction } from '../account/useAccountAction';

export function useInvitationActions(
  accountId: Ref<string>,
  onChanged: (assertCurrent: () => void) => Promise<void>,
  invalidateOn: WatchSource[] = [],
) {
  const { perform, ...sensitive } = useAccountAction(accountId, onChanged, invalidateOn);

  function create(payload: CreateInvitationPayload, idempotencyKey: string): Promise<boolean> {
    return perform((account) => commercialInvitation.create(account, payload, idempotencyKey));
  }

  function resend(invitationId: string): Promise<boolean> {
    return perform((account) => commercialInvitation.resend(account, invitationId));
  }

  function revoke(invitationId: string): Promise<boolean> {
    return perform((account) => commercialInvitation.revoke(account, invitationId));
  }

  return { create, resend, revoke, ...sensitive };
}
