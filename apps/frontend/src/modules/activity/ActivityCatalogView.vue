<script setup lang="ts">
import { computed, ref, shallowRef, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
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
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import { activityApi, type ActivityAnalytics } from './activityApi';
import { useActivityModuleChanges, useActivityWorkspace } from './activityAccess';
import { actT, activityModuleLabel } from './activityI18n';

const route = useRoute();
const router = useRouter();
const { locale } = i18n.global;
const { organizationId, canUse, canCreate, canEdit, context, pluginAllowed } =
  useActivityWorkspace();
const organization = computed(() => (canUse.value ? organizationId.value : ''));
const modules = useOrganizationResource(() => organization.value, activityApi.listModules);
const enabled = computed(
  () =>
    new Set(
      modules.data.value?.items
        .filter((item) => item.enabled && item.available && pluginAllowed(item.code))
        .map((item) => item.code),
    ),
);
const quizzes = computed(() => route.query.plugin === 'platform-quiz');
const unavailable = computed(() => quizzes.value && !enabled.value.has('platform-quiz'));
const canAuthor = computed(
  () =>
    canCreate.value &&
    !unavailable.value &&
    [...enabled.value].some((code) => code !== 'platform-mafia'),
);
const practices = ['platform-typing', 'platform-cps'];
const search = ref('');
const submitted = ref('');
const offset = ref(0);
const limit = 24;
const analytics = shallowRef<ActivityAnalytics | null>(null);
watch(
  [organization, coreAdminSessionEpoch, quizzes],
  () => {
    analytics.value = null;
    search.value = '';
    submitted.value = '';
    offset.value = 0;
  },
  { flush: 'sync' },
);

const collection = useOrganizationResource(
  () => (unavailable.value ? '' : organization.value),
  async (org, signal) => {
    const filter = quizzes.value ? { pluginCode: 'platform-quiz' } : {};
    const params = {
      offset: offset.value,
      limit,
      ...filter,
      ...(submitted.value ? { q: submitted.value } : {}),
    };
    const [page, stats] = await Promise.all([
      activityApi.listActivities(org, params, signal),
      analytics.value ?? activityApi.analytics(org, quizzes.value ? filter : undefined, signal),
    ]);
    return { page, stats };
  },
  [quizzes],
);
const mutation = useOrganizationMutation(
  () => organization.value,
  () => quizzes.value,
);
const { busy } = mutation;
watch(collection.data, (result) => {
  if (!result) return;
  analytics.value = result.stats;
  offset.value = result.page.offset;
  mutation.uncertain.value = false;
  mutation.error.value = null;
});
const items = computed(
  () => collection.data.value?.page.items.filter((item) => pluginAllowed(item.pluginCode)) ?? [],
);
const loading = computed(
  () => context.loading.value || modules.loading.value || collection.loading.value,
);
const failure = computed(
  () =>
    context.error.value ?? modules.error.value ?? collection.error.value ?? mutation.error.value,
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
function refreshCatalog() {
  analytics.value = null;
  void modules.refresh();
  offset.value = 0;
  if (!quizzes.value) void loadPage(0);
}
useActivityModuleChanges(organization, refreshCatalog);

async function practice(code: string) {
  if (!organization.value || !enabled.value.has(code) || busy.value) return;
  await mutation.run(
    () => activityApi.bootstrapPlugin(organization.value, code),
    (item) => router.push({ name: 'universal-activity-run', params: { activityId: item.id } }),
  );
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
    :title="actT(quizzes ? 'quizzes' : 'catalogTitle')"
    :loading="loading"
    :error="loadError"
    :error-kind="errorKind"
    :empty="
      !organization
        ? $t('workspace.noOrganization')
        : unavailable
          ? actT('activityUnavailable')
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
    @retry="refreshCatalog"
    @update:offset="loadPage"
    @clear-search="clearSearch"
  >
    <template
      v-if="organization && (canAuthor || modules.data.value?.canManage)"
      #header-actions
    >
      <AppButton
        v-if="modules.data.value?.canManage"
        variant="secondary"
        to="/activities/modules"
      >
        {{ actT('activityModules') }}
      </AppButton>
      <AppButton
        v-if="canAuthor"
        variant="primary"
        :to="quizzes ? '/activities/studio?plugin=platform-quiz' : '/activities/studio'"
      >
        {{ actT(quizzes ? 'newQuiz' : 'newActivity') }}
      </AppButton>
    </template>
    <template
      v-if="organization && modules.data.value"
      #navigation
    >
      <AppToolbar align="start">
        <template #start>
          <AppButton
            v-if="quizzes"
            variant="secondary"
            to="/activities"
          >
            {{ actT('allActivities') }}
          </AppButton>
          <AppButton
            v-else-if="enabled.has('platform-quiz')"
            variant="secondary"
            to="/activities?plugin=platform-quiz"
          >
            {{ actT('quizzes') }}
          </AppButton>
          <template
            v-for="code in practices"
            :key="code"
          >
            <AppButton
              v-if="enabled.has(code)"
              variant="secondary"
              :disabled="busy"
              @click="practice(code)"
            >
              {{ activityModuleLabel(code) }}
            </AppButton>
          </template>
          <AppButton
            v-if="enabled.has('platform-mafia')"
            variant="secondary"
            to="/activities/mafia"
          >
            {{ actT('mafiaGame') }}
          </AppButton>
        </template>
      </AppToolbar>
    </template>
    <template
      v-if="organization && !unavailable"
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
          <AppBadge variant="primary">{{ activityModuleLabel(item.pluginCode) }}</AppBadge>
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
            :disabled="busy"
            @click="duplicate(item.id)"
          >
            {{ actT('duplicate') }}
          </AppButton>
        </template>
      </AppCard>
    </div>
  </AppCollectionPage>
</template>
