<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AttemptResultBadge from '@/modules/activity/components/AttemptResultBadge.vue';
import { personLabel } from '@/shared/formatting/person';
import { resolveErrorMessage, resolvePageErrorKind } from '@/shared/errors/humanize';
import { useOrganizationResource } from '@/shared/composables/useOrganizationResource';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { activityApi, type ActivityAttempt } from '@/modules/activity/activityApi';
import { actT } from '@/modules/activity/activityI18n';
import UnifiedAttemptResultPanel from '@/modules/activity/components/UnifiedAttemptResultPanel.vue';
import { useEducationWorkspace } from '../workspace';
import { useTeacherActivityCatalog } from '../activityCatalog';
import { studentSession } from '../student/session';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';

const props = defineProps<{
  assessmentId?: string;
  attemptId?: string;
}>();

const route = useRoute();
const router = useRouter();
const workspace = useEducationWorkspace();
const catalog = useTeacherActivityCatalog();
const available = computed(() => catalog.has('platform-assessment'));

const resolvedAssessmentId = computed(
  () => props.assessmentId || (typeof route.params.id === 'string' ? route.params.id : ''),
);
const resolvedAttemptId = computed(
  () =>
    props.attemptId || (typeof route.params.attemptId === 'string' ? route.params.attemptId : ''),
);
const organizationId = computed(
  () => workspace.organizationId || studentSession.organizationId || '',
);

const {
  data: list,
  loading: loadingList,
  error: listError,
  refresh: loadList,
} = useOrganizationResource(
  () => (available.value && resolvedAssessmentId.value ? organizationId.value : ''),
  async (org, signal) => {
    const id = resolvedAssessmentId.value;
    const [activity, { items }] = await Promise.all([
      activityApi.getActivity(org, id, signal),
      activityApi.listActivityAttempts(org, id, undefined, signal),
    ]);
    if (activity.id !== id || activity.pluginCode !== 'platform-assessment') {
      throw new Error('activity_mismatch');
    }
    return { activity, items };
  },
  [resolvedAssessmentId],
);
const attempts = computed(() => list.value?.items ?? []);
const {
  data: selectedAttempt,
  loading: loadingAttempt,
  error: attemptError,
  refresh: loadAttempt,
} = useOrganizationResource(
  () => (list.value && resolvedAttemptId.value ? organizationId.value : ''),
  async (org, signal) => {
    const id = resolvedAttemptId.value;
    const attempt = await activityApi.getAttempt(org, id, signal);
    if (attempt.id !== id || attempt.activityId !== resolvedAssessmentId.value) {
      throw new Error('activity_mismatch');
    }
    return attempt;
  },
  [resolvedAttemptId],
);
const activeFilter = ref<'ALL' | 'PENDING_REVIEW' | 'EVALUATED'>('ALL');
watch([resolvedAssessmentId, organizationId], () => {
  activeFilter.value = 'ALL';
});
const pendingCount = computed(
  () => attempts.value.filter((a) => a.state === 'PENDING_REVIEW').length,
);

const filteredAttempts = computed(() => {
  if (activeFilter.value === 'ALL') return attempts.value;
  return attempts.value.filter((a) => a.state === activeFilter.value);
});
const filterTabs = computed<AppTabItem[]>(() => [
  { value: 'ALL', label: `${actT('allAttempts')} (${attempts.value.length})` },
  { value: 'PENDING_REVIEW', label: `${actT('reviewQueue')} (${pendingCount.value})` },
  { value: 'EVALUATED', label: actT('evaluatedTab') },
]);
function onFilter(value: string): void {
  activeFilter.value = value as 'ALL' | 'PENDING_REVIEW' | 'EVALUATED';
}

watch(
  [attempts, resolvedAttemptId],
  ([items, current]) => {
    if (!current && items[0]) void selectAttempt(items[0].id);
  },
  { immediate: true },
);

async function selectAttempt(attId: string): Promise<void> {
  if (!resolvedAssessmentId.value) return;
  if (resolvedAttemptId.value !== attId && router) {
    await router.replace({
      name: 'education-assessment-attempt-result',
      params: { id: resolvedAssessmentId.value, attemptId: attId },
    });
  } else {
    await loadAttempt();
  }
}

function onAttemptUpdated(updated: ActivityAttempt): void {
  if (updated.id !== selectedAttempt.value?.id || !list.value) return;
  selectedAttempt.value = updated;
  const items = [...attempts.value];
  const idx = items.findIndex((a) => a.id === updated.id);
  const existing = items[idx];
  if (existing) {
    items[idx] = {
      ...existing,
      state: updated.state,
      rawScore: updated.rawScore !== null ? Number(updated.rawScore) : null,
      maxScore: updated.maxScore !== null ? Number(updated.maxScore) : null,
      percentage: updated.percentage !== null ? Number(updated.percentage) : null,
      passed: updated.passed,
      resultsPublishedAt: updated.resultsPublishedAt ?? null,
      reviewNotes: updated.reviewNotes,
      requiresManualReview: Boolean(updated.evaluation?.requiresManualReview),
    };
    list.value = { ...list.value, items };
  }
}
</script>

<template>
  <AppEntityPage
    class="edu-results-workspace"
    width="full"
    :title="list?.activity.title || actT('resultsTitle')"
    :back-to="{ name: 'education-assessments' }"
    :loading="loadingList || (!available && catalog.loading.value)"
    :error="
      listError || catalog.error.value
        ? resolveErrorMessage(listError ?? catalog.error.value, actT('loadError'))
        : null
    "
    :error-kind="resolvePageErrorKind(listError ?? catalog.error.value)"
    :empty="
      !available
        ? actT('activityUnavailable')
        : !attempts.length && !resolvedAttemptId
          ? actT('noAttempts')
          : undefined
    "
    @retry="catalog.error.value ? catalog.refresh() : loadList()"
  >
    <div class="edu-results-workspace__grid">
      <aside class="edu-results-workspace__sidebar">
        <AppTabs
          class="edu-results-workspace__filters"
          :model-value="activeFilter"
          :items="filterTabs"
          :label="actT('resultsTitle')"
          size="s"
          scrollable
          @update:model-value="onFilter"
        />

        <AppContentState
          compact
          :empty="!filteredAttempts.length ? actT('noAttempts') : undefined"
        >
          <ul class="edu-attempt-list">
            <li
              v-for="att in filteredAttempts"
              :key="att.id"
            >
              <button
                type="button"
                class="edu-attempt-item"
                :class="{ 'edu-attempt-item--active': selectedAttempt?.id === att.id }"
                :aria-current="selectedAttempt?.id === att.id || undefined"
                @click="void selectAttempt(att.id)"
              >
                <div class="edu-attempt-item__top">
                  <strong>{{ personLabel(att.participantName) }}</strong>
                  <AttemptResultBadge
                    :attempt="att"
                    show-score
                  />
                </div>
                <div class="edu-attempt-item__meta">
                  <span>v{{ att.versionNumber }}</span>
                  <span>
                    {{ att.resultsPublishedAt ? actT('publishedBadge') : actT('unpublishedBadge') }}
                  </span>
                </div>
              </button>
            </li>
          </ul>
        </AppContentState>
      </aside>

      <section class="edu-results-workspace__main">
        <AppContentState
          compact
          :loading="loadingAttempt"
          :error="attemptError ? resolveErrorMessage(attemptError, actT('loadError')) : undefined"
          :error-kind="resolvePageErrorKind(attemptError)"
          :empty="!selectedAttempt ? actT('selectAttemptHint') : undefined"
          retry
          @retry="loadAttempt"
        >
          <UnifiedAttemptResultPanel
            v-if="selectedAttempt && organizationId"
            :key="selectedAttempt.id"
            @refresh="loadList"
            :organization-id="organizationId"
            :attempt="selectedAttempt"
            :can-review="true"
            @updated="onAttemptUpdated"
          />
        </AppContentState>
      </section>
    </div>
  </AppEntityPage>
</template>

<style scoped>
.edu-results-workspace__grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 2fr);
  overflow-wrap: anywhere;
  gap: var(--space-20);
  align-items: start;
}

@media (max-width: 900px) {
  .edu-results-workspace__grid {
    grid-template-columns: minmax(0, 1fr);
  }
}

.edu-results-workspace__sidebar {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
  padding: var(--space-16);
  border-radius: var(--radius-control-l);
  background: var(--surface-2);
  border: var(--control-stroke) solid var(--border);
}

.edu-attempt-list {
  list-style: none;
  padding: 0;
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}

.edu-attempt-item {
  width: 100%;
  text-align: left;
  padding: var(--space-12);
  border-radius: var(--radius-control-s);
  border: var(--control-stroke) solid var(--border);
  background: var(--surface);
  color: var(--text-1);
  cursor: pointer;
  display: flex;
  flex-direction: column;
  gap: var(--space-6);
}

.edu-attempt-item--active {
  border-color: var(--accent);
  box-shadow: 0 0 0 var(--control-stroke) var(--accent);
}

.edu-attempt-item__top {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-8);
}

.edu-attempt-item__meta {
  display: flex;
  justify-content: space-between;
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
  color: var(--text-2);
}

.edu-results-workspace__main {
  padding: var(--space-20);
  border-radius: var(--radius-control-l);
  background: var(--surface-2);
  border: var(--control-stroke) solid var(--border);
}
</style>
