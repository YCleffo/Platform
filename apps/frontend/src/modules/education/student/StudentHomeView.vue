<script setup lang="ts">
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { computed } from 'vue';
import {
  formatCalendarDate,
  formatZonedTime,
  isoToZonedDateTime,
} from '@/shared/formatting/calendar';
import { studentPortalApi, type ActivityAttemptSummary } from './api';
import { studentSession } from './session';
import { useHomeworkResource } from '../homework/resources';
import { useEducationI18n } from '../i18n';
import EducationState from '../EducationState.vue';
import HomeworkSummary from '../homework/HomeworkSummary.vue';
const { t, locale } = useEducationI18n();
const org = computed(() => studentSession.organizationId);
const { data, loading, error, refresh } = useHomeworkResource(
  () => org.value,
  studentPortalApi.dashboard,
);
const availableActivities = computed(() =>
  (data.value?.activities ?? []).filter(
    (activity) => activity.enabled && ['platform-typing', 'platform-logic'].includes(activity.code),
  ),
);
const laterLessons = computed(() =>
  (data.value?.upcomingLessons ?? []).filter((lesson) => lesson.id !== data.value?.nextLesson?.id),
);
function time(value: string): string {
  return formatZonedTime(value, locale.value, studentSession.timezone);
}
function date(value: string): string {
  return formatCalendarDate(
    isoToZonedDateTime(value, studentSession.timezone).slice(0, 10),
    locale.value,
    { dateStyle: 'medium' },
  );
}
function statusLabel(status: string): string {
  return t(
    `education.${status === 'pending' ? 'notAssessed' : status === 'needs_support' ? 'needsSupport' : status}`,
  );
}
function attemptRoute(attempt: ActivityAttemptSummary) {
  if (attempt.activityCode === 'platform-assessment') {
    return {
      name: 'education-student-assessment-runner',
      params: { id: attempt.activityId },
      query: { attemptId: attempt.id },
    };
  }
  if (attempt.activityCode === 'platform-typing' || attempt.activityCode === 'platform-logic') {
    return {
      name:
        attempt.activityCode === 'platform-typing'
          ? 'education-student-typing'
          : 'education-student-logic',
      params: { code: attempt.activityCode },
      query: { attempt: attempt.id },
    };
  }
  return { name: 'universal-activity-attempt', params: { attemptId: attempt.id } };
}
</script>
<template>
  <section>
    <HomeworkSummary
      student
      :dashboard="{ homework: data?.homeworkOverview ?? null }"
    />
    <EducationState
      :loading="loading"
      :error="error"
      @retry="refresh"
    />
    <template v-if="data">
      <p v-if="data.unreadNotifications !== null">
        <RouterLink
          to="/student/notifications"
          class="edu-link"
        >
          {{ t('education.parentUnread', { count: data.unreadNotifications }) }}
        </RouterLink>
      </p>
      <AppCard
        v-if="data.nextLesson"
        as="article"
      >
        <h2>{{ t('education.nextLesson') }}</h2>
        <strong>{{ data.nextLesson.title }}</strong>
        <p class="edu-subtle">
          {{ date(data.nextLesson.startsAt) }} · {{ time(data.nextLesson.startsAt) }} –
          {{ time(data.nextLesson.endsAt) }}
        </p>
        <p>{{ data.nextLesson.groupName }}</p>
        <AppButton
          :to="`/student/diary/${data.nextLesson.id}`"
          variant="soft"
        >
          {{ t('education.openLesson') }}
        </AppButton>
      </AppCard>
      <AppCard as="article">
        <header class="edu-section-title">
          <h2>{{ t('education.parentschedule') }}</h2>
          <RouterLink
            to="/student/schedule"
            class="edu-link"
          >
            {{ t('education.openActivity') }}
          </RouterLink>
        </header>
        <EducationState
          v-if="!data.upcomingLessons.length"
          :empty="t('education.noAttendance')"
        />
        <ul
          v-else-if="laterLessons.length"
          class="edu-list"
        >
          <li
            v-for="lesson in laterLessons"
            :key="lesson.id"
            class="edu-list__item"
          >
            <RouterLink :to="`/student/diary/${lesson.id}`">{{ lesson.title }}</RouterLink>
            <span>{{ date(lesson.startsAt) }} · {{ time(lesson.startsAt) }}</span>
          </li>
        </ul>
      </AppCard>
      <AppCard as="article">
        <h2>{{ t('education.groups') }}</h2>
        <EducationState
          v-if="!data.groups.length"
          :empty="t('education.noGroups')"
        />
        <ul
          v-else
          class="edu-list"
        >
          <li
            v-for="group in data.groups"
            :key="group.id"
            class="edu-list__item"
          >
            <strong>{{ group.name }}</strong>
            <span v-if="group.archivedAt">{{ t('education.archived') }}</span>
          </li>
        </ul>
      </AppCard>
      <AppCard as="article">
        <h2>{{ t('education.assessments') }}</h2>
        <EducationState
          v-if="!data.assessments.length"
          :empty="t('education.parentNoUpcomingAssessments')"
        />
        <ul
          v-else
          class="edu-list"
        >
          <li
            v-for="assignment in data.assessments"
            :key="assignment.id"
            class="edu-list__item"
          >
            <RouterLink
              :to="{
                name: 'education-student-assessment-runner',
                params: { id: assignment.activityId },
                query: { assignmentId: assignment.id },
              }"
            >
              {{ assignment.activityName }}
            </RouterLink>
            <span v-if="assignment.dueAt">
              {{ date(assignment.dueAt) }} · {{ time(assignment.dueAt) }}
            </span>
          </li>
        </ul>
      </AppCard>
      <AppCard
        v-if="data.pendingAttempts.length"
        as="article"
      >
        <h2>{{ t('education.studentPendingAttempts') }}</h2>
        <ul class="edu-list">
          <li
            v-for="attempt in data.pendingAttempts"
            :key="attempt.id"
            class="edu-list__item"
          >
            <RouterLink :to="attemptRoute(attempt)">{{ attempt.activityName }}</RouterLink>
          </li>
        </ul>
      </AppCard>
      <AppCard
        v-if="data.recentActivityResults.length"
        as="article"
      >
        <h2>{{ t('education.studentPublishedResults') }}</h2>
        <ul class="edu-list">
          <li
            v-for="attempt in data.recentActivityResults"
            :key="attempt.id"
            class="edu-list__item"
          >
            <strong>{{ attempt.activityName }}</strong>
            <span v-if="typeof attempt.wpm === 'number'">
              {{ attempt.wpm }} {{ t('education.wpm') }}
            </span>
            <span v-if="typeof attempt.accuracy === 'number'">{{ attempt.accuracy }}%</span>
            <span v-if="attempt.finishedAt">{{ date(attempt.finishedAt) }}</span>
          </li>
        </ul>
      </AppCard>
      <AppCard as="article">
        <h2>{{ t('education.results') }}</h2>
        <EducationState
          v-if="!data.recentResults.length"
          :empty="t('education.noStudentResults')"
        />
        <ul
          v-else
          class="edu-list"
        >
          <li
            v-for="lesson in data.recentResults"
            :key="lesson.id"
            class="edu-list__item"
          >
            <strong>{{ lesson.title }}</strong>
            <span>{{ statusLabel(lesson.resultStatus) }}</span>
          </li>
        </ul>
      </AppCard>
      <AppCard as="article">
        <div class="edu-section-title">
          <h2>{{ t('education.activities') }}</h2>
          <RouterLink
            to="/student/activities"
            class="edu-link"
          >
            {{ t('education.openActivity') }}
          </RouterLink>
        </div>
        <EducationState
          v-if="!availableActivities.length"
          :empty="t('education.noActivities')"
        />
        <ul
          v-else
          class="edu-list"
        >
          <li
            v-for="activity in availableActivities"
            :key="activity.id"
            class="edu-list__item"
          >
            <RouterLink
              :to="
                activity.code === 'platform-logic'
                  ? `/student/logic/${activity.code}`
                  : `/student/typing/${activity.code}`
              "
              class="edu-list__main"
            >
              <strong>{{ activity.name }}</strong>
            </RouterLink>
          </li>
        </ul>
      </AppCard>
      <AppCard
        v-if="data.bestTyping"
        as="article"
      >
        <h2>{{ t('education.bestTyping') }}</h2>
        <p>
          {{ data.bestTyping.wpm }} {{ t('education.wpm') }} · {{ data.bestTyping.accuracy }}% ·
          {{ data.bestTyping.durationSeconds }} {{ t('education.seconds') }}
        </p>
      </AppCard>
      <AppCard
        v-if="data.recentAchievements.length"
        as="article"
      >
        <div class="edu-section-title">
          <h2>{{ t('education.achievements') }}</h2>
          <RouterLink
            to="/student/achievements"
            class="edu-link"
          >
            {{ t('education.openActivity') }}
          </RouterLink>
        </div>
        <ul class="edu-list">
          <li
            v-for="achievement in data.recentAchievements"
            :key="achievement.id"
            class="edu-list__item"
          >
            <strong>{{ achievement.name }}</strong>
            <span>{{ date(achievement.unlockedAt) }}</span>
          </li>
        </ul>
      </AppCard>
    </template>
  </section>
</template>
