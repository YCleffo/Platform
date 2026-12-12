import { computed, onScopeDispose, ref, shallowRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import {
  isConfirmationRequiredError,
  type ExecuteWorkspaceActionPayload,
} from '@/shared/api/workspaceApi';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useOperationsCenter } from './useOperationsCenter';

interface WorkspaceAction {
  payload: Omit<ExecuteWorkspaceActionPayload, 'confirmed'>;
  title?: string;
  description?: string;
  danger?: boolean;
}

export function useWorkspaceAction(onSuccess: () => void) {
  const { t } = useI18n();
  const operations = useOperationsCenter();
  const toast = useToast();
  const busy = ref(false);
  const pending = shallowRef<WorkspaceAction | null>(null);
  let scope = 0;

  const confirmation = computed(() => ({
    modelValue: pending.value !== null,
    title: pending.value?.title ?? t('workspace.cmdConfirmTitle'),
    description: pending.value?.description ?? t('workspace.cmdConfirmDesc'),
    confirmLabel: t('common.confirm'),
    busy: busy.value,
    danger: pending.value?.danger ?? false,
  }));

  function clearScope(): void {
    scope += 1;
    pending.value = null;
    busy.value = false;
  }

  watch([() => operations.organizationId, coreAdminSessionEpoch], clearScope, { flush: 'sync' });
  onScopeDispose(clearScope);

  async function execute(action: WorkspaceAction, confirmed: boolean): Promise<void> {
    const requestScope = scope;
    busy.value = true;
    try {
      await operations.executeAction({ ...action.payload, confirmed });
      if (requestScope !== scope) return;
      toast.success(t('workspace.cmdExecuted'));
      onSuccess();
    } catch (error) {
      if (requestScope !== scope) return;
      if (!confirmed && isConfirmationRequiredError(error)) {
        pending.value = action;
      } else {
        toast.error(resolveErrorMessage(error));
      }
    } finally {
      if (requestScope === scope) {
        busy.value = false;
        if (confirmed) pending.value = null;
      }
    }
  }

  async function run(action: WorkspaceAction): Promise<void> {
    if (busy.value || pending.value) return;
    const scopedAction: WorkspaceAction = {
      ...action,
      payload: {
        ...action.payload,
        organizationId: action.payload.organizationId ?? operations.organizationId ?? undefined,
      },
    };
    if (scopedAction.danger) {
      pending.value = scopedAction;
      return;
    }
    await execute(scopedAction, false);
  }

  async function confirm(): Promise<void> {
    if (pending.value && !busy.value) await execute(pending.value, true);
  }

  function dismiss(open: boolean): void {
    if (!open && !busy.value) pending.value = null;
  }

  return { run, confirmation, confirm, dismiss };
}
