<script setup lang="ts">
import { computed, ref, shallowRef, watch } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import {
  useOrganizationMutation,
  useOrganizationResource,
} from '@/shared/composables/useOrganizationResource';
import { resolveErrorMessage, resolvePageErrorKind } from '@/shared/errors/humanize';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import { i18n } from '@/shared/i18n';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppMetricCard from '@/shared/ui/data/AppMetricCard.vue';
import AppMetricGrid from '@/shared/ui/data/AppMetricGrid.vue';
import { activityApi, type ActivityAnalytics } from './activityApi';
import { useActivityWorkspace } from './activityAccess';
import { actT } from './activityI18n';

const { locale } = i18n.global;
const { organizationId, canUse, canCreate, canEdit, context } = useActivityWorkspace();
const organization = computed(() => (canUse.value ? organizationId.value : ''));
const search = ref('');
const submitted = ref('');
const offset = ref(0);
const limit = 24;
const analytics = shallowRef<ActivityAnalytics | null>(null);
watch(
  [organization, coreAdminSessionEpoch],
  () => {
    analytics.value = null;
    search.value = '';
    submitted.value = '';
    offset.value = 0;
  },
  { flush: 'sync' },
);

const collection = useOrganizationResource(
  () => organization.value,
  async (org, signal) => {
    const params = {
      offset: offset.value,
      limit,
      ...(submitted.value ? { q: submitted.value } : {}),
    };
    const [page, stats] = await Promise.all([
      activityApi.listActivities(org, params, signal),
      analytics.value ?? activityApi.analytics(org, undefined, signal),
    ]);
    return { page, stats };
  },
);
const mutation = useOrganizationMutation(
  () => organization.value,
  () => canCreate.value,
);
const { busy: duplicating } = mutation;
watch(collection.data, (result) => {
  if (!result) return;
  analytics.value = result.stats;
  offset.value = result.page.offset;
  mutation.uncertain.value = false;
  mutation.error.value = null;
});
const items = computed(() => collection.data.value?.page.items ?? []);
const loading = computed(() => context.loading.value || collection.loading.value);
const failure = computed(
  () => context.error.value ?? collection.error.value ?? mutation.error.value,
);
const loadError = computed(() =>
  mutation.uncertain.value
    ? actT('activityUncertain')
    : failure.value
      ? resolveErrorMessage(failure.value, actT('loadError'))
      : null,
);
const errorKind = computed(() =>
  !canUse.value
    ? 'access-denied'
    : mutation.uncertain.value
      ? 'recoverable'
      : resolvePageErrorKind(failure.value),
);

function loadPage(next = offset.value) {
  offset.value = next;
  return organization.value ? collection.refresh() : context.refresh();
}
function submitSearch() {
  submitted.value = search.value.trim();
  void loadPage(0);
}
function clearSearch() {
  search.value = '';
  submitSearch();
}
async function duplicate(id: string): Promise<void> {
  if (!canCreate.value || !organization.value) return;
  await mutation.run(
    () => activityApi.duplicateActivity(organization.value, id),
    () => loadPage(0),
  );
}
</script>

<template>
  <AppCollectionPage
    class="uact-cat"
    :title="actT('catalogTitle')"
    :loading="loading"
    :error="loadError"
    :error-kind="errorKind"
    :empty="
      !organization
        ? $t('workspace.noOrganization')
        : offset === 0 && !items.length
          ? actT('catalogEmpty')
          : null
    "
    :search-active="!!submitted"
    :search-empty="!items.length ? actT('catalogSearchEmpty') : null"
    :offset="offset"
    :limit="limit"
    :next-offset="collection.data.value?.page.nextOffset ?? null"
    width="wide"
    @retry="loadPage()"
    @update:offset="loadPage"
    @clear-search="clearSearch"
  >
    <template
      v-if="canCreate && organization"
      #header-actions
    >
      <AppButton
        variant="primary"
        to="/activities/studio"
      >
        {{ actT('newActivity') }}
      </AppButton>
    </template>
    <template
      v-if="organization"
      #toolbar
    >
      <AppSearchField
        id="activity-catalog-search"
        v-model="search"
        :label="actT('catalogSearch')"
        header-search="local"
        @submit="submitSearch"
        @clear="clearSearch"
      />
    </template>

    <AppMetricGrid
      v-if="analytics"
      density="compact"
    >
      <AppMetricCard
        :label="actT('totalAttempts')"
        :value="formatNumber(analytics.summary.totalAttempts, locale)"
      />
      <AppMetricCard
        :label="actT('completedAttempts')"
        :value="formatNumber(analytics.summary.completedAttempts, locale)"
      />
      <AppMetricCard
        :label="actT('averagePct')"
        :value="formatPercent(analytics.summary.averagePercentage, locale)"
      />
      <AppMetricCard
        :label="actT('bestPct')"
        :value="formatPercent(analytics.summary.bestPercentage, locale)"
      />
    </AppMetricGrid>

    <div class="app-card-grid">
      <AppCard
        as="article"
        v-for="item in items"
        :key="item.id"
        :heading="item.title"
        heading-as="h2"
      >
        <template #status>
          <AppBadge variant="primary">{{ item.pluginTitle }}</AppBadge>
        </template>
        <p>{{ item.description }}</p>
        <template #actions>
          <AppButton
            v-if="item.status === 'PUBLISHED'"
            size="s"
            variant="primary"
            :to="`/activities/${item.id}/run`"
          >
            {{ actT('runNow') }}
          </AppButton>
          <AppButton
            v-if="canEdit(item)"
            size="s"
            variant="secondary"
            :to="`/activities/studio/${item.id}`"
          >
            {{ actT('openStudio') }}
          </AppButton>
          <AppButton
            v-if="canCreate"
            size="s"
            variant="ghost"
            :disabled="duplicating"
            @click="duplicate(item.id)"
          >
            {{ actT('duplicate') }}
          </AppButton>
        </template>
      </AppCard>
    </div>
  </AppCollectionPage>
</template>
