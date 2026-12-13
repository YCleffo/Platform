import { isUuid } from '@/shared/api/guards';
import { computed, h, ref, watch, type Ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { AppIcon } from '@/shared/ui/icons';
import { useCopyTableValues } from '@/shared/ui/data/useCopyTableValues';
import type { CoreOperation, Resource } from './catalog';
import {
  availableBulkActions,
  enabledBulkKeys,
  readBulkPolicy,
  runBulkAction,
  type BulkActionPolicy,
  type BulkActionResult,
} from './bulkActions';

type Row = Record<string, unknown>;

interface SelectionContext {
  config: () => Resource;
  shown: Readonly<Ref<readonly Row[]>>;
  rowKey: (row: Row) => string;
  operation: (key: string) => CoreOperation | undefined;
  epoch: Readonly<Ref<number>>;
  canRead: Readonly<Ref<boolean>>;
  blocked: () => boolean;
  reload: () => Promise<void>;
}

export function useResourceBulkActions({
  config,
  shown,
  rowKey,
  operation,
  epoch,
  canRead,
  blocked,
  reload,
}: SelectionContext) {
  const { t } = useI18n();
  const auth = useAdminAuthStore();
  const toast = useToast();
  const copyTableValues = useCopyTableValues();
  const selecting = ref(false);
  const selectedRowKeys = ref<Array<string | number>>([]);
  const bulkPolicy = ref<BulkActionPolicy | null>(null);
  const bulkOpen = ref(false);
  const bulkResultOpen = ref(false);
  const bulkBusy = ref(false);
  const pendingBulk = ref<{ operation: CoreOperation; ids: string[] } | null>(null);
  const bulkResult = ref<BulkActionResult[]>([]);
  let bulkController: AbortController | null = null;
  let policyVersion = 0;
  const selectedRows = computed(() => {
    const keys = new Set(selectedRowKeys.value.map(String));
    return shown.value.filter((row) => keys.has(rowKey(row)));
  });
  const bulkResultCounts = computed(() => ({
    applied: bulkResult.value.filter(({ status }) => status === 'applied').length,
    rejected: bulkResult.value.filter(({ status }) => status === 'rejected').length,
    unknown: bulkResult.value.filter(({ status }) => status === 'unknown').length,
    skipped: bulkResult.value.filter(({ status }) => status === 'skipped').length,
  }));
  const bulkOptions = computed(() => {
    if (!bulkPolicy.value) return [];
    const enabled = enabledBulkKeys(config(), bulkPolicy.value);
    return availableBulkActions(config())
      .filter(({ key }) => enabled.includes(key))
      .flatMap((action) => {
        const field = copyField(action.key);
        const op = field ? undefined : operation(action.key);
        if (!field && !op) return [];
        const disabled = field
          ? selectedRows.value.some((row) => typeof row[field] !== 'string' || !row[field])
          : !selectedRows.value.every((row) => canApplyBulk(op!, row));
        return [
          {
            value: action.key,
            label: t(action.label),
            icon: () => h(AppIcon, { name: action.icon }),
            disabled,
            description: disabled ? t('dataTable.bulkIneligible') : undefined,
          },
        ];
      });
  });

  function copyField(action: string): 'id' | 'code' | undefined {
    if (action === 'copy.ids') return 'id';
    if (action === 'copy.codes') return 'code';
    return undefined;
  }

  function canApplyBulk(op: CoreOperation, row: Record<string, unknown>): boolean {
    const id = rowKey(row);
    return (
      isUuid(id) &&
      !op.blocked?.(row) &&
      (config().key !== 'accounts' || id !== auth.identity?.account.id) &&
      (config().key !== 'persons' || id !== auth.identity?.account.personId)
    );
  }

  async function setSelectionMode(active: boolean): Promise<void> {
    selecting.value = active;
    selectedRowKeys.value = [];
    bulkPolicy.value = null;
    const version = ++policyVersion;
    if (!active) return;
    try {
      const policy = await readBulkPolicy();
      if (version === policyVersion) bulkPolicy.value = policy;
    } catch (failure) {
      if (version === policyVersion) toast.error(resolveErrorMessage(failure));
    }
  }

  function canChoose(action: string): boolean {
    return (
      selecting.value &&
      !bulkBusy.value &&
      canRead.value &&
      !blocked() &&
      !!selectedRows.value.length &&
      bulkOptions.value.some((option) => option.value === action && !option.disabled)
    );
  }

  async function chooseBulk(action: string): Promise<void> {
    if (!canChoose(action)) return;
    const field = copyField(action);
    if (field) {
      await copyTableValues(selectedRows.value.map((row) => row[field]));
      return;
    }
    const op = operation(action);
    if (!op) return;
    pendingBulk.value = { operation: op, ids: selectedRows.value.map(rowKey) };
    bulkOpen.value = true;
  }

  // Revalidate the actual IDs before writing, even if the selection count has not changed.
  const planCurrent = computed(() => {
    const plan = pendingBulk.value;
    return Boolean(
      plan &&
      canChoose(plan.operation.key) &&
      plan.ids.length === selectedRows.value.length &&
      selectedRows.value.every((row, index) => rowKey(row) === plan.ids[index]),
    );
  });
  watch(planCurrent, (valid) => {
    if (!valid && !bulkBusy.value) bulkOpen.value = false;
  });

  async function applyBulk(): Promise<void> {
    const plan = pendingBulk.value;
    if (!plan || !bulkOpen.value || !planCurrent.value) return;
    const capturedEpoch = epoch.value;
    const path = config().path;
    const request = new AbortController();
    bulkController = request;
    bulkBusy.value = true;
    const current = () =>
      !request.signal.aborted && epoch.value === capturedEpoch && config().path === path;
    try {
      const results = await runBulkAction(
        plan.operation,
        plan.ids,
        request.signal,
        () => current() && canRead.value && Boolean(operation(plan.operation.key)),
      );
      if (!current()) return;
      bulkOpen.value = false;
      pendingBulk.value = null;
      bulkResult.value = results;
      bulkResultOpen.value = true;
      selectedRowKeys.value = [];
      void reload();
    } finally {
      if (bulkController === request) {
        bulkController = null;
        bulkBusy.value = false;
      }
    }
  }

  function resetBulk(): void {
    void setSelectionMode(false);
    bulkController?.abort();
    bulkController = null;
    bulkBusy.value = false;
    bulkOpen.value = false;
    pendingBulk.value = null;
    bulkResultOpen.value = false;
    bulkResult.value = [];
  }

  return {
    selecting,
    selectedRowKeys,
    selectedRows,
    bulkOpen,
    bulkResultOpen,
    bulkBusy,
    pendingBulk,
    bulkResult,
    bulkResultCounts,
    bulkOptions,
    setSelectionMode,
    chooseBulk,
    applyBulk,
    resetBulk,
  };
}
