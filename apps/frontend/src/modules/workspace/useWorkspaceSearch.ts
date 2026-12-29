import { onScopeDispose, ref, shallowRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import {
  workspaceApi,
  type WorkspaceSearchResponse,
  type WorkspaceSearchScope,
} from '@/shared/api/workspaceApi';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useOperationsCenter } from './useOperationsCenter';

export const WORKSPACE_SEARCH_PAGE_SIZE = 40;
const SEARCH_DELAY_MS = 200;

interface SearchQuery {
  q: string;
  category?: string;
  scope?: WorkspaceSearchScope;
  offset?: number;
}

interface SharedRequest {
  controller: AbortController;
  result: Promise<WorkspaceSearchResponse>;
  subscribers: Set<AbortSignal>;
  start: () => void;
}

const inFlight = new Map<string, SharedRequest>();

async function fetchPage(
  query: SearchQuery,
  organizationId: string,
  epoch: number,
  locale: string,
  signal: AbortSignal,
  immediate: boolean,
): Promise<WorkspaceSearchResponse> {
  const params = {
    q: query.q.trim(),
    category: query.category ?? 'all',
    scope: query.scope ?? 'current_org',
    offset: query.offset ?? 0,
    limit: WORKSPACE_SEARCH_PAGE_SIZE,
    organizationId,
  };
  const key = JSON.stringify([epoch, locale, params]);
  signal.throwIfAborted();
  let shared = inFlight.get(key);
  if (!shared) {
    const controller = new AbortController();
    let timer: ReturnType<typeof setTimeout> | undefined;
    let started = false;
    let start!: () => void;
    const result = new Promise<WorkspaceSearchResponse>((resolve, reject) => {
      start = () => {
        if (started || controller.signal.aborted) return;
        if (timer !== undefined) clearTimeout(timer);
        timer = undefined;
        started = true;
        void workspaceApi.search(params, controller.signal).then(resolve, reject);
      };
      controller.signal.addEventListener(
        'abort',
        () => {
          if (timer !== undefined) clearTimeout(timer);
          reject(controller.signal.reason);
        },
        { once: true },
      );
      if (!immediate) timer = setTimeout(start, SEARCH_DELAY_MS);
    }).finally(() => {
      if (inFlight.get(key)?.controller === controller) inFlight.delete(key);
    });
    shared = { controller, result, subscribers: new Set(), start };
    inFlight.set(key, shared);
  }
  const entry = shared;
  entry.subscribers.add(signal);

  function unsubscribe(): void {
    entry.subscribers.delete(signal);
    if (entry.subscribers.size === 0 && inFlight.get(key) === entry) {
      inFlight.delete(key);
      entry.controller.abort();
    }
  }

  signal.addEventListener('abort', unsubscribe, { once: true });
  try {
    if (immediate) entry.start();
    return await entry.result;
  } finally {
    unsubscribe();
    signal.removeEventListener('abort', unsubscribe);
  }
}

export function useWorkspaceSearch() {
  const { t, locale } = useI18n();
  const operations = useOperationsCenter();
  const response = shallowRef<WorkspaceSearchResponse | null>(null);
  const error = ref('');
  const loading = ref(false);
  const offset = ref(0);
  let intent: SearchQuery | undefined;
  let controller: AbortController | undefined;
  let bootstrap: AbortController | undefined;

  function cancel(): void {
    controller?.abort();
    controller = undefined;
    bootstrap = undefined;
    response.value = null;
    error.value = '';
    loading.value = false;
  }

  function reset(): void {
    intent = undefined;
    offset.value = 0;
    cancel();
  }

  function search(query: SearchQuery, immediate = false): void {
    cancel();
    intent = query;
    offset.value = query.offset ?? 0;
    const current = new AbortController();
    controller = current;
    const epoch = coreAdminSessionEpoch.value;
    const isCurrent = () =>
      controller === current && !current.signal.aborted && coreAdminSessionEpoch.value === epoch;
    loading.value = true;

    async function run(): Promise<void> {
      try {
        let organization = operations.organizationId;
        if (!organization) {
          bootstrap = current;
          try {
            organization = await operations.ensureOrganization();
          } finally {
            if (bootstrap === current) bootstrap = undefined;
          }
        }
        if (!isCurrent()) return;
        if (!organization) {
          error.value = t('workspace.noOrganization');
          return;
        }
        const result = await fetchPage(
          query,
          organization,
          epoch,
          locale.value,
          current.signal,
          immediate,
        );
        if (isCurrent() && operations.organizationId === organization) response.value = result;
      } catch (caught) {
        if (isCurrent()) error.value = resolveErrorMessage(caught);
      } finally {
        if (isCurrent()) loading.value = false;
      }
    }

    void run();
  }

  watch(
    () => operations.organizationId,
    (organization, previous) => {
      if (!previous && organization && bootstrap) return;
      if (organization && intent) search({ ...intent, offset: 0 }, true);
      else {
        offset.value = 0;
        cancel();
      }
    },
    { flush: 'sync' },
  );
  // Search labels come from the server in the request language.
  watch(
    locale,
    () => {
      if (intent) search(intent, true);
    },
    { flush: 'sync' },
  );
  watch(coreAdminSessionEpoch, reset, { flush: 'sync' });
  onScopeDispose(reset);

  return { response, error, loading, offset, search, reset };
}
