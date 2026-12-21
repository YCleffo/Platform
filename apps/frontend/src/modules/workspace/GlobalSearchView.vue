<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { moduleLabel } from '@/shared/i18n/codeLabel';
import { categoryLabel } from './workspaceLabels';
import { workspaceDestination } from './workspaceLinks';
import { useOperationsCenter } from './useOperationsCenter';
import { useWorkspaceAccess } from './workspaceNavigation';
import { canOpenWorkspacePage } from './workspaceAccess';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppSearchOption from '@/shared/ui/fields/AppSearchOption.vue';
import {
  type WorkspaceSearchCategory,
  type WorkspaceSearchItem,
  type WorkspaceSearchScope,
} from '@/shared/api/workspaceApi';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import { useSearchOptions } from './useSearchOptions';
import { useWorkspaceSearch, WORKSPACE_SEARCH_PAGE_SIZE } from './useWorkspaceSearch';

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
  'chats',
  'messages',
  'devices',
  'sections',
];

const route = useRoute();
const router = useRouter();
const { t } = useI18n();
const center = useOperationsCenter();
const access = useWorkspaceAccess();
const educationCategories = new Set(['students', 'teachers', 'groups', 'lessons', 'homework']);
const SEARCH_RESULT_LIMIT = 200;
function availableCategory(cat: WorkspaceSearchCategory): boolean {
  if (educationCategories.has(cat)) return canOpenWorkspacePage('education-contexts', access.value);
  if (cat === 'devices') return canOpenWorkspacePage('education-devices', access.value);
  if (cat === 'tests') return canOpenWorkspacePage('universal-activities', access.value);
  if (cat === 'chats' || cat === 'messages')
    return canOpenWorkspacePage('universal-chat', access.value);
  return true;
}
function categoryTitle(category: string) {
  const alias: Record<string, string> = {
    documents: 'files',
    tests: 'activities',
    people: 'users',
    organizations: 'orgs',
  };
  return categoryLabel(alias[category] ?? category);
}
const orgNames = computed(() => new Map(center.organizations.map((org) => [org.id, org.name])));

function categoryFrom(value: unknown): WorkspaceSearchCategory {
  if (value === 'files') return 'documents';
  return CATEGORIES.find((category) => category === value) ?? 'all';
}

const query = ref(typeof route.query.q === 'string' ? route.query.q : '');
const category = ref(categoryFrom(route.query.category));
const scope = ref<WorkspaceSearchScope>(route.query.scope === 'all' ? 'all' : 'current_org');

const { response, loading, error, offset, search, reset } = useWorkspaceSearch();
const items = computed(() =>
  (response.value?.items ?? []).map((item) => ({
    ...item,
    subtitle:
      scope.value === 'all' && item.organizationId
        ? [
            ...new Set([orgNames.value.get(item.organizationId), item.subtitle].filter(Boolean)),
          ].join(' · ')
        : item.subtitle,
    route: workspaceDestination(router, item.route, item.organizationId) ?? '',
  })),
);
const total = computed(() => response.value?.total ?? items.value.length);
const hasMore = computed(() => response.value?.hasMore === true);
const facets = computed(() => response.value?.facets ?? {});
const resultsId = `search-results-${useId()}`;
const resultId = (index: number) => `${resultsId}-${index}`;
const pageSize = WORKSPACE_SEARCH_PAGE_SIZE;

const categoryTabs = computed<AppTabItem[]>(() =>
  CATEGORIES.filter(availableCategory).map((cat) => ({
    value: cat,
    label: categoryTitle(cat),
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
  items: WorkspaceSearchItem[];
  startIndex: number;
}

const groupedResults = computed<SearchResultGroup[]>(() => {
  const groups = new Map<string, WorkspaceSearchItem[]>();
  for (const item of items.value) {
    const key = item.category || 'general';
    const list = groups.get(key) ?? [];
    list.push(item);
    groups.set(key, list);
  }
  let startIndex = 0;
  return Array.from(groups, ([category, groupItems]) => {
    const group = {
      category,
      label: categoryTitle(category),
      items: groupItems,
      startIndex,
    };
    startIndex += groupItems.length;
    return group;
  });
});
const orderedResults = computed(() => groupedResults.value.flatMap((group) => group.items));
const {
  activeIndex: activeResultIndex,
  activeId: activeResultId,
  highlight: highlightResult,
  onKeydown: onSearchKeydown,
} = useSearchOptions(
  () => orderedResults.value,
  resultId,
  (item) => void router.push(item.route),
  (item) => Boolean(item.route),
);

const searchActive = computed(() => query.value.trim().length > 0 || category.value !== 'all');

function requestPage(nextOffset: number, immediate: boolean): void {
  if (!searchActive.value) {
    reset();
    return;
  }
  search(
    { q: query.value, category: category.value, scope: scope.value, offset: nextOffset },
    immediate,
  );
}

function runSearch(nextOffset = 0): void {
  requestPage(nextOffset, true);
}

function syncUrlAndSearch(immediate = false): void {
  void router.replace({
    query: {
      ...(query.value.trim() ? { q: query.value.trim() } : {}),
      ...(category.value !== 'all' ? { category: category.value } : {}),
      ...(scope.value !== 'current_org' ? { scope: scope.value } : {}),
    },
  });

  requestPage(0, immediate);
}

function selectCategory(cat: string): void {
  category.value = categoryFrom(cat);
  syncUrlAndSearch(true);
}

function setScope(next: string): void {
  if (next !== 'all' && next !== 'current_org') return;
  scope.value = next;
  syncUrlAndSearch(true);
}

function resetSearch(): void {
  query.value = '';
  category.value = 'all';
  scope.value = 'current_org';
  syncUrlAndSearch();
}

function onSearchInput(value: string): void {
  const changed = value.trim() !== query.value.trim();
  query.value = value;
  if (changed) syncUrlAndSearch(false);
}

watch(
  [() => route.name, () => route.query.q, () => route.query.category, () => route.query.scope],
  ([name, nextQ, nextCategory, nextScope], previous) => {
    if (name !== 'search') {
      reset();
      return;
    }
    const q = typeof nextQ === 'string' ? nextQ : '';
    const cat = categoryFrom(nextCategory);
    const next = nextScope === 'all' ? 'all' : 'current_org';
    if (
      previous?.length &&
      q === query.value.trim() &&
      cat === category.value &&
      next === scope.value
    )
      return;
    query.value = q;
    category.value = cat;
    scope.value = next;
    runSearch();
  },
  { immediate: true },
);
</script>

<template>
  <AppCollectionPage
    class="ws-search"
    :title="$t('workspace.searchTitle')"
    :loading="loading"
    :error="error || null"
    :empty="!searchActive && items.length === 0 ? $t('workspace.searchPrompt') : null"
    :search-active="searchActive && items.length === 0"
    :search-empty="$t('workspace.searchNoResults')"
    :offset="offset"
    :limit="pageSize"
    :total="searchActive ? Math.min(total, SEARCH_RESULT_LIMIT) : null"
    :has-more="hasMore"
    :pagination-label="t('workspace.searchPagination')"
    :show-pagination="searchActive && (items.length > 0 || offset > 0)"
    data-testid="global-search-page"
    @retry="runSearch(offset)"
    @clear-search="resetSearch"
    @update:offset="runSearch"
  >
    <template #header-actions>
      <div
        class="ws-search__scope"
        data-testid="search-scope-toggle"
      >
        <AppTabs
          :model-value="scope"
          :items="scopeTabs"
          :label="$t('workspace.searchScopeLabel')"
          size="s"
          scrollable
          @update:model-value="setScope"
        />
      </div>
    </template>

    <template #toolbar>
      <AppSearchField
        id="global-search-input"
        :model-value="query"
        :label="$t('workspace.searchPlaceholder')"
        header-search="global"
        data-testid="global-search-input"
        role="combobox"
        aria-autocomplete="list"
        :aria-expanded="items.length > 0"
        :aria-controls="items.length ? resultsId : undefined"
        :aria-activedescendant="activeResultId"
        @update:model-value="onSearchInput"
        @keydown="onSearchKeydown"
        @submit="syncUrlAndSearch(true)"
      />
      <AppTabs
        :model-value="category"
        :items="categoryTabs"
        :label="t('workspace.searchTitle')"
        size="s"
        scrollable
        data-testid="search-category-tabs"
        @update:model-value="selectCategory"
      />
    </template>

    <div class="ws-search__results">
      <p class="ws-search__count">
        {{
          total > SEARCH_RESULT_LIMIT
            ? $t('workspace.searchResultsLimited', { count: total, limit: SEARCH_RESULT_LIMIT })
            : $t('workspace.searchResultsCount', { count: total })
        }}
      </p>
      <div
        :id="resultsId"
        role="listbox"
        :aria-label="t('workspace.searchTitle')"
        class="ws-search__results"
      >
        <div
          v-for="group in groupedResults"
          :key="group.category"
          class="ws-search__group"
          data-testid="search-result-group"
          role="group"
          :aria-label="group.label"
        >
          <header
            v-if="groupedResults.length > 1"
            class="ws-search__group-header"
            aria-hidden="true"
          >
            <span class="ws-search__group-title">{{ group.label }}</span>
            <AppBadge variant="neutral">{{ group.items.length }}</AppBadge>
          </header>
          <ul
            class="ws-search__list"
            role="presentation"
          >
            <li
              v-for="(item, idx) in group.items"
              :key="`${item.organizationId ?? ''}:${item.entityType}:${item.id}`"
              role="presentation"
            >
              <AppSearchOption
                :id="resultId(group.startIndex + idx)"
                :title="item.title"
                :description="item.subtitle"
                :snippet="item.snippet"
                :query="query"
                :to="item.route || undefined"
                :disabled="!item.route"
                :selected="activeResultIndex === group.startIndex + idx"
                data-testid="search-result-item"
                @highlight="highlightResult(group.startIndex + idx)"
              >
                <template #badges>
                  <AppBadge
                    v-if="item.module"
                    variant="neutral"
                  >
                    {{ moduleLabel(item.module) }}
                  </AppBadge>
                </template>
              </AppSearchOption>
            </li>
          </ul>
        </div>
      </div>
    </div>
  </AppCollectionPage>
</template>

<style scoped>
.ws-search__scope {
  min-inline-size: 0;
  max-inline-size: 100%;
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
</style>
