<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { actT } from '@/modules/activity/activityI18n';
import { formatDateTime } from '@/shared/formatting/date';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import { useEducationI18n } from '../i18n';
import type { ActivityAttemptSummary } from '../student/api';
import type { ParentActivityResult } from '../parent/api';

type Result = ParentActivityResult &
  Partial<
    Pick<
      ActivityAttemptSummary,
      'startedAt' | 'speedMeasured' | 'wpm' | 'score' | 'correctAnswers' | 'totalRounds'
    >
  >;
defineProps<{ items: readonly Result[]; timezone: string; empty: string; canResume?: boolean }>();
const { t, locale } = useEducationI18n();
</script>

<template>
  <AppContentState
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
        <AppBadge
          v-if="item.speedMeasured === false"
          size="s"
          variant="warning"
        >
          {{ actT('typingSpeedUnconfirmed') }}
        </AppBadge>
        <AppBadge
          size="s"
          v-else-if="item.wpm != null"
          variant="primary"
        >
          {{ formatNumber(item.wpm, locale) }} {{ actT('typingWpm') }}
        </AppBadge>
        <AppBadge
          size="s"
          v-if="item.rawScore != null && item.maxScore != null"
          variant="primary"
        >
          {{ t('education.parentScore') }}: {{ formatNumber(item.rawScore, locale) }} /
          {{ formatNumber(item.maxScore, locale) }}
        </AppBadge>
        <AppBadge
          size="s"
          v-if="item.score != null"
          variant="primary"
        >
          <template v-if="item.correctAnswers != null && item.totalRounds != null">
            {{ formatNumber(item.correctAnswers, locale) }} /
            {{ formatNumber(item.totalRounds, locale) }} ·
          </template>
          {{ formatNumber(item.score, locale) }} {{ actT('score') }}
        </AppBadge>
        <AppBadge
          size="s"
          v-if="item.accuracy != null"
          variant="primary"
        >
          {{ formatPercent(item.accuracy, locale) }}
        </AppBadge>
        <AppBadge
          size="s"
          v-if="item.passed != null"
          :variant="item.passed ? 'success' : 'danger'"
        >
          {{ t(item.passed ? 'education.parentPassed' : 'education.parentNotPassed') }}
        </AppBadge>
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
