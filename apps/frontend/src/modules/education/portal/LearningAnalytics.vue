<script setup lang="ts">
import AppBarChart from '@/shared/ui/data/AppBarChart.vue';
import AppMetricGrid from '@/shared/ui/data/AppMetricGrid.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import type { ChartRow } from '@/shared/ui/data/AppBarChart.vue';
import EducationLessonList from '../EducationLessonList.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import type { RouteLocationRaw } from 'vue-router';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { AppIcon } from '@/shared/ui/icons';
import { formatDate } from '@/shared/formatting/date';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import { computed } from 'vue';
import { useEducationI18n } from '../i18n';
import type { AttendanceTotals, ParentHomework } from '../parent/api';
import type { PortalLesson } from '../educationTypes';

const props = withDefaults(
  defineProps<{
    attendance?: AttendanceTotals | null;
    results?: readonly PortalLesson[];
    lessonLink?: (id: string) => RouteLocationRaw;
    homework?: readonly Pick<
      ParentHomework,
      'id' | 'title' | 'dueAt' | 'submissionState' | 'status'
    >[];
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

const attendanceRows = computed<ChartRow[]>(() =>
  props.attendance
    ? [
        {
          key: 'present',
          label: t('education.present'),
          value: props.attendance.present,
          tone: 'success',
        },
        {
          key: 'absent',
          label: t('education.absentStatus'),
          value: props.attendance.absent,
          tone: 'danger',
        },
        {
          key: 'pending',
          label: t('education.pending'),
          value: props.attendance.pending,
          tone: 'muted',
        },
      ]
    : [],
);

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
const resultRows = computed<ChartRow[]>(() => [
  {
    key: 'mastered',
    label: t('education.mastered'),
    value: resultCounts.value.mastered,
    tone: 'success',
  },
  {
    key: 'developing',
    label: t('education.developing'),
    value: resultCounts.value.developing,
    tone: 'info',
  },
  {
    key: 'needs_support',
    label: t('education.needsSupport'),
    value: resultCounts.value.needs_support,
    tone: 'warning',
  },
]);

const nowTime = Date.now();
const homeworkDebts = computed(() => {
  return props.homework.filter((hw) => {
    if (hw.status !== 'PUBLISHED') return false;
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
    <AppMetricGrid density="wide">
      <AppCard
        v-if="attendance"
        stacked
        :heading="t('education.parentAttendanceAnalytics')"
        as="article"
      >
        <template #status>
          <AppBadge
            class="learning-analytics__score-pill"
            :variant="
              attendanceRate === null ? 'neutral' : attendanceRate >= 85 ? 'success' : 'danger'
            "
          >
            {{ formatPercent(attendanceRate, locale) }}
          </AppBadge>
        </template>
        <AppBarChart
          layout="stacked"
          :label="t('education.parentAttendanceAnalytics')"
          :rows="attendanceRows"
          :basis="attendance.total"
        />
        <p class="app-secondary-text">
          {{ t('education.totalLessons') }}: {{ formatNumber(attendance.total, locale) }}
        </p>
      </AppCard>

      <AppCard
        v-if="results"
        stacked
        :heading="t('education.parentAcademicAnalytics')"
        as="article"
      >
        <AppBarChart
          v-if="resultCounts.mastered + resultCounts.developing + resultCounts.needs_support"
          layout="stacked"
          basis="total"
          :label="t('education.parentAcademicAnalytics')"
          :rows="resultRows"
        />
        <p
          v-else
          class="app-secondary-text"
        >
          {{ t('education.noResultsYet') }}
        </p>
      </AppCard>
    </AppMetricGrid>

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
