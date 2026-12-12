import { coreConfiguration, isObject, type ConfigValue } from '@/shared/api/core/configuration';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { ApiError } from '@/shared/api/errors';
import { coreOperations, type Resource } from './catalog';
import { operationPath, type Operation } from './form';

export const bulkActionsSetting = 'admin.tables.bulk-actions';
export type BulkActionPolicy = Record<string, string[]>;

const copyId = { key: 'copy.ids', label: 'dataTable.copyIds', icon: 'copy' };
const copyCode = { key: 'copy.codes', label: 'dataTable.copyCodes', icon: 'copy' };
const mutations = [
  'account.approve',
  'account.enable',
  'account.disable',
  'account.archive',
  'person.archive',
];

export function availableBulkActions(resource: Resource) {
  return [
    copyId,
    ...(resource.columns.includes('code') ? [copyCode] : []),
    ...coreOperations.filter(
      (op) => mutations.includes(op.key) && resource.actions.includes(op.key),
    ),
  ];
}

export function enabledBulkKeys(resource: Resource, policy: BulkActionPolicy): string[] {
  const configured = Object.hasOwn(policy, resource.key) ? policy[resource.key] : undefined;
  return availableBulkActions(resource)
    .map((action) => action.key)
    .filter((key) => (configured ? configured.includes(key) : !key.endsWith('.archive')));
}

export function decodeBulkPolicy(value: ConfigValue | undefined): BulkActionPolicy {
  if (value === undefined) return {};
  if (!isObject(value)) throw new TypeError('Invalid bulk actions configuration');
  return Object.fromEntries(
    Object.entries(value).map(([key, actions]) => {
      if (!Array.isArray(actions) || !actions.every((action) => typeof action === 'string'))
        throw new TypeError('Invalid bulk actions configuration');
      return [key, actions];
    }),
  );
}

export async function readBulkPolicy(): Promise<BulkActionPolicy> {
  return decodeBulkPolicy((await coreConfiguration.publicSettings())[bulkActionsSetting]);
}

export interface BulkActionResult {
  id: string;
  status: 'applied' | 'rejected' | 'unknown' | 'skipped';
  error?: unknown;
}

export async function runBulkAction(
  operation: Operation,
  ids: readonly string[],
  signal: AbortSignal,
  canContinue: () => boolean,
): Promise<BulkActionResult[]> {
  const results: BulkActionResult[] = [];
  for (const id of ids) {
    if (signal.aborted || !canContinue()) break;
    const path = operationPath(operation, { id }, {});
    try {
      await coreAdminHttp.request(path, {
        method: operation.method,
        body: {},
        retryTransient: false,
        signal: AbortSignal.any([signal, AbortSignal.timeout(15000)]),
      });
      results.push({ id, status: 'applied' });
    } catch (error) {
      const rejected = error instanceof ApiError && error.status < 500;
      results.push({ id, status: rejected ? 'rejected' : 'unknown', error });
      if (!rejected || [401, 429].includes(error.status)) break;
    }
  }
  return [
    ...results,
    ...ids.slice(results.length).map((id) => ({ id, status: 'skipped' as const })),
  ];
}
