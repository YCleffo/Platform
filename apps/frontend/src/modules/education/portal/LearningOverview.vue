<script setup lang="ts">
import { notificationTitle } from '@/modules/notifications/notificationI18n';
import { achievementText } from '../i18n';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { actT } from '@/modules/activity/activityI18n';
import { computed } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import { formatDate, formatDateTime } from '@/shared/formatting/date';
import { useEducationI18n } from '../i18n';
import { useEducationNavigation } from '../secondaryNavigation';
import { activityLabelKey } from '../activityTypes';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import EducationLessonList from '../EducationLessonList.vue';
import ParentHomeworkList from '../parent/ParentHomeworkList.vue';
import HomeworkSummary from '../homework/HomeworkSummary.vue';
import type { ActivityAttemptSummary } from '../student/api';
import ActivityResultList from './ActivityResultList.vue';
import LearningAnalytics from './LearningAnalytics.vue';
import type { PortalHome } from './portalHome';

const props = defineProps<{
  home: PortalHome;
  timezone: string;
  sectionLink: (section: string) => RouteLocationRaw;
  lessonLink?: (id: string) => RouteLocationRaw;
}>();
const { t, locale } = useEducationI18n();
const { canOpen } = useEducationNavigation();
const student = computed(() => props.home.student);
const availableActivities = computed(
  () =>
    student.value?.activities.filter(
      (activity) =>
        activity.enabled &&
        ((activity.code === 'platform-typing' && canOpen('education-student-typing')) ||
          (activity.code === 'platform-logic' && canOpen('education-student-logic'))),
    ) ?? [],
);
const pendingAttempts = computed(() =>
  (student.value?.pendingAttempts ?? []).filter((attempt) => {
    const route = attemptRoute(attempt);
    return route.name === 'universal-activity-attempt' || canOpen(route.name);
  }),
);
const laterLessons = computed(
  () =>
    student.value?.upcomingLessons.filter((lesson) => lesson.id !== props.home.nextLesson?.id) ??
    [],
);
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
  <AppPageSection :title="t('education.nextLesson')">
    <template #actions>
      <RouterLink
        :to="sectionLink('schedule')"
        class="app-compact-link"
      >
        {{ t('education.parentschedule') }}
      </RouterLink>
    </template>
    <EducationLessonList
      :items="home.nextLesson ? [home.nextLesson] : []"
      :timezone="timezone"
      :label="t('education.nextLesson')"
      :to-lesson="lessonLink"
    />
  </AppPageSection>
  <AppPageSection
    v-if="laterLessons.length"
    :title="t('education.parentschedule')"
  >
    <EducationLessonList
      :items="laterLessons"
      :timezone="timezone"
      :label="t('education.parentschedule')"
      :to-lesson="lessonLink"
    />
  </AppPageSection>
  <LearningAnalytics
    :attendance="home.family?.attendance"
    :results="home.results"
    :homework="home.family?.homework"
    :timezone="timezone"
    :hide-debts="!home.family"
    :lesson-link="lessonLink"
  >
    <template #actions>
      <RouterLink
        :to="sectionLink('diary')"
        class="app-compact-link"
      >
        {{ t('education.parentdiary') }}
      </RouterLink>
    </template>
  </LearningAnalytics>
  <HomeworkSummary
    v-if="student"
    student
    :dashboard="{ homework: student.homeworkOverview ?? null }"
  />
  <AppPageSection
    v-if="home.family"
    :title="t('education.parentDeadlines')"
  >
    <template #actions>
      <RouterLink
        :to="sectionLink('homework')"
        class="app-compact-link"
      >
        {{ t('education.homework') }}
      </RouterLink>
    </template>
    <ParentHomeworkList
      :items="home.family.homework"
      :timezone="timezone"
      compact
    />
  </AppPageSection>
  <div class="app-card-grid">
    <AppPageSection
      v-if="!student || canOpen('education-student-assessment-runner')"
      :title="t('education.assessments')"
    >
      <AppContentState
        v-if="!home.assessments.length"
        :empty="t('education.parentNoUpcomingAssessments')"
      />
      <AppItemList v-else>
        <li
          v-for="item in home.assessments"
          :key="item.id"
          class="app-item-list__row"
        >
          <div>
            <RouterLink
              v-if="item.to"
              :to="item.to"
            >
              {{ item.title }}
            </RouterLink>
            <strong v-else>{{ item.title }}</strong>
            <p class="app-secondary-text">
              {{ t('education.homeworkDue') }}:
              {{
                item.dueAt
                  ? formatDateTime(item.dueAt, locale, timezone)
                  : t('education.homeworkNoDue')
              }}
            </p>
          </div>
          <AppBadge
            size="s"
            v-if="item.type"
            variant="neutral"
          >
            {{ t(activityLabelKey(item.type)) }}
          </AppBadge>
        </li>
      </AppItemList>
    </AppPageSection>
    <AppPageSection :title="t('education.parentActivityResults')">
      <ActivityResultList
        :items="home.activities"
        :can-open-assessment="!!student && canOpen('education-student-assessment-runner')"
        :timezone="timezone"
        :empty="t('education.parentNoActivityResults')"
      />
    </AppPageSection>
  </div>
  <AppPageSection
    v-if="home.unreadCount !== null && canOpen('education-notifications')"
    :title="t('education.notifications')"
  >
    <RouterLink
      :to="sectionLink('notifications')"
      class="app-compact-link"
    >
      {{ t('education.parentUnread', { count: home.unreadCount }) }}
    </RouterLink>
    <AppItemList v-if="home.notifications?.length">
      <li
        v-for="item in home.notifications"
        :key="item.id"
        class="app-item-list__row"
      >
        <strong>{{ notificationTitle(item) }}</strong>
        <time
          class="app-secondary-text"
          :datetime="item.createdAt"
        >
          {{ formatDateTime(item.createdAt, locale, timezone) }}
        </time>
      </li>
    </AppItemList>
  </AppPageSection>
  <template v-if="student">
    <AppPageSection :title="t('education.groups')">
      <AppContentState
        v-if="!student.groups.length"
        :empty="t('education.noGroups')"
      />
      <AppItemList v-else>
        <li
          v-for="group in student.groups"
          :key="group.id"
          class="app-item-list__row"
        >
          <strong>{{ group.name }}</strong>
          <span v-if="group.archivedAt">{{ t('education.archived') }}</span>
        </li>
      </AppItemList>
    </AppPageSection>
    <AppPageSection
      v-if="pendingAttempts.length"
      :title="t('education.studentPendingAttempts')"
    >
      <AppItemList>
        <li
          v-for="attempt in pendingAttempts"
          :key="attempt.id"
          class="app-item-list__row"
        >
          <RouterLink :to="attemptRoute(attempt)">{{ attempt.activityName }}</RouterLink>
        </li>
      </AppItemList>
    </AppPageSection>
    <AppPageSection
      v-if="canOpen('education-student-activities')"
      :title="t('education.activities')"
    >
      <template #actions>
        <RouterLink
          to="/student/activities"
          class="app-compact-link"
        >
          {{ t('education.openActivity') }}
        </RouterLink>
      </template>
      <AppContentState
        v-if="!availableActivities.length"
        :empty="t('education.noActivities')"
      />
      <AppItemList v-else>
        <li
          v-for="activity in availableActivities"
          :key="activity.id"
          class="app-item-list__row"
        >
          <RouterLink
            :to="
              activity.code === 'platform-logic'
                ? `/student/logic/${activity.code}`
                : `/student/typing/${activity.code}`
            "
            class="app-item-list__main"
          >
            <strong>{{ activity.name }}</strong>
          </RouterLink>
        </li>
      </AppItemList>
    </AppPageSection>
    <AppPageSection
      v-if="student.bestTyping && canOpen('education-student-typing')"
      :title="t('education.bestTyping')"
    >
      <p>
        {{ formatNumber(student.bestTyping.wpm, locale) }} {{ actT('typingWpm') }} ·
        {{ formatPercent(student.bestTyping.accuracy, locale) }} ·
        {{ student.bestTyping.durationSeconds }} {{ t('education.seconds') }}
      </p>
    </AppPageSection>
    <AppPageSection
      v-if="canOpen('education-student-achievements') && student.recentAchievements.length"
      :title="t('education.achievements')"
    >
      <template #actions>
        <RouterLink
          to="/student/achievements"
          class="app-compact-link"
        >
          {{ t('education.openActivity') }}
        </RouterLink>
      </template>
      <AppItemList>
        <li
          v-for="achievement in student.recentAchievements"
          :key="achievement.id"
          class="app-item-list__row"
        >
          <strong>{{ achievementText(achievement) }}</strong>
          <span>{{ formatDate(achievement.unlockedAt, locale, timezone) }}</span>
        </li>
      </AppItemList>
    </AppPageSection>
  </template>
</template>
