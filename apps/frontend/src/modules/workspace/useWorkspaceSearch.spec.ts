import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { workspaceApi, type WorkspaceSearchResponse } from '@/shared/api/workspaceApi';
import { i18n } from '@/shared/i18n';
import { useOperationsCenter } from './useOperationsCenter';
import { useWorkspaceSearch } from './useWorkspaceSearch';

vi.mock('@/shared/api/workspaceApi', () => ({
  workspaceApi: { search: vi.fn() },
}));

function deferredPage() {
  let resolve!: (page: WorkspaceSearchResponse) => void;
  const result = new Promise<WorkspaceSearchResponse>((resolvePage) => (resolve = resolvePage));
  return { result, resolve };
}

function mountSearch(pinia: ReturnType<typeof createPinia>) {
  let controller!: ReturnType<typeof useWorkspaceSearch>;
  const wrapper = mount(
    {
      setup() {
        controller = useWorkspaceSearch();
        return () => null;
      },
    },
    { global: { plugins: [pinia, i18n] } },
  );
  return { controller, wrapper };
}

const page = (query: string): WorkspaceSearchResponse => ({
  query,
  category: 'all',
  total: 0,
  items: [],
  facets: {},
});

afterEach(() => {
  vi.useRealTimers();
  vi.mocked(workspaceApi.search).mockReset();
});

describe('shared workspace search', () => {
  it('debounces both surfaces and shares a single scoped request without cancelling the other subscriber', async () => {
    vi.useFakeTimers();
    const pinia = createPinia();
    setActivePinia(pinia);
    useOperationsCenter().setOrganizationId('org-1');
    const { controller: fullPage, wrapper: pageWrapper } = mountSearch(pinia);
    const { controller: spotlight, wrapper: spotlightWrapper } = mountSearch(pinia);
    const pending = deferredPage();
    vi.mocked(workspaceApi.search).mockReturnValueOnce(pending.result);
    try {
      fullPage.search({ q: 'a' });
      fullPage.search({ q: ' algebra ', category: 'all', scope: 'current_org', offset: 0 });
      spotlight.search({ q: 'algebra' });
      await vi.advanceTimersByTimeAsync(199);
      expect(workspaceApi.search).not.toHaveBeenCalled();
      await vi.advanceTimersByTimeAsync(1);
      expect(workspaceApi.search).toHaveBeenCalledOnce();
      const [query, signal] = vi.mocked(workspaceApi.search).mock.calls[0]!;
      expect(query).toMatchObject({ q: 'algebra', organizationId: 'org-1' });
      fullPage.reset();
      expect(signal?.aborted).toBe(false);
      pending.resolve(page('algebra'));
      await flushPromises();
      expect(fullPage.response.value).toBeNull();
      expect(spotlight.response.value?.query).toBe('algebra');
    } finally {
      pageWrapper.unmount();
      spotlightWrapper.unmount();
    }
  });

  it('clears and aborts a previous organization search, ignoring a late resolved response', async () => {
    const pinia = createPinia();
    setActivePinia(pinia);
    const operations = useOperationsCenter();
    operations.setOrganizationId('org-1');
    const { controller, wrapper } = mountSearch(pinia);
    const stale = deferredPage();
    vi.mocked(workspaceApi.search)
      .mockReturnValueOnce(stale.result)
      .mockResolvedValueOnce(page('fresh'));
    try {
      controller.search({ q: 'algebra' }, true);
      const oldSignal = vi.mocked(workspaceApi.search).mock.calls[0]?.[1];
      operations.setOrganizationId('org-2');
      expect(oldSignal?.aborted).toBe(true);
      expect(controller.response.value).toBeNull();
      controller.search({ q: 'algebra' }, true);
      stale.resolve(page('stale'));
      await flushPromises();
      expect(workspaceApi.search).toHaveBeenCalledTimes(2);
      expect(vi.mocked(workspaceApi.search).mock.lastCall?.[0].organizationId).toBe('org-2');
      expect(controller.response.value?.query).toBe('fresh');
    } finally {
      wrapper.unmount();
    }
  });
});
