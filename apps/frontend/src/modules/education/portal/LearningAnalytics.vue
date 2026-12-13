<script setup lang="ts">
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import EducationLessonList from '../EducationLessonList.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import type { RouteLocationRaw } from 'vue-router';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { AppIcon } from '@/shared/ui/icons';
import { formatDate } from '@/shared/formatting/date';
import { formatPercent } from '@/shared/formatting/number';
import { computed } from 'vue';
import { useEducationI18n } from '../i18n';
import type { AttendanceTotals, ParentHomework } from '../parent/api';
import type { PortalLesson } from '../educationTypes';

const props = withDefaults(
  defineProps<{
    attendance?: AttendanceTotals | null;
    results?: readonly PortalLesson[];
    lessonLink?: (id: string) => RouteLocationRaw;
    homework?: readonly Pick<ParentHomework, 'id' | 'title' | 'dueAt' | 'submissionState'>[];
    timezone?: string;
    hideDebts?: boolean;
  }>(),
  {
    attendance: null,
    homework: () => [],
    timezone: 'UTC',
    hideDebts: false,
  },
);

const { t, locale } = useEducationI18n();

const attendanceRate = computed(() => {
  if (!props.attendance) return null;
  const recorded = props.attendance.present + props.attendance.absent;
  return recorded ? Math.round((props.attendance.present * 100) / recorded) : null;
});

const presentPercent = computed(() => {
  if (!props.attendance || !props.attendance.total) return 0;
  return Math.round((props.attendance.present / props.attendance.total) * 100);
});

const absentPercent = computed(() => {
  if (!props.attendance || !props.attendance.total) return 0;
  return Math.round((props.attendance.absent / props.attendance.total) * 100);
});

const resultCounts = computed(() => {
  const counts = { mastered: 0, developing: 0, needs_support: 0 };
  for (const { resultStatus } of props.results ?? []) {
    if (
      resultStatus === 'mastered' ||
      resultStatus === 'developing' ||
      resultStatus === 'needs_support'
    ) {
      counts[resultStatus]++;
    }
  }
  return counts;
});

const nowTime = Date.now();
const homeworkDebts = computed(() => {
  return props.homework.filter((hw) => {
    const isOverdue =
      hw.dueAt &&
      Date.parse(hw.dueAt) < nowTime &&
      !['SUBMITTED', 'RESUBMITTED', 'REVIEWED', 'ACCEPTED'].includes(hw.submissionState);
    const isReturned = hw.submissionState === 'RETURNED';
    return isOverdue || isReturned;
  });
});

const recentFeedback = computed(() =>
  (props.results ?? []).filter(
    (r) =>
      r.status === 'completed' &&
      (r.resultComment || (r.resultStatus && r.resultStatus !== 'pending')),
  ),
);
</script>

<template>
  <div class="learning-analytics">
    <div class="learning-analytics__cards">
      <AppCard
        v-if="attendance"
        class="learning-analytics__card"
        as="article"
      >
        <div class="learning-analytics__card-head">
          <h3 class="learning-analytics__title">
            {{ t('education.parentAttendanceAnalytics') }}
          </h3>
          <span
            class="learning-analytics__score-pill"
            :class="{
              'learning-analytics__score-pill--good':
                attendanceRate !== null && attendanceRate >= 85,
              'learning-analytics__score-pill--warn':
                attendanceRate !== null && attendanceRate < 85,
            }"
          >
            {{ formatPercent(attendanceRate, locale) }}
          </span>
        </div>

        <div class="learning-analytics__progress-bar">
          <div
            class="learning-analytics__bar-fill learning-analytics__bar-fill--present"
            :style="{ width: `${presentPercent}%` }"
            :title="`${t('education.present')}: ${attendance?.present ?? 0}`"
          />
          <div
            class="learning-analytics__bar-fill learning-analytics__bar-fill--absent"
            :style="{ width: `${absentPercent}%` }"
            :title="`${t('education.absentStatus')}: ${attendance?.absent ?? 0}`"
          />
        </div>

        <div class="learning-analytics__legend">
          <span class="learning-analytics__legend-item">
            <span class="learning-analytics__dot learning-analytics__dot--present"></span>
            {{ t('education.present') }}: {{ attendance?.present ?? 0 }}
          </span>
          <span class="learning-analytics__legend-item">
            <span class="learning-analytics__dot learning-analytics__dot--absent"></span>
            {{ t('education.absentStatus') }}: {{ attendance?.absent ?? 0 }}
          </span>
          <span class="learning-analytics__legend-item">
            {{ t('education.pending') }}: {{ attendance?.pending ?? 0 }}
          </span>
          <span class="learning-analytics__legend-item">
            <span class="learning-analytics__dot learning-analytics__dot--total"></span>
            {{ t('education.totalLessons') }}: {{ attendance?.total ?? 0 }}
          </span>
        </div>
      </AppCard>

      <AppCard
        v-if="results"
        class="learning-analytics__card"
        as="article"
      >
        <div class="learning-analytics__card-head">
          <h3 class="learning-analytics__title">
            {{ t('education.parentAcademicAnalytics') }}
          </h3>
        </div>
        <AppItemList
          v-if="resultCounts.mastered + resultCounts.developing + resultCounts.needs_support"
          flush
        >
          <li>{{ t('education.masteredCount', { count: resultCounts.mastered }) }}</li>
          <li>{{ t('education.developingCount', { count: resultCounts.developing }) }}</li>
          <li>{{ t('education.needsSupportCount', { count: resultCounts.needs_support }) }}</li>
        </AppItemList>
        <p
          v-else
          class="app-secondary-text"
        >
          {{ t('education.noResultsYet') }}
        </p>
      </AppCard>
    </div>

    <div
      v-if="!hideDebts"
      class="learning-analytics__debt-banner"
      :class="{
        'learning-analytics__debt-banner--alert': homeworkDebts.length > 0,
        'learning-analytics__debt-banner--ok': homeworkDebts.length === 0,
      }"
    >
      <div class="learning-analytics__debt-content">
        <AppIcon
          :name="homeworkDebts.length > 0 ? 'alert-triangle' : 'check-circle'"
          size="var(--icon-l)"
          class="learning-analytics__debt-icon"
        />
        <div class="learning-analytics__debt-info">
          <strong>
            {{
              homeworkDebts.length > 0
                ? t('education.parentHomeworkDebtsTitle', { count: homeworkDebts.length })
                : t('education.parentNoDebtsTitle')
            }}
          </strong>
          <span class="learning-analytics__debt-desc">
            {{
              homeworkDebts.length > 0
                ? t('education.parentHomeworkDebtsDesc')
                : t('education.parentNoDebtsDesc')
            }}
          </span>
        </div>
      </div>

      <div
        v-if="homeworkDebts.length > 0"
        class="learning-analytics__debt-chips"
      >
        <div
          v-for="hw in homeworkDebts.slice(0, 3)"
          :key="hw.id"
          class="learning-analytics__debt-chip"
        >
          <span class="learning-analytics__chip-title">{{ hw.title }}</span>
          <span class="learning-analytics__chip-due">
            {{ hw.dueAt ? formatDate(hw.dueAt, locale, timezone) : t('education.homeworkOverdue') }}
          </span>
        </div>
      </div>
    </div>

    <AppPageSection
      v-if="results"
      :title="t('education.resultsHistory')"
    >
      <template
        v-if="$slots.actions"
        #actions
      >
        <slot name="actions" />
      </template>
      <EducationLessonList
        :items="recentFeedback"
        :to-lesson="lessonLink"
        :timezone="timezone"
        :label="t('education.resultsHistory')"
        show-results
      />
    </AppPageSection>
  </div>
</template>

<style scoped>
.learning-analytics {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
  width: 100%;
}

.learning-analytics__cards {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 280px), 1fr));
  gap: var(--space-16);
}

.learning-analytics__card {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
}

.learning-analytics__card-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-8);
}

.learning-analytics__title {
  margin: 0;
  font-size: var(--type-h3-size);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  color: var(--text-1);
}

.learning-analytics__score-pill {
  display: inline-flex;
  align-items: center;
  gap: var(--space-4);
  white-space: nowrap;
  padding: var(--space-2) var(--space-8);
  border-radius: var(--radius-card-s);
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  border: var(--control-stroke) solid var(--border);
}

.learning-analytics__score-pill--good {
  background: var(--success-soft);
  color: var(--success-text);
}

.learning-analytics__score-pill--warn {
  background: var(--danger-soft);
  color: var(--danger-text);
}

.learning-analytics__progress-bar {
  display: flex;
  height: var(--space-8);
  border-radius: var(--radius-circle);
  overflow: hidden;
  background: var(--surface-2);
}

.learning-analytics__bar-fill {
  height: 100%;
  transition: width var(--theme-transition);
}

.learning-analytics__bar-fill--present {
  background: var(--success);
}

.learning-analytics__bar-fill--absent {
  background: var(--danger);
}

.learning-analytics__legend {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-12);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  color: var(--text-2);
}

.learning-analytics__legend-item {
  display: flex;
  align-items: center;
  gap: var(--space-4);
}

.learning-analytics__dot {
  width: var(--space-8);
  height: var(--space-8);
  border-radius: var(--radius-circle);
}

.learning-analytics__dot--present {
  background: var(--success);
}

.learning-analytics__dot--absent {
  background: var(--danger);
}

.learning-analytics__dot--total {
  background: var(--text-3);
}

/* Debt Banner */
.learning-analytics__debt-banner {
  display: flex;
  flex-direction: column;
  gap: var(--space-10);
  padding: var(--pad-card-compact);
  border-radius: var(--radius-card-m);
  border: var(--control-stroke) solid var(--border);
  background: var(--surface);
}

.learning-analytics__debt-banner--alert {
  background: var(--surface-2);
  border-color: var(--danger);
}

.learning-analytics__debt-banner--ok {
  background: var(--surface-2);
  border-color: var(--border);
}

.learning-analytics__debt-content {
  display: flex;
  align-items: flex-start;
  gap: var(--space-12);
}

.learning-analytics__debt-icon {
  flex: none;
  color: var(--success-text);
}

.learning-analytics__debt-banner--alert .learning-analytics__debt-icon {
  color: var(--danger-text);
}

.learning-analytics__debt-info {
  min-width: 0;
  overflow-wrap: anywhere;
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.learning-analytics__debt-info strong {
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  color: var(--text-1);
}

.learning-analytics__debt-desc {
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  color: var(--text-2);
}

.learning-analytics__debt-chips {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}

.learning-analytics__debt-chip {
  display: inline-flex;
  flex-wrap: wrap;
  max-width: 100%;
  overflow-wrap: anywhere;
  align-items: center;
  gap: var(--space-6);
  background: var(--surface-2);
  border: var(--control-stroke) solid var(--border);
  padding: var(--space-4) var(--space-8);
  border-radius: var(--radius-card-s);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
}

.learning-analytics__chip-title {
  color: var(--text-1);
  font-weight: var(--type-body-small-emphasis-weight);
}

.learning-analytics__chip-due {
  color: var(--danger-text);
}
</style>
