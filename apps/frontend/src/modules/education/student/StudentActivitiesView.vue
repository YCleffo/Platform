<script setup lang="ts">
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { computed } from 'vue';
import { studentPortalApi } from './api';
import { studentSession } from './session';
import { activityApi } from '../activityApi';
import { useHomeworkResource } from '../homework/resources';
import { useEducationI18n } from '../i18n';
import EducationState from '../EducationState.vue';
const { t } = useEducationI18n();
const organization = () => studentSession.organizationId;
const { data, loading, error, refresh } = useHomeworkResource(
  organization,
  studentPortalApi.activities,
);
const progress = useHomeworkResource(organization, activityApi.progress);
const available = computed(() =>
  (data.value?.items ?? []).filter(
    (activity) => activity.enabled && ['platform-typing', 'platform-logic'].includes(activity.code),
  ),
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
    ? `${code === 'platform-logic' ? `${entry.correctAnswers} / ${entry.totalRounds}` : `${entry.wpm} ${t('education.wpm')}`} · ${entry.accuracy}%`
    : '—';
}
</script>
<template>
  <AppPage>
    <template #header>
      <AppPageHeader
        class="edu-page-title"
        :title="t('education.activities')"
        :heading-level="2"
      >
        <template #actions>
          <RouterLink
            to="/student/achievements"
            class="edu-link"
          >
            {{ t('education.achievements') }}
          </RouterLink>
        </template>
      </AppPageHeader>
    </template>
    <EducationState
      :loading="loading"
      :error="error"
      @retry="refresh"
    />
    <EducationState
      v-if="data && !available.length"
      :empty="t('education.noActivities')"
    />
    <ul
      v-if="data"
      class="edu-activity-catalog"
    >
      <AppCard
        v-for="activity in available"
        :key="activity.id"
        class="edu-activity-card"
        as="li"
      >
        <AppBadge
          variant="neutral"
          size="s"
        >
          {{
            t(activity.code === 'platform-logic' ? 'education.logicType' : 'education.typingType')
          }}
          · {{ t('education.difficulty') }} 1–3
        </AppBadge>
        <h3>{{ activity.name }}</h3>
        <p>
          {{
            t(
              activity.code === 'platform-logic'
                ? 'education.logicDescription'
                : 'education.typingDescription',
            )
          }}
        </p>
        <p class="edu-caption">
          RU / EN ·
          {{
            activity.code === 'platform-logic'
              ? t('education.logicModes')
              : t('education.typingModes')
          }}
        </p>
        <p>{{ t('education.lastResult') }}: {{ latest(activity.code) }}</p>
        <p v-if="progress.data.value">
          {{ t('education.bestTyping') }}:
          {{
            activity.code === 'platform-logic'
              ? (progress.data.value.logic.bestScore ?? '—')
              : `${progress.data.value.typing.bestWpm ?? '—'} ${t('education.wpm')}`
          }}
        </p>
        <AppButton
          :to="target(activity.code)"
          variant="primary"
        >
          {{ t('education.openActivity') }}
        </AppButton>
      </AppCard>
    </ul>
    <EducationState
      :error="progress.error.value"
      @retry="progress.refresh"
    />
  </AppPage>
</template>
