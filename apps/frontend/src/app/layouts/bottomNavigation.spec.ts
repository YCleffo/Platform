import { mount } from '@vue/test-utils';
import { defineComponent, shallowRef } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { LayoutGrid } from '@/shared/ui/icons';
import { provideBottomNavigation } from './bottomNavigation';

const page = (routeName: string, to?: string) => ({
  routeName,
  label: routeName,
  icon: LayoutGrid,
  to,
});
const owner = 'admin.one';
const key = 'platform.bottomNav.v1.' + owner;
const cleanup: (() => void)[] = [];

function setup() {
  const identity = shallowRef(owner);
  const defaults = shallowRef<string[]>([]);
  const pages = shallowRef([page('drive'), page('people'), page('roles'), page('chat')]);
  const primary = shallowRef([page('home'), page('settings')]);
  let bar!: ReturnType<typeof provideBottomNavigation>;
  const wrapper = mount(
    defineComponent({
      setup() {
        bar = provideBottomNavigation(
          () => identity.value,
          () => primary.value,
          () => pages.value,
          () => defaults.value,
        );
        return () => null;
      },
    }),
  );
  cleanup.push(() => wrapper.unmount());
  return { bar, identity, pages, primary, defaults };
}

afterEach(() => {
  cleanup.splice(0).forEach((stop) => stop());
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  localStorage.removeItem(key);
});

describe('workspace bottom pages', () => {
  it('uses permitted section shortcuts unless the user pinned pages in the shared menu', () => {
    const { bar, defaults, pages, primary } = setup();
    defaults.value = ['people', 'chat', 'forbidden'];
    expect(bar.names.value).toEqual(['people', 'chat']);
    expect(bar.available.value.map((item) => item.routeName)).toContain('settings');
    bar.save(['drive', 'settings']);
    defaults.value = ['roles'];
    expect(bar.names.value).toEqual(['drive', 'settings']);
    bar.save(null);
    expect(bar.names.value).toEqual(['roles']);
    pages.value = [];
    expect(bar.names.value).toEqual(['home', 'settings']);
    primary.value = [];
    expect(bar.names.value).toEqual([]);
  });

  it('hides saved pages and suggestions when membership is lost', () => {
    const { bar, primary } = setup();
    bar.save(['people']);
    primary.value = [];
    expect(bar.names.value).toEqual([]);
    expect(bar.available.value).toEqual([]);
  });

  it('persists only ids and resolves links against current permission and context', () => {
    const { bar, pages, identity } = setup();
    pages.value = [page('diary', '/diary?child=one')];
    bar.save(['diary', 'home']);
    expect(localStorage.getItem(key)).toBe('["diary","home"]');
    pages.value = [page('diary', '/diary?child=two')];
    expect(bar.items.value[0]?.to).toBe('/diary?child=two');
    pages.value = [];
    expect(bar.names.value).toEqual(['home']);
    pages.value = [page('diary')];
    identity.value = 'admin.two';
    expect(bar.names.value).toEqual(['home', 'settings']);
    identity.value = 'teacher.one';
    expect(bar.names.value).toEqual(['home', 'settings']);
    identity.value = owner;
    expect(bar.names.value).toEqual(['diary', 'home']);
    bar.save(null);
    expect(localStorage.getItem(key)).toBeNull();
    expect(bar.names.value).toEqual(['home', 'settings']);
  });

  it('rejects duplicate, unknown, empty or oversized changes and follows other tabs', () => {
    localStorage.setItem(key, '{');
    const { bar } = setup();
    expect(bar.names.value).toEqual(['home', 'settings']);
    bar.save(['drive']);
    for (const invalid of [
      [],
      ['people', 'people'],
      ['other'],
      ['home', 'settings', 'drive', 'people', 'roles', 'chat'],
    ]) {
      bar.save(invalid);
      expect(bar.names.value).toEqual(['drive']);
    }
    window.dispatchEvent(
      new StorageEvent('storage', { key, newValue: '["roles","missing","roles","settings"]' }),
    );
    expect(bar.names.value).toEqual(['roles', 'settings']);
    window.dispatchEvent(new StorageEvent('storage', { key, newValue: null }));
    expect(bar.names.value).toEqual(['home', 'settings']);
  });

  it('keeps changes in the open shell when browser storage is unavailable', () => {
    vi.stubGlobal('localStorage', {
      getItem: () => null,
      setItem() {
        throw new DOMException('Blocked', 'SecurityError');
      },
    });
    const { bar } = setup();
    bar.save(['drive']);
    expect(bar.saved.value).toBe(false);
    expect(bar.names.value).toEqual(['drive']);
  });
});
