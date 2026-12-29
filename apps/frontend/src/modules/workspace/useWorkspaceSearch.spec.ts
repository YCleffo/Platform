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

  it('shares a fresh page after a language change and discards stale translations', async () => {
    const pinia = createPinia();
    setActivePinia(pinia);
    useOperationsCenter().setOrganizationId('org-1');
    const previous = i18n.global.locale.value;
    const full = mountSearch(pinia);
    const spotlight = mountSearch(pinia);
    const stale = deferredPage();
    vi.mocked(workspaceApi.search)
      .mockReturnValueOnce(stale.result)
      .mockResolvedValueOnce(page('fresh'));
    try {
      const intent = { q: 'drive', offset: 40 };
      full.controller.search(intent, true);
      spotlight.controller.search(intent, true);
      const oldSignal = vi.mocked(workspaceApi.search).mock.calls[0]?.[1];
      i18n.global.locale.value = previous === 'ru' ? 'en' : 'ru';
      expect(oldSignal?.aborted).toBe(true);
      stale.resolve(page('stale'));
      await flushPromises();
      expect(workspaceApi.search).toHaveBeenCalledTimes(2);
      expect(vi.mocked(workspaceApi.search).mock.lastCall?.[0]).toMatchObject(intent);
      expect(full.controller.response.value?.query).toBe('fresh');
      expect(spotlight.controller.response.value?.query).toBe('fresh');
    } finally {
      full.wrapper.unmount();
      spotlight.wrapper.unmount();
      i18n.global.locale.value = previous;
    }
  });

  it('restarts in the new organization on its first page and ignores the old response', async () => {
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
      controller.search({ q: 'algebra', offset: 80 }, true);
      const oldSignal = vi.mocked(workspaceApi.search).mock.calls[0]?.[1];
      operations.setOrganizationId('org-2');
      expect(oldSignal?.aborted).toBe(true);
      expect(controller.response.value).toBeNull();
      stale.resolve(page('stale'));
      await flushPromises();
      expect(workspaceApi.search).toHaveBeenCalledTimes(2);
      expect(vi.mocked(workspaceApi.search).mock.lastCall?.[0]).toMatchObject({
        organizationId: 'org-2',
        offset: 0,
      });
      expect(controller.offset.value).toBe(0);
      expect(controller.response.value?.query).toBe('fresh');
    } finally {
      wrapper.unmount();
    }
  });

  it('continues the first search when the workspace context supplies an organization', async () => {
    const pinia = createPinia();
    setActivePinia(pinia);
    const operations = useOperationsCenter();
    const ensure = vi.spyOn(operations, 'ensureOrganization').mockImplementation(async () => {
      operations.setOrganizationId('org-1');
      return 'org-1';
    });
    const { controller, wrapper } = mountSearch(pinia);
    vi.mocked(workspaceApi.search).mockResolvedValueOnce(page('algebra'));
    try {
      controller.search({ q: 'algebra' }, true);
      await flushPromises();
      expect(ensure).toHaveBeenCalledOnce();
      expect(workspaceApi.search).toHaveBeenCalledOnce();
      expect(controller.response.value?.query).toBe('algebra');
    } finally {
      wrapper.unmount();
      ensure.mockRestore();
    }
  });
});
