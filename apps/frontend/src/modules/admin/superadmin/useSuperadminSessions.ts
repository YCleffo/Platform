import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { platformAdminApi, type PlatformSuspiciousSession } from '@/shared/api/core/platformAdmin';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useAdminOperation } from '../useAdminOperation';
import { useSuperadminList } from './useSuperadminList';

export function useSuperadminSessions() {
  const { t } = useI18n();
  const toast = useToast();
  const mutation = useAdminOperation();
  const {
    items: sessions,
    loading,
    error,
    load,
  } = useSuperadminList(() => platformAdminApi.listSuspiciousSessions());

  const saving = ref(false);

  async function revoke(session: PlatformSuspiciousSession): Promise<void> {
    const op = mutation.begin();
    saving.value = true;
    try {
      await platformAdminApi.revokeSession(session.id);
      if (!mutation.current(op)) return;
      sessions.value = sessions.value.filter((item) => item.id !== session.id);
      toast.success(t('platformAdmin.sessionRevoked'));
    } catch (caught) {
      if (!mutation.current(op)) return;
      toast.error(resolveErrorMessage(caught));
    } finally {
      if (mutation.current(op)) saving.value = false;
    }
  }

  return { sessions, loading, error, load, saving, revoke };
}
