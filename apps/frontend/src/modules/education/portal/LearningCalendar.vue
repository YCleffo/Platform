<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { resolvePageErrorKind } from '@/shared/errors/humanize';
import { computed, ref } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppCalendar from '@/shared/ui/calendar/AppCalendar.vue';
import { calendarFetchRange, type AppCalendarPeriod } from '@/shared/ui/calendar/calendarModel';
import { calendarMonthRange, zonedDay } from '@/shared/formatting/calendar';
import { studentSession } from '../student/session';
import { studentPortalApi } from '../student/api';
import { parentApi } from '../parent/api';
import { useParentResource } from '../parent/resources';
import { homeworkApi, studentAssignment, studentState } from '../homework/api';
import { useOrganizationResource } from '@/shared/composables/useOrganizationResource';
import { activityApi } from '../activityApi';
import { useEducationFeedback } from '../resources';
import { useEducationI18n } from '../i18n';
import { learningEvents } from './learningEvents';

const props = defineProps<{
  family: boolean;
  timezone: string;
  initialDate: string;
  homeworkLink: RouteLocationRaw;
  lessonLink?: (id: string) => RouteLocationRaw;
}>();
const { t } = useEducationI18n();
const { issue, stateError } = useEducationFeedback();
const period = ref<AppCalendarPeriod>({ mode: 'month', date: props.initialDate });
const today = computed(() => zonedDay(new Date().toISOString(), props.timezone));
// Each cabinet accepts at most 31 civil days, including both endpoints.
const range = computed(() =>
  period.value.mode === 'month'
    ? calendarMonthRange(period.value.date)
    : calendarFetchRange(period.value),
);
const rangeKey = computed(() => range.value.from + '/' + range.value.to);
const organization = () => studentSession.organizationId;
const lessons = props.family
  ? useParentResource(
      (child, signal) => parentApi.schedule(child, range.value.from, range.value.to, signal),
      [rangeKey],
    )
  : useOrganizationResource(
      organization,
      (org, signal) => studentPortalApi.schedule(org, range.value.from, range.value.to, signal),
      [rangeKey],
    );
const progress = props.family
  ? useParentResource(
      async (child, signal) =>
        (await parentApi.progress(child, signal, range.value.from, range.value.to))
          .activityProgress,
      [rangeKey],
    )
  : useOrganizationResource(
      organization,
      (org, signal) => activityApi.progress(org, signal, range.value),
      [rangeKey],
    );
const homeworkOffset = ref(0);
const homework = props.family
  ? useParentResource(
      (child, signal) => parentApi.homework(child, homeworkOffset.value, signal),
      [homeworkOffset],
    )
  : useOrganizationResource(
      organization,
      async (org, signal) => {
        const page = await homeworkApi.studentList(
          org,
          { sort: 'newest', offset: homeworkOffset.value },
          signal,
        );
        return {
          ...page,
          items: page.items.map((row) => ({
            ...studentAssignment(row),
            submissionState: studentState(row),
          })),
        };
      },
      [homeworkOffset],
    );
const calendar = computed(() =>
  learningEvents(
    {
      lessons: lessons.data.value?.items ?? [],
      progress: progress.data.value,
      homework: homework.data.value?.items ?? [],
      range: range.value,
      timezone: props.timezone,
      lessonLink: props.lessonLink,
      homeworkLink: (id) =>
        props.family
          ? props.homeworkLink
          : { name: 'education-student-homework-detail', params: { id } },
    },
    t,
  ),
);
</script>

<template>
  <AppCalendar
    v-model="period"
    :items="calendar.items"
    :timezone="timezone"
    :today="today"
    :modes="['month', 'agenda', 'week', 'day']"
    :max-range-days="31"
    :loading="lessons.loading.value"
    :refreshing="progress.loading.value || homework.loading.value"
    :error="lessons.error.value ? issue(lessons.error.value) : null"
    :error-kind="resolvePageErrorKind(lessons.error.value)"
    :empty="t('education.learningCalendarEmpty')"
    @retry="lessons.refresh"
  />
  <p
    v-if="calendar.awardCount"
    role="status"
  >
    {{ t('education.calendarAwardCount', { count: calendar.awardCount }) }}
  </p>
  <p
    v-if="lessons.data.value?.items.length === 100"
    class="app-secondary-text"
  >
    {{ t('education.calendarMoreLessons') }}
  </p>
  <p
    v-if="progress.data.value?.historyTruncated"
    class="app-secondary-text"
  >
    {{ t('education.activityHistoryLimit', { count: progress.data.value.historyLimit ?? 500 }) }}
  </p>
  <template
    v-if="homework.data.value && (homeworkOffset || homework.data.value.nextOffset != null)"
  >
    <AppPagination
      :label="t('education.homework')"
      :offset="homeworkOffset"
      :limit="homework.data.value.limit"
      :next-offset="homework.data.value.nextOffset"
      :loading="homework.loading.value"
      @update:offset="homeworkOffset = $event"
    />
    <p class="app-secondary-text">{{ t('education.calendarMoreHomework') }}</p>
    <RouterLink
      :to="homeworkLink"
      class="app-compact-link"
    >
      {{ t('education.homeworkAll') }}
    </RouterLink>
  </template>
  <AppContentState
    v-if="progress.error.value"
    v-bind="stateError(progress.error.value)"
    retry
    @retry="progress.refresh"
  />
  <AppContentState
    v-if="homework.error.value"
    v-bind="stateError(homework.error.value)"
    retry
    @retry="homework.refresh"
  />
</template>
