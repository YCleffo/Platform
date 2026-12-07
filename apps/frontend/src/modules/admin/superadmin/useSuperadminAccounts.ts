import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { platformAdminApi, type PlatformAccountSummary } from '@/shared/api/core/platformAdmin';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useAdminOperation } from '../useAdminOperation';
import type { ModerationAction } from './types';
import { useSuperadminList } from './useSuperadminList';

export function useSuperadminAccounts() {
  const { t } = useI18n();
  const toast = useToast();
  const mutation = useAdminOperation();
  const {
    items: accounts,
    loading,
    error,
    load,
  } = useSuperadminList(() => platformAdminApi.listAccounts());

  const saving = ref(false);
  const showModerateModal = ref(false);
  const moderatingAccount = ref<PlatformAccountSummary | null>(null);
  const moderationAction = ref<ModerationAction>('approve');
  const moderationReason = ref('');

  function openModerationModal(account: PlatformAccountSummary, action: ModerationAction): void {
    moderatingAccount.value = account;
    moderationAction.value = action;
    moderationReason.value = '';
    showModerateModal.value = true;
  }

  async function moderateAccount(): Promise<void> {
    const account = moderatingAccount.value;
    if (!account) return;

    const op = mutation.begin();
    saving.value = true;
    try {
      const updated = await platformAdminApi.moderateAccount(account.id, {
        action: moderationAction.value,
        reason: moderationReason.value.trim() || undefined,
      });
      if (!mutation.current(op)) return;
      accounts.value = accounts.value.map((item) => (item.id === updated.id ? updated : item));
      showModerateModal.value = false;
      toast.success(t('platformAdmin.statusUpdated'));
    } catch (caught) {
      if (!mutation.current(op)) return;
      toast.error(resolveErrorMessage(caught));
    } finally {
      if (mutation.current(op)) saving.value = false;
    }
  }

  return {
    accounts,
    loading,
    error,
    load,
    saving,
    showModerateModal,
    moderatingAccount,
    moderationReason,
    openModerationModal,
    moderateAccount,
  };
}
