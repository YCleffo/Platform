<script setup lang="ts">
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import { personLabel } from '@/shared/formatting/person';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { computed } from 'vue';
import { resultStatusKey } from '../journal';
import { useEducationI18n } from '../i18n';
import type { HomeworkSubmission } from './api';
import HomeworkFiles from './HomeworkFiles.vue';
import HomeworkAttemptResult from './HomeworkAttemptResult.vue';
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
    <AppDisclosure
      v-for="version in versions"
      :key="version.id"
      class="edu-homework-version"
      :label="
        [
          `${t('education.homeworkVersion')} ${version.sequence}`,
          formatDateTime(version.submittedAt, locale, timezone),
          version.late ? t('education.homeworkLate') : '',
        ]
          .filter(Boolean)
          .join(' · ')
      "
    >
      <p class="app-secondary-text">
        {{ t('education.homeworkVersion') }} {{ version.assignmentVersion }}
      </p>
      <p class="app-multiline">{{ version.text }}</p>
      <HomeworkAttemptResult
        v-if="version.activityResult"
        :result="version.activityResult"
      />
      <HomeworkFiles
        :organization-id="organizationId"
        :assignment-id="assignmentId"
        :files="version.files"
        :title="t('education.homeworkAttachments')"
      />
    </AppDisclosure>
  </AppCard>
</template>
