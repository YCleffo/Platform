import { onBeforeUnmount, onMounted, type ComputedRef } from 'vue';
import { onBeforeRouteLeave } from 'vue-router';

export interface UnsavedChangesGuardOptions {
  isDirty: ComputedRef<boolean>;
  t: (key: string) => string;
  onCancel: () => void;
}

export function useUnsavedChangesGuard(options: UnsavedChangesGuardOptions) {
  function isDiscardConfirmed(): boolean {
    return !options.isDirty.value || window.confirm(options.t('education.unsavedChangesConfirm'));
  }

  function handleCancel(): void {
    if (!isDiscardConfirmed()) return;
    options.onCancel();
  }

  function handleBeforeUnload(e: BeforeUnloadEvent): void {
    if (options.isDirty.value) {
      e.preventDefault();
      e.returnValue = '';
    }
  }

  onBeforeRouteLeave(() => isDiscardConfirmed());

  onMounted(() => {
    window.addEventListener('beforeunload', handleBeforeUnload);
  });

  onBeforeUnmount(() => {
    window.removeEventListener('beforeunload', handleBeforeUnload);
  });

  return { handleCancel };
}

export type UnsavedChangesGuard = ReturnType<typeof useUnsavedChangesGuard>;
