<script setup lang="ts">
import { actT } from '@/modules/activity/activityI18n';
import { personLabel } from '@/shared/formatting/person';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { computed } from 'vue';
import { resultStatusKey } from '../journal';
import { useEducationI18n } from '../i18n';
import { formatPercent } from '@/shared/formatting/number';
import type { HomeworkSubmission } from './api';
import HomeworkFiles from './HomeworkFiles.vue';
const props = defineProps<{
  submission: HomeworkSubmission;
  organizationId: string;
  assignmentId: string;
  timezone: string;
}>();
const { t, locale } = useEducationI18n();
const versions = computed(() =>
  [...props.submission.versions].sort((a, b) => b.sequence - a.sequence),
);
</script>
<template>
  <AppCard
    as="section"
    stacked
  >
    <h2>{{ t('education.homeworkReviewHistory') }}</h2>
    <article
      v-for="review in submission.reviews"
      :key="review.id"
    >
      <strong>
        {{
          t(
            review.decision === 'accepted'
              ? 'education.homeworkAccepted'
              : 'education.homeworkReturned',
          )
        }}
      </strong>
      <p class="app-secondary-text">
        {{ formatDateTime(review.createdAt, locale, timezone) }}
        <span v-if="review.resultStatus">
          ·
          {{ t(`education.${resultStatusKey(review.resultStatus)}`) }}
        </span>
      </p>
      <p class="app-multiline">{{ review.comment }}</p>
      <p
        v-if="review.teacherName !== undefined"
        class="app-secondary-text"
      >
        {{ personLabel(review.teacherName) }}
      </p>
    </article>
    <h2>{{ t('education.homeworkAnswerHistory') }}</h2>
    <details
      v-for="version in versions"
      :key="version.id"
      class="edu-homework-version"
    >
      <summary>
        {{ t('education.homeworkVersion') }} {{ version.sequence }} ·
        {{ formatDateTime(version.submittedAt, locale, timezone) }}
        <span v-if="version.late">· {{ t('education.homeworkLate') }}</span>
      </summary>
      <p class="app-secondary-text">
        {{ t('education.homeworkVersion') }} {{ version.assignmentVersion }}
      </p>
      <p class="app-multiline">{{ version.text }}</p>
      <p v-if="version.activityResult">
        {{
          version.activityResult.wpm !== undefined
            ? `${version.activityResult.wpm} ${actT('typingWpm')}`
            : `${version.activityResult.score} ${actT('score')}`
        }}
        · {{ formatPercent(version.activityResult.accuracy, locale) }} ·
        {{ version.activityResult.errors }}
        {{ t('education.errors') }}
      </p>
      <HomeworkFiles
        :organization-id="organizationId"
        :assignment-id="assignmentId"
        :files="version.files"
        :title="t('education.homeworkAttachments')"
      />
    </details>
  </AppCard>
</template>
