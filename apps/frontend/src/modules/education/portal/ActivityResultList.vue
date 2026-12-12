<script setup lang="ts">
import { actT } from '@/modules/activity/activityI18n';
import { formatDateTime } from '@/shared/formatting/date';
import { formatPercent } from '@/shared/formatting/number';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import EducationState from '../EducationState.vue';
import EducationStatusBadge from '../EducationStatusBadge.vue';
import { useEducationI18n } from '../i18n';
import type { ActivityAttemptSummary } from '../student/api';
import type { ParentActivityResult } from '../parent/api';

type Result = ParentActivityResult &
  Partial<
    Pick<ActivityAttemptSummary, 'startedAt' | 'wpm' | 'score' | 'correctAnswers' | 'totalRounds'>
  >;
defineProps<{ items: readonly Result[]; timezone: string; empty: string; canResume?: boolean }>();
const { t, locale } = useEducationI18n();
</script>

<template>
  <EducationState
    v-if="!items.length"
    :empty="empty"
  />
  <AppItemList v-else>
    <li
      v-for="(item, index) in items"
      :key="item.id ?? index"
      class="app-item-list__row"
    >
      <div class="app-item-list__main">
        <strong>{{ item.activityName }}</strong>
        <time
          v-if="item.finishedAt || item.startedAt"
          class="app-secondary-text"
          :datetime="item.finishedAt ?? item.startedAt"
        >
          {{ formatDateTime(item.finishedAt ?? item.startedAt, locale, timezone) }}
        </time>
      </div>
      <div class="app-inline-actions">
        <EducationStatusBadge
          v-if="item.wpm != null"
          variant="primary"
        >
          {{ item.wpm }} {{ actT('typingWpm') }}
        </EducationStatusBadge>
        <EducationStatusBadge
          v-if="item.rawScore != null && item.maxScore != null"
          variant="primary"
        >
          {{ t('education.parentScore') }}: {{ item.rawScore }} / {{ item.maxScore }}
        </EducationStatusBadge>
        <EducationStatusBadge
          v-if="item.score != null"
          variant="primary"
        >
          <template v-if="item.correctAnswers != null && item.totalRounds != null">
            {{ item.correctAnswers }} / {{ item.totalRounds }} ·
          </template>
          {{ item.score }} {{ actT('score') }}
        </EducationStatusBadge>
        <EducationStatusBadge
          v-if="item.accuracy != null"
          variant="primary"
        >
          {{ formatPercent(item.accuracy, locale) }}
        </EducationStatusBadge>
        <EducationStatusBadge
          v-if="item.passed != null"
          :variant="item.passed ? 'success' : 'danger'"
        >
          {{ t(item.passed ? 'education.parentPassed' : 'education.parentNotPassed') }}
        </EducationStatusBadge>
        <RouterLink
          v-if="
            canResume &&
            item.status === 'running' &&
            item.activityCode === 'platform-logic' &&
            item.id
          "
          :to="{
            name: 'education-student-logic',
            params: { code: item.activityCode },
            query: { attempt: item.id },
          }"
          class="app-compact-link"
        >
          {{ t('education.restoreAttempt') }}
        </RouterLink>
        <span
          v-else-if="
            item.status && ['running', 'finished', 'failed', 'expired'].includes(item.status)
          "
        >
          {{ t(`education.attempt_${item.status}`) }}
        </span>
      </div>
    </li>
  </AppItemList>
</template>
