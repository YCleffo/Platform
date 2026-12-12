import type { Ref, WatchSource } from 'vue';
import { sessionEpoch } from '@/core/auth/session';
import { useSensitiveAction } from '@/shared/composables/useSensitiveAction';

export function useAccountAction(
  accountId: Ref<string>,
  onChanged: (assertCurrent: () => void) => Promise<void>,
  invalidateOn: WatchSource[],
) {
  const sensitive = useSensitiveAction([accountId, sessionEpoch, ...invalidateOn]);

  function perform(action: (account: string) => Promise<unknown>): Promise<boolean> {
    const account = accountId.value;
    return sensitive.run(async (assertCurrent) => {
      await action(account);
      assertCurrent();
      await onChanged(assertCurrent);
    });
  }

  return { ...sensitive, perform };
}
