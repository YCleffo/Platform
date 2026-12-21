import {
  computed,
  inject,
  onBeforeUnmount,
  provide,
  shallowRef,
  watch,
  type InjectionKey,
} from 'vue';
import type { BottomNavItem } from '@/shared/ui/navigation/AppBottomNav.vue';

export const maxBottomPages = 5;

function parseOrder(raw: string | null): string[] {
  if (!raw) return [];
  try {
    const names: unknown = JSON.parse(raw);
    if (!Array.isArray(names) || names.length > maxBottomPages) return [];
    return [...new Set(names.filter((name): name is string => typeof name === 'string'))];
  } catch {
    return [];
  }
}

function createBottomNavigation(
  owner: () => string,
  primary: () => BottomNavItem[],
  additional: () => BottomNavItem[],
  sectionDefaults: () => string[] = () => [],
) {
  const storageKey = computed(() => `platform.bottomNav.v1.${owner()}`);
  const order = shallowRef<string[]>([]);
  const saved = shallowRef(true);
  watch(
    storageKey,
    (key) => {
      try {
        order.value = parseOrder(localStorage.getItem(key));
        saved.value = true;
      } catch {
        order.value = [];
        saved.value = false;
      }
    },
    { immediate: true, flush: 'sync' },
  );
  function receive(event: StorageEvent) {
    if (event.key !== storageKey.value && event.key !== null) return;
    order.value = parseOrder(event.newValue);
  }
  window.addEventListener('storage', receive);
  onBeforeUnmount(() => window.removeEventListener('storage', receive));

  // Resolve identifiers against current permissions, translated labels and contextual targets.
  // Never store URLs, route params (including the selected child) or permission decisions.
  const pages = computed(() => {
    const byName = new Map<string, BottomNavItem>();
    if (!primary().length) return byName;
    for (const item of [...primary(), ...additional()]) {
      if (!byName.has(item.routeName)) byName.set(item.routeName, item);
    }
    return byName;
  });
  const resolve = (names: string[]) =>
    [...new Set(names)]
      .map((name) => pages.value.get(name))
      .filter((page): page is BottomNavItem => !!page)
      .slice(0, maxBottomPages);
  const items = computed(() => {
    const selected = resolve(order.value);
    if (selected.length) return selected;
    const contextual = resolve(sectionDefaults());
    return contextual.length ? contextual : primary().slice(0, maxBottomPages);
  });
  const names = computed(() => items.value.map((item) => item.routeName));
  const available = computed(() =>
    [...pages.value.values()].filter((page) => !names.value.includes(page.routeName)),
  );
  const customized = computed(() => order.value.length > 0);

  function save(next: string[] | null) {
    const valid = next ? resolve(next).map((item) => item.routeName) : [];
    if (next && (!valid.length || valid.length !== next.length)) return;
    order.value = valid;
    try {
      if (next) localStorage.setItem(storageKey.value, JSON.stringify(valid));
      else localStorage.removeItem(storageKey.value);
      saved.value = true;
    } catch {
      saved.value = false;
    }
  }
  return { items, names, available, customized, saved, save };
}

const bottomNavigationKey: InjectionKey<ReturnType<typeof createBottomNavigation>> =
  Symbol('bottomNavigation');
export function provideBottomNavigation(...args: Parameters<typeof createBottomNavigation>) {
  const navigation = createBottomNavigation(...args);
  provide(bottomNavigationKey, navigation);
  return navigation;
}

export function useBottomNavigation() {
  const navigation = inject(bottomNavigationKey);
  if (!navigation) throw new Error('Bottom navigation requires AppWorkspaceShell');
  return navigation;
}
