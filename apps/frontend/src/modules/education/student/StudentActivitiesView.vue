<script setup lang="ts">
import ActivityHistoryNotice from '../ActivityHistoryNotice.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { useEducationFeedback } from '../resources';
import { actT, typingPracticeModeLabel } from '@/modules/activity/activityI18n';
import { typingPracticeModes } from '@/modules/activity/typingModes';
import { computed } from 'vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import { studentSession } from './session';
import { useStudentActivityCatalog } from '../activityCatalog';
import { activityApi } from '../activityApi';
import { useOrganizationResource } from '@/shared/composables/useOrganizationResource';
import { useEducationI18n } from '../i18n';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
const { stateError } = useEducationFeedback();

const { t, locale } = useEducationI18n();
const practiceLabels = computed(() =>
  typingPracticeModes.map((mode) => typingPracticeModeLabel(mode)).join(' · '),
);
const organization = () => studentSession.organizationId;
const {
  items,
  practice: available,
  loading,
  error,
  refresh,
  changes,
} = useStudentActivityCatalog();
const progress = useOrganizationResource(
  () => (available.value.length ? organization() : ''),
  activityApi.progress,
  [changes],
);
function target(code: string): string {
  return code === 'platform-logic' ? '/student/logic/platform-logic' : `/student/typing/${code}`;
}
function latest(code: string): string {
  const history =
    code === 'platform-logic'
      ? progress.data.value?.logic.history
      : progress.data.value?.typing.history;
  const entry = history
    ?.slice()
    .sort((a, b) => Date.parse(b.createdAt) - Date.parse(a.createdAt))[0];
  return entry
    ? `${code === 'platform-logic' ? `${formatNumber(entry.correctAnswers, locale.value)} / ${formatNumber(entry.totalRounds, locale.value)}` : entry.speedMeasured === false ? actT('typingSpeedUnconfirmed') : `${formatNumber(entry.wpm, locale.value)} ${actT('typingWpm')}`} · ${formatPercent(entry.accuracy, locale.value)}`
    : '—';
}
</script>
<template>
  <AppCollectionPage
    :title="t('education.activities')"
    title-class="edu-page-title"
    :loading="loading && !items"
    v-bind="stateError(error)"
    :empty="items && !available.length ? t('education.noActivities') : null"
    loading-variant="card"
    :show-pagination="false"
    @retry="refresh"
  >
    <template #header-actions>
      <RouterLink
        to="/student/achievements"
        class="app-compact-link"
      >
        {{ t('education.achievements') }}
      </RouterLink>
    </template>
    <ActivityHistoryNotice
      v-if="progress.data.value"
      :progress="progress.data.value"
    />
    <ul
      v-if="items"
      class="app-card-grid"
    >
      <AppCard
        v-for="activity in available"
        :key="activity.code"
        as="li"
        :heading="activity.name"
        heading-as="h2"
      >
        <template #status>
          <AppBadge
            variant="neutral"
            size="s"
          >
            {{
              t(activity.code === 'platform-logic' ? 'education.logicType' : 'education.typingType')
            }}
            · {{ actT('difficulty') }} 1–3
          </AppBadge>
        </template>
        <p>
          {{
            t(
              activity.code === 'platform-logic'
                ? 'education.logicDescription'
                : 'education.typingDescription',
            )
          }}
        </p>
        <template #meta>
          <p class="app-caption">
            {{ t('education.activityLanguages') }} ·
            {{ activity.code === 'platform-logic' ? t('education.logicModes') : practiceLabels }}
          </p>
          <p>
            {{
              t(
                activity.code === 'platform-logic' && progress.data.value?.logicHistoryIncomplete
                  ? 'education.latestDetailedResult'
                  : 'education.lastResult',
              )
            }}: {{ latest(activity.code) }}
          </p>
          <p v-if="progress.data.value">
            {{ t('education.bestTyping') }}:
            {{
              activity.code === 'platform-logic'
                ? (progress.data.value.logic.bestScore ?? '—')
                : `${progress.data.value.typing.bestWpm ?? '—'} ${actT('typingWpm')}`
            }}
          </p>
        </template>
        <template #actions>
          <AppButton
            :to="target(activity.code)"
            variant="primary"
            block
          >
            {{ t('education.openActivity') }}
          </AppButton>
        </template>
      </AppCard>
    </ul>
    <AppContentState
      v-bind="stateError(progress.error.value)"
      retry
      @retry="progress.refresh"
    />
  </AppCollectionPage>
</template>
