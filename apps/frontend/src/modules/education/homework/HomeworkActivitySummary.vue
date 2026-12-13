<script setup lang="ts">
import { computed } from 'vue';
import { formatNumber, formatUnit } from '@/shared/formatting/number';
import { activityLabelKey } from '../activityTypes';
import { useEducationI18n } from '../i18n';
import type { HomeworkAssignment } from './api';

const props = defineProps<{ assignment: HomeworkAssignment }>();
const { t, locale } = useEducationI18n();
const policies = {
  first: 'education.homeworkFirst',
  best: 'education.homeworkBest',
  latest: 'education.homeworkLatest',
} as const;
const summary = computed(() => {
  const { activityCode, activityConfig, maxAttempts, attemptPolicy, type } = props.assignment;
  const code = type === 'typing' ? 'platform-typing' : activityCode;
  const parts = [t(activityLabelKey(code))];
  if (activityConfig.timeLimitSeconds) {
    parts.push(formatUnit(activityConfig.timeLimitSeconds, 'second', locale.value));
  } else if (activityConfig.rounds) {
    parts.push(
      `${formatNumber(activityConfig.rounds, locale.value)} ${t('education.logicRounds')}`,
    );
  }
  if (activityConfig.language) parts.push(activityConfig.language.toUpperCase());
  parts.push(
    `${t('education.homeworkMaxAttempts')}: ${formatNumber(maxAttempts, locale.value)}`,
    t(policies[attemptPolicy]),
  );
  return parts.join(' · ');
});
</script>

<template>
  <p>{{ summary }}</p>
</template>
