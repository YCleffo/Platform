import {
  computed,
  inject,
  nextTick,
  provide,
  ref,
  shallowRef,
  watch,
  type InjectionKey,
  type Ref,
} from 'vue';
import type { RouteLocationNormalizedLoaded } from 'vue-router';

export interface HeaderSearchField {
  readonly mode: 'local' | 'global';
  query: () => string;
  focus: (preventScroll?: boolean) => void;
  clear: () => void;
}

export interface HeaderSearch {
  target: Readonly<Ref<HTMLElement | null>>;
  field: Readonly<Ref<HeaderSearchField | undefined>>;
  destination: Readonly<Ref<ReturnType<typeof globalSearchLocation> | undefined>>;
  usesPanel: (mode: HeaderSearchField['mode']) => boolean;
  register: (field: HeaderSearchField) => () => void;
  open: (trigger?: HTMLElement) => void;
  close: () => void;
}

export const headerSearchKey: InjectionKey<HeaderSearch> = Symbol('header-search');

export function provideHeaderSearch(
  route: Pick<RouteLocationNormalizedLoaded, 'name' | 'path'>,
  canSearchGlobally: () => boolean,
  compact: () => boolean,
) {
  const target = ref<HTMLElement | null>(null);
  const page = computed(() => route.name ?? route.path);
  const registration = shallowRef<{ page: typeof page.value; field: HeaderSearchField }>();
  const field = computed(() =>
    registration.value?.page === page.value ? registration.value.field : undefined,
  );
  const destination = computed(() => {
    const current = field.value;
    const query = current?.mode === 'local' ? current.query().trim() : '';
    return canSearchGlobally() && query ? globalSearchLocation(query) : undefined;
  });
  const opened = ref(false);
  let trigger: HTMLElement | undefined;
  let focusOnRegister = false;
  const usesPanel = (mode: HeaderSearchField['mode']) => mode === 'global' || compact();

  function open(source?: HTMLElement): void {
    const current = field.value;
    if (!current) {
      // A route transition can finish navigation before the incoming search field mounts.
      if (route.name === 'search' && canSearchGlobally()) {
        focusOnRegister = true;
        trigger = source;
      }
      return;
    }
    focusOnRegister = false;
    if (!usesPanel(current.mode)) {
      current.focus(false);
      return;
    }
    if (source) trigger = source;
    opened.value = true;
    void nextTick(() => {
      if (opened.value && field.value === current) current.focus();
    });
  }

  function close(): void {
    focusOnRegister = false;
    if (field.value?.mode === 'local') field.value.clear();
    opened.value = false;
    const previous = trigger;
    const path = route.path;
    void nextTick(() => {
      if (opened.value || route.path !== path) return;
      const control = previous?.isConnected
        ? previous
        : target.value
            ?.closest('header')
            ?.querySelector<HTMLElement>('[data-header-search-trigger]');
      control?.focus({ preventScroll: true });
    });
  }

  provide(headerSearchKey, {
    target,
    field,
    destination,
    usesPanel,
    register(entry) {
      const current = { page: page.value, field: entry };
      registration.value = current;
      opened.value = entry.mode === 'global';
      if (opened.value && focusOnRegister) open(trigger);
      return () => {
        if (registration.value !== current) return;
        registration.value = undefined;
        opened.value = false;
      };
    },
    open,
    close,
  });

  watch(
    () => route.path,
    () => {
      if (field.value?.mode === 'local') field.value.clear();
      opened.value = field.value?.mode === 'global';
      focusOnRegister = false;
      trigger = undefined;
    },
    { flush: 'sync' },
  );

  watch(compact, (mobile) => {
    const current = field.value;
    if (mobile || current?.mode !== 'local' || !opened.value) return;
    opened.value = false;
    trigger = undefined;
    void nextTick(() => {
      if (field.value === current && !usesPanel(current.mode)) current.focus(false);
    });
  });

  return { target, field, opened, close };
}

export function useHeaderSearch(): HeaderSearch | undefined {
  return inject(headerSearchKey, undefined);
}

export function globalSearchLocation(query: string) {
  const q = query.trim();
  return { name: 'search', query: q ? { q } : {} };
}
