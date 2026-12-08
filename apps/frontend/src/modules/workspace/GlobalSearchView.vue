<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import {
  workspaceApi,
  type WorkspaceSearchCategory,
  type WorkspaceSearchItem,
  type WorkspaceSearchScope,
} from '@/shared/api/workspaceApi';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import { useOperationsCenter } from './useOperationsCenter';

const CATEGORIES: readonly WorkspaceSearchCategory[] = [
  'all',
  'users',
  'orgs',
  'students',
  'teachers',
  'groups',
  'lessons',
  'homework',
  'tests',
  'documents',
  'files',
  'chats',
  'messages',
  'devices',
  'sections',
];

const route = useRoute();
const router = useRouter();
const { t } = useI18n();
const operations = useOperationsCenter();

const query = ref(typeof route.query.q === 'string' ? route.query.q : '');
const category = ref<string>(
  typeof route.query.category === 'string' ? route.query.category : 'all',
);
const scope = ref<WorkspaceSearchScope>(route.query.scope === 'all' ? 'all' : 'current_org');

const loading = ref(false);
const error = ref('');
const total = ref(0);
const offset = ref(0);
const hasMore = ref(false);
const items = ref<WorkspaceSearchItem[]>([]);
const facets = ref<Record<string, number>>({});
const activeResultIndex = ref(0);
const hasSearched = ref(false);

let debounceTimer: ReturnType<typeof setTimeout> | null = null;
let controller: AbortController | null = null;
const pageSize = 40;

interface HighlightSegment {
  text: string;
  match: boolean;
}

function splitHighlighted(rawText: string, searchQuery: string): HighlightSegment[] {
  const clean = searchQuery.trim();
  if (!clean) return [{ text: rawText, match: false }];
  const terms = clean
    .split(/\s+/)
    .filter((part) => part.length > 0)
    .map((part) => part.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
  if (terms.length === 0) return [{ text: rawText, match: false }];

  const regex = new RegExp(`(${terms.join('|')})`, 'gi');
  const parts = rawText.split(regex);
  const matcher = new RegExp(`^(?:${terms.join('|')})$`, 'i');
  return parts
    .filter((part) => part.length > 0)
    .map((part) => ({
      text: part,
      match: matcher.test(part),
    }));
}

const categoryTabs = computed<AppTabItem[]>(() =>
  CATEGORIES.map((cat) => ({
    value: cat,
    label: t(`workspace.cat_${cat}`),
    count: cat === 'all' ? total.value : facets.value[cat],
  })),
);

const scopeTabs = computed<AppTabItem[]>(() => [
  { value: 'current_org', label: t('workspace.scopeCurrentOrg') },
  { value: 'all', label: t('workspace.scopeAll') },
]);

interface SearchResultGroup {
  category: string;
  label: string;
  entries: Array<{ item: WorkspaceSearchItem; flatIndex: number }>;
}

const groupedResults = computed<SearchResultGroup[]>(() => {
  const groups = new Map<string, Array<{ item: WorkspaceSearchItem; flatIndex: number }>>();
  items.value.forEach((item, flatIndex) => {
    const key = item.category || 'general';
    const list = groups.get(key) ?? [];
    list.push({ item, flatIndex });
    groups.set(key, list);
  });
  return Array.from(groups.entries()).map(([cat, entries]) => {
    const key = `workspace.cat_${cat}`;
    const translated = t(key);
    return {
      category: cat,
      label: translated === key ? cat : translated,
      entries,
    };
  });
});

const searchActive = computed(() => query.value.trim().length > 0 || category.value !== 'all');

async function runSearch(nextOffset = 0): Promise<void> {
  controller?.abort();
  controller = new AbortController();
  const signal = controller.signal;

  loading.value = true;
  error.value = '';
  hasSearched.value = true;
  offset.value = nextOffset;
  try {
    await operations.ensureOrganization();
    if (signal.aborted) return;
    const res = await workspaceApi.search(
      {
        q: query.value.trim(),
        category: category.value,
        scope: scope.value,
        limit: pageSize,
        offset: nextOffset,
        organizationId: operations.organizationId,
      },
      signal,
    );
    if (signal.aborted) return;
    items.value = res.items ?? [];
    total.value = res.total ?? items.value.length;
    hasMore.value = res.hasMore === true;
    facets.value = res.facets ?? {};
    activeResultIndex.value = 0;
  } catch (caught) {
    if (signal.aborted || (caught instanceof DOMException && caught.name === 'AbortError')) return;
    error.value = resolveErrorMessage(caught);
  } finally {
    if (!signal.aborted) {
      loading.value = false;
    }
  }
}

function syncUrlAndSearch(immediate = false): void {
  void router.replace({
    query: {
      ...(query.value.trim() ? { q: query.value.trim() } : {}),
      ...(category.value !== 'all' ? { category: category.value } : {}),
      ...(scope.value !== 'current_org' ? { scope: scope.value } : {}),
    },
  });

  if (debounceTimer) {
    clearTimeout(debounceTimer);
    debounceTimer = null;
  }

  if (immediate) {
    void runSearch();
  } else {
    debounceTimer = setTimeout(() => {
      void runSearch();
    }, 200);
  }
}

function selectCategory(cat: string): void {
  category.value = cat;
  syncUrlAndSearch(true);
}

function setScope(next: string): void {
  if (next !== 'all' && next !== 'current_org') return;
  scope.value = next;
  syncUrlAndSearch(true);
}

function resetSearch(): void {
  controller?.abort();
  query.value = '';
  category.value = 'all';
  scope.value = 'current_org';
  items.value = [];
  facets.value = {};
  total.value = 0;
  offset.value = 0;
  hasMore.value = false;
  loading.value = false;
  error.value = '';
  hasSearched.value = false;
  void router.replace({ query: {} });
}

async function openResult(item: WorkspaceSearchItem): Promise<void> {
  if (!item.route) return;
  await router.push(item.route);
}

function onSearchInput(value: string): void {
  query.value = value;
  syncUrlAndSearch(false);
}

function onSearchKeydown(event: KeyboardEvent): void {
  const len = items.value.length;
  if (event.key === 'ArrowDown' && len > 0) {
    event.preventDefault();
    activeResultIndex.value = (activeResultIndex.value + 1) % len;
  } else if (event.key === 'ArrowUp' && len > 0) {
    event.preventDefault();
    activeResultIndex.value = (activeResultIndex.value - 1 + len) % len;
  } else if (event.key === 'Enter' && len > 0) {
    const selected = items.value[activeResultIndex.value];
    if (selected) {
      event.preventDefault();
      void openResult(selected);
    }
  }
}

watch(
  () => route.query.q,
  (nextQ) => {
    const normalized = typeof nextQ === 'string' ? nextQ : '';
    if (normalized !== query.value) {
      query.value = normalized;
      void runSearch();
    }
  },
);

watch(
  () => operations.organizationId,
  (organizationId) => {
    controller?.abort();
    items.value = [];
    facets.value = {};
    total.value = 0;
    offset.value = 0;
    hasMore.value = false;
    loading.value = false;
    error.value = '';
    if (organizationId && hasSearched.value && (query.value.trim() || category.value !== 'all')) {
      void runSearch();
    }
  },
);

onMounted(() => {
  void operations.ensureOrganization();
  if (query.value.trim() || category.value !== 'all') {
    void runSearch();
  }
});

onBeforeUnmount(() => {
  controller?.abort();
  if (debounceTimer) clearTimeout(debounceTimer);
});
</script>

<template>
  <AppCollectionPage
    class="ws-search"
    :title="$t('workspace.searchTitle')"
    :description="$t('workspace.searchSubtitle')"
    :loading="loading"
    :error="error || null"
    :empty="
      items.length === 0
        ? hasSearched
          ? $t('workspace.searchNoResults')
          : $t('workspace.searchPrompt')
        : null
    "
    :search-active="searchActive && items.length === 0"
    :search-empty="$t('workspace.searchNoResults')"
    :offset="offset"
    :limit="pageSize"
    :total="hasSearched ? total : null"
    :has-more="hasMore"
    :pagination-label="t('workspace.searchPagination')"
    data-testid="global-search-page"
    @retry="runSearch(offset)"
    @clear-search="resetSearch"
    @prev="runSearch(Math.max(0, offset - pageSize))"
    @next="runSearch(offset + pageSize)"
    @update:offset="runSearch"
  >
    <template #header-actions>
      <div data-testid="search-scope-toggle">
        <AppTabs
          :model-value="scope"
          :items="scopeTabs"
          :label="$t('workspace.searchScopeLabel')"
          size="s"
          @update:model-value="setScope"
        />
      </div>
    </template>

    <template #toolbar>
      <AppToolbar>
        <template #filters>
          <form
            class="ws-search__bar"
            role="search"
            @submit.prevent="syncUrlAndSearch(true)"
          >
            <AppSearchField
              id="global-search-input"
              class="ws-search__field"
              :model-value="query"
              :label="$t('workspace.searchPlaceholder')"
              :placeholder="$t('workspace.searchPlaceholder')"
              data-testid="global-search-input"
              @update:model-value="onSearchInput"
              @keydown="onSearchKeydown"
            />
            <AppButton
              type="submit"
              variant="primary"
            >
              {{ $t('actions.search') }}
            </AppButton>
          </form>
        </template>
      </AppToolbar>
      <AppTabs
        :model-value="category"
        :items="categoryTabs"
        :label="t('workspace.searchTitle')"
        size="s"
        data-testid="search-category-tabs"
        @update:model-value="selectCategory"
      />
    </template>

    <div class="ws-search__results">
      <p class="ws-search__count">{{ $t('workspace.searchResultsCount', { count: total }) }}</p>
      <div
        v-for="group in groupedResults"
        :key="group.category"
        class="ws-search__group"
        data-testid="search-result-group"
      >
        <header
          v-if="groupedResults.length > 1"
          class="ws-search__group-header"
        >
          <span class="ws-search__group-title">{{ group.label }}</span>
          <AppBadge variant="neutral">{{ group.entries.length }}</AppBadge>
        </header>
        <ul
          class="ws-search__list"
          role="listbox"
        >
          <li
            v-for="{ item, flatIndex: idx } in group.entries"
            :key="item.id"
          >
            <button
              type="button"
              role="option"
              class="ws-search__item"
              :class="{ 'ws-search__item--active': activeResultIndex === idx }"
              :aria-selected="activeResultIndex === idx"
              data-testid="search-result-item"
              @mouseenter="activeResultIndex = idx"
              @click="openResult(item)"
            >
              <div class="ws-search__item-head">
                <strong class="ws-search__item-title">
                  <template
                    v-for="(seg, sIdx) in splitHighlighted(item.title, query)"
                    :key="sIdx"
                  >
                    <mark
                      v-if="seg.match"
                      class="ws-search__mark"
                    >
                      {{ seg.text }}
                    </mark>
                    <template v-else>{{ seg.text }}</template>
                  </template>
                </strong>
                <div class="ws-search__badges">
                  <AppBadge variant="primary">{{ item.category }}</AppBadge>
                  <AppBadge
                    v-if="item.module"
                    variant="neutral"
                  >
                    {{ item.module }}
                  </AppBadge>
                </div>
              </div>
              <p
                v-if="item.subtitle"
                class="ws-search__item-sub"
              >
                {{ item.subtitle }}
              </p>
              <p
                v-if="item.snippet"
                class="ws-search__item-snippet"
              >
                <template
                  v-for="(seg, sIdx) in splitHighlighted(item.snippet, query)"
                  :key="sIdx"
                >
                  <mark
                    v-if="seg.match"
                    class="ws-search__mark"
                  >
                    {{ seg.text }}
                  </mark>
                  <template v-else>{{ seg.text }}</template>
                </template>
              </p>
            </button>
          </li>
        </ul>
      </div>
    </div>
  </AppCollectionPage>
</template>

<style scoped>
.ws-search__bar {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
  width: 100%;
}

.ws-search__field {
  flex: 1;
  min-width: 220px;
}

.ws-search__results {
  display: grid;
  gap: var(--space-16);
  min-width: 0;
}

.ws-search__count {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.ws-search__group {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}

.ws-search__group-header {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  padding-top: var(--space-8);
}

.ws-search__group-title {
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-caption-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-emphasis-weight);
  color: var(--text-2);
  text-transform: uppercase;
}

.ws-search__list {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}

.ws-search__item {
  width: 100%;
  text-align: left;
  display: flex;
  flex-direction: column;
  gap: var(--space-6);
  padding: var(--space-12) var(--space-16);
  border-radius: var(--radius-card-m);
  border: 1px solid var(--border);
  background: var(--card);
  transition: var(--theme-transition);
}

.ws-search__item:hover,
.ws-search__item--active {
  border-color: var(--accent);
  background: var(--surface-hover);
}

.ws-search__item-head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-8);
}

.ws-search__item-title {
  color: var(--text-1);
  font-size: var(--type-body-large-size);
  letter-spacing: var(--type-body-large-tracking);
  line-height: var(--type-body-large-line);
  font-weight: var(--type-body-large-emphasis-weight);
}

.ws-search__badges {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-6);
}

.ws-search__item-sub,
.ws-search__item-snippet {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.ws-search__mark {
  background: var(--accent-soft-2);
  color: var(--text-1);
  border-radius: var(--radius-control-s);
  padding: 0 var(--space-2);
}
</style>
