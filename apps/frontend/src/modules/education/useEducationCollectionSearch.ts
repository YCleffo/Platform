import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';

/** A single draft for the table and its URL filter, with an immediate submit and a debounced edit. */
export function useEducationCollectionSearch() {
  const route = useRoute();
  const router = useRouter();
  const path = route.path;

  function queryString(key: string): string {
    const value = route.query[key];
    return typeof value === 'string' ? value : '';
  }

  const appliedSearch = computed(() => queryString('search'));
  const search = ref(appliedSearch.value);
  const offset = computed(() => {
    const value = Number(queryString('offset'));
    return Number.isSafeInteger(value) && value > 0 ? value : 0;
  });

  function applySearch(): void {
    const term = search.value.trim();
    if (route.path !== path || term === appliedSearch.value) return;
    void router.replace({
      query: { ...route.query, search: term || undefined, offset: undefined },
    });
  }

  watch(appliedSearch, (searchTerm) => {
    search.value = searchTerm;
  });
  watch(search, (value, _previous, onCleanup) => {
    if (value.trim() === appliedSearch.value) return;
    const timer = setTimeout(applySearch, 300);
    onCleanup(() => clearTimeout(timer));
  });

  return { queryString, search, offset, applySearch };
}
