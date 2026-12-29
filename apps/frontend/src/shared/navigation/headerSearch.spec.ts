import { mount } from '@vue/test-utils';
import { h, nextTick, ref } from 'vue';
import { describe, expect, it, vi } from 'vitest';
import { provideHeaderSearch, useHeaderSearch, type HeaderSearch } from './headerSearch';

describe('header page search', () => {
  it('focuses a lazy global field only on explicit activation and cancels pending focus on a new route', async () => {
    const route = ref({ path: '/search', name: 'search' });
    let scope!: HeaderSearch;
    const wrapper = mount({
      setup() {
        provideHeaderSearch(
          {
            get path() {
              return route.value.path;
            },
            get name() {
              return route.value.name;
            },
          },
          () => true,
          () => true,
        );
        return () =>
          h({
            setup() {
              scope = useHeaderSearch()!;
              return () => null;
            },
          });
      },
    });
    const field = { mode: 'global' as const, query: () => '', focus: vi.fn(), clear: vi.fn() };
    const unregister = scope.register(field);
    await nextTick();
    expect(field.focus).not.toHaveBeenCalled();
    unregister();
    scope.open();
    const remove = scope.register(field);
    await nextTick();
    expect(field.focus).toHaveBeenCalledOnce();
    remove();
    scope.open();
    route.value = { path: '/drive', name: 'drive' };
    route.value = { path: '/search', name: 'search' };
    scope.register(field);
    await nextTick();
    expect(field.focus).toHaveBeenCalledOnce();
    wrapper.unmount();
  });

  it('retires an outgoing field and keeps focus with its replacement', async () => {
    const route = ref({ path: '/items', name: 'items' });
    const authenticated = ref(false);
    const compact = ref(false);
    const query = ref(' old ');
    let scope!: HeaderSearch;
    let panel!: ReturnType<typeof provideHeaderSearch>;
    const Page = {
      setup() {
        scope = useHeaderSearch()!;
        return () => null;
      },
    };
    const wrapper = mount({
      setup() {
        panel = provideHeaderSearch(
          {
            get path() {
              return route.value.path;
            },
            get name() {
              return route.value.name;
            },
          },
          () => authenticated.value,
          () => compact.value,
        );
        return () => h(Page);
      },
    });
    const oldField = {
      mode: 'local' as const,
      query: () => query.value,
      focus: vi.fn(),
      clear: vi.fn(),
    };
    const nextField = {
      mode: 'global' as const,
      query: () => 'new',
      focus: vi.fn(),
      clear: vi.fn(),
    };
    try {
      const removeOld = scope.register(oldField);
      expect(scope.destination.value).toBeUndefined();
      authenticated.value = true;
      expect(scope.destination.value).toEqual({ name: 'search', query: { q: 'old' } });
      query.value = '   ';
      expect(scope.destination.value).toBeUndefined();
      query.value = ' old ';
      scope.open();
      expect(panel.opened.value).toBe(false);
      expect(oldField.focus).toHaveBeenCalledExactlyOnceWith(false);
      compact.value = true;
      await nextTick();
      scope.open();
      expect(panel.opened.value).toBe(true);
      route.value = { path: '/groups/second/items', name: 'items' };
      expect(scope.field.value).toBe(oldField);
      expect(oldField.clear).toHaveBeenCalledOnce();
      expect(panel.opened.value).toBe(false);
      route.value = { path: '/search', name: 'search' };
      expect(scope.field.value).toBeUndefined();
      expect(scope.destination.value).toBeUndefined();
      expect(panel.opened.value).toBe(false);

      scope.register(nextField);
      removeOld();
      scope.open();
      await nextTick();
      expect(panel.opened.value).toBe(true);
      expect(scope.destination.value).toBeUndefined();
      expect(oldField.focus).toHaveBeenCalledOnce();
      expect(nextField.focus).toHaveBeenCalledOnce();

      panel.close();
      expect(nextField.clear).not.toHaveBeenCalled();
    } finally {
      wrapper.unmount();
    }
  });
});
