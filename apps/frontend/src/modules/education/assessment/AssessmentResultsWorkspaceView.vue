<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AttemptResultBadge from '@/modules/activity/components/AttemptResultBadge.vue';
import { ApiError } from '@/shared/api/errors';
import { subscribeUserEvents } from '@/shared/realtime/userChannel';
import { personLabel } from '@/shared/formatting/person';
import { resolveErrorMessage, resolvePageErrorKind } from '@/shared/errors/humanize';
import { useOrganizationResource } from '@/shared/composables/useOrganizationResource';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { activityApi, type ActivityAttempt } from '@/modules/activity/activityApi';
import { actT } from '@/modules/activity/activityI18n';
import UnifiedAttemptResultPanel from '@/modules/activity/components/UnifiedAttemptResultPanel.vue';
import { useEducationWorkspace } from '../workspace';
import { useTeacherActivityCatalog } from '../activityCatalog';
import { studentSession } from '../student/session';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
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

const limit = 50;
type Filter = 'ALL' | 'PENDING_REVIEW' | 'EVALUATED';
const query = ref<{ filter: Filter; offset: number }>({ filter: 'ALL', offset: 0 });
watch(
  [resolvedAssessmentId, organizationId],
  () => {
    query.value = { filter: 'ALL', offset: 0 };
  },
  { flush: 'sync' },
);
const definition = useOrganizationResource(
  () => (available.value && resolvedAssessmentId.value ? organizationId.value : ''),
  async (org, signal) => {
    const id = resolvedAssessmentId.value;
    const activity = await activityApi.getActivity(org, id, signal);
    if (activity.id !== id || activity.pluginCode !== 'platform-assessment') {
      throw new Error('activity_mismatch');
    }
    return activity;
  },
  [resolvedAssessmentId],
);
// The definition may have been trashed after submission. The attempt has its own access check.
const retained = computed(() => {
  const error = definition.error.value;
  return (
    !!resolvedAttemptId.value &&
    error instanceof ApiError &&
    error.status === 404 &&
    error.code === 'activity_not_found'
  );
});
const definitionError = computed(() => (retained.value ? null : definition.error.value));
const {
  data: list,
  loading: loadingList,
  error: listError,
  refresh: loadList,
} = useOrganizationResource(
  () => (definition.data.value ? organizationId.value : ''),
  (org, signal) =>
    activityApi.listActivityAttempts(
      org,
      resolvedAssessmentId.value,
      {
        state: query.value.filter === 'ALL' ? undefined : query.value.filter,
        offset: query.value.offset,
        limit,
      },
      signal,
    ),
  [query],
);
const attempts = computed(() => list.value?.items ?? []);
const {
  data: selectedAttempt,
  loading: loadingAttempt,
  error: attemptError,
  refresh: loadAttempt,
} = useOrganizationResource(
  () =>
    (definition.data.value || retained.value) && resolvedAttemptId.value
      ? organizationId.value
      : '',
  async (org, signal) => {
    const id = resolvedAttemptId.value;
    const attempt = await activityApi.getAttempt(org, id, signal);
    if (attempt.id !== id || attempt.activityId !== resolvedAssessmentId.value) {
      throw new Error('activity_mismatch');
    }
    if (retained.value && (attempt.pluginCode !== 'platform-assessment' || !attempt.canReview)) {
      throw new ApiError(403, 'attempt_forbidden', 'attempt_forbidden');
    }
    return attempt;
  },
  [resolvedAttemptId, resolvedAssessmentId],
);
function reconcileAttempts() {
  if (!definition.data.value) return;
  void loadList();
  if (selectedAttempt.value && ['CREATED', 'IN_PROGRESS'].includes(selectedAttempt.value.state))
    void loadAttempt();
}

watch(
  [organizationId, () => workspace.context?.personId],
  ([org, person], _, onCleanup) => {
    if (!org || !person) return;
    const stop = subscribeUserEvents(
      { organizationId: org, personId: person },
      (event) => {
        if (event.eventType === 'notification.created' && event.payload.category === 'assessment')
          reconcileAttempts();
      },
      reconcileAttempts,
    );
    function refreshPending() {
      if (selectedAttempt.value && ['CREATED', 'IN_PROGRESS'].includes(selectedAttempt.value.state))
        reconcileAttempts();
    }
    window.addEventListener('focus', refreshPending);
    onCleanup(() => {
      stop();
      window.removeEventListener('focus', refreshPending);
    });
  },
  { immediate: true },
);

const filterTabs = computed<AppTabItem[]>(() => {
  const complete =
    query.value.filter === 'ALL' && list.value?.offset === 0 && list.value.nextOffset === null;
  const label = (key: 'allAttempts' | 'reviewQueue', count: number) =>
    complete ? actT(key) + ' (' + count + ')' : actT(key);
  return [
    { value: 'ALL', label: label('allAttempts', attempts.value.length) },
    {
      value: 'PENDING_REVIEW',
      label: label(
        'reviewQueue',
        attempts.value.filter((item) => item.state === 'PENDING_REVIEW').length,
      ),
    },
    { value: 'EVALUATED', label: actT('evaluatedTab') },
  ];
});
function onFilter(value: string): void {
  if (query.value.filter !== value) query.value = { filter: value as Filter, offset: 0 };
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
  }
}

function onAttemptUpdated(updated: ActivityAttempt): void {
  if (updated.id !== selectedAttempt.value?.id) return;
  selectedAttempt.value = updated;
  if (!list.value) return;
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
    if (query.value.filter !== 'ALL' && query.value.filter !== updated.state) {
      if (items.length === 1 && query.value.offset > 0) {
        query.value = { ...query.value, offset: query.value.offset - limit };
      } else {
        void loadList();
      }
    } else {
      list.value = { ...list.value, items };
    }
  }
}
</script>

<template>
  <AppEntityPage
    class="edu-results-workspace"
    width="full"
    :title="definition.data.value?.title || selectedAttempt?.activityTitle || actT('resultsTitle')"
    :back-to="{ name: 'education-assessments' }"
    :loading="definition.loading.value || (!available && catalog.loading.value)"
    :error="
      definitionError || catalog.error.value
        ? resolveErrorMessage(definitionError ?? catalog.error.value, actT('loadError'))
        : null
    "
    :error-kind="resolvePageErrorKind(definitionError ?? catalog.error.value)"
    :empty="!available ? actT('activityUnavailable') : undefined"
    @retry="catalog.error.value ? catalog.refresh() : definition.refresh()"
  >
    <div :class="{ 'edu-results-workspace__grid': !retained }">
      <aside
        v-if="!retained"
        class="edu-results-workspace__sidebar"
      >
        <AppTabs
          class="edu-results-workspace__filters"
          :model-value="query.filter"
          :items="filterTabs"
          :label="actT('resultsTitle')"
          size="s"
          scrollable
          @update:model-value="onFilter"
        />

        <AppContentState
          compact
          :loading="loadingList"
          :error="listError ? resolveErrorMessage(listError) : undefined"
          :error-kind="resolvePageErrorKind(listError)"
          retry
          @retry="loadList"
          :empty="!attempts.length ? actT('noAttempts') : undefined"
        >
          <ul class="edu-attempt-list">
            <li
              v-for="att in attempts"
              :key="att.id"
            >
              <AppButton
                block
                align="start"
                :variant="selectedAttempt?.id === att.id ? 'soft' : 'secondary'"
                :aria-current="selectedAttempt?.id === att.id || undefined"
                @click="void selectAttempt(att.id)"
              >
                <span class="edu-attempt-item">
                  <span class="edu-attempt-item__top">
                    <strong>{{ personLabel(att.participantName) }}</strong>
                    <AttemptResultBadge
                      :attempt="att"
                      show-score
                    />
                  </span>
                  <span class="edu-attempt-item__meta">
                    <span>v{{ att.versionNumber }}</span>
                    <span>
                      {{
                        att.resultsPublishedAt ? actT('publishedBadge') : actT('unpublishedBadge')
                      }}
                    </span>
                  </span>
                </span>
              </AppButton>
            </li>
          </ul>
        </AppContentState>
        <AppPagination
          :offset="query.offset"
          :limit="limit"
          :next-offset="list?.nextOffset"
          :loading="loadingList"
          :label="actT('resultsTitle')"
          @update:offset="query = { ...query, offset: $event }"
        />
      </aside>

      <section
        v-if="
          attempts.length || resolvedAttemptId || selectedAttempt || loadingAttempt || attemptError
        "
        class="edu-results-workspace__main"
      >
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
            @refresh="
              loadAttempt();
              loadList();
            "
            :organization-id="organizationId"
            :attempt="selectedAttempt"
            :can-review="selectedAttempt.canReview === true"
            @updated="onAttemptUpdated"
          />
        </AppContentState>
      </section>
    </div>
  </AppEntityPage>
</template>

<style scoped>
.edu-results-workspace__grid {
  display: flex;
  flex-wrap: wrap;
  overflow-wrap: anywhere;
  gap: var(--gap-blocks);
  align-items: start;
}

.edu-results-workspace__sidebar {
  flex: 1 1 18rem;
  min-inline-size: 0;
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
  padding: var(--space-12);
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
  display: flex;
  flex-direction: column;
  width: 100%;
  min-width: 0;
  gap: var(--space-6);
}

.edu-attempt-item__top {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-8);
}

.edu-attempt-item__meta {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
  color: var(--text-2);
}

.edu-results-workspace__main {
  flex: 2 1 32rem;
  min-inline-size: 0;
  padding: var(--space-12);
  border-radius: var(--radius-control-l);
  background: var(--surface-2);
  border: var(--control-stroke) solid var(--border);
}
</style>
