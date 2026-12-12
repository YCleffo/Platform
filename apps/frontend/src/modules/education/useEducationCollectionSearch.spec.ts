import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, nextTick } from 'vue';
import { createMemoryHistory, createRouter } from 'vue-router';
import { useEducationCollectionSearch } from './useEducationCollectionSearch';

const view = defineComponent(() => () => null);

async function setup() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/people', component: view },
      { path: '/homework', component: view },
    ],
  });
  await router.push('/people?tab=groups&offset=50&search=old');
  const state: { search?: ReturnType<typeof useEducationCollectionSearch> } = {};
  const wrapper = mount(
    defineComponent(() => {
      state.search = useEducationCollectionSearch();
      return () => null;
    }),
    { global: { plugins: [router] } },
  );
  return { router, draft: state.search!, unmount: () => wrapper.unmount() };
}

afterEach(() => vi.useRealTimers());

describe('URL-backed Education search', () => {
  it('keeps active filters and resets the page when the trimmed query is applied', async () => {
    vi.useFakeTimers();
    const { router, draft, unmount } = await setup();
    try {
      expect(draft.search.value).toBe('old');
      expect(draft.offset.value).toBe(50);
      draft.search.value = '    new school   ';
      await nextTick();
      expect(router.currentRoute.value.query.search).toBe('old');
      await vi.advanceTimersByTimeAsync(300);
      await flushPromises();
      expect(router.currentRoute.value.query).toEqual({ tab: 'groups', search: 'new school' });
      expect(draft.search.value).toBe('new school');
      expect(draft.offset.value).toBe(0);
    } finally {
      unmount();
    }
  });

  it('does not write a queued search from the outgoing route into a different table', async () => {
    vi.useFakeTimers();
    const { router, draft, unmount } = await setup();
    try {
      draft.search.value = 'pending';
      await nextTick();
      await router.push('/homework?status=PUBLISHED');
      await vi.advanceTimersByTimeAsync(300);
      await flushPromises();
      expect(router.currentRoute.value.fullPath).toBe('/homework?status=PUBLISHED');
    } finally {
      unmount();
    }
  });
});
