<script setup lang="ts">
import { actT } from '@/modules/activity/activityI18n';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import { useEducationI18n } from '../i18n';
import type { HomeworkActivityResult } from './api';

defineProps<{ result: HomeworkActivityResult }>();
const { t, locale } = useEducationI18n();
</script>

<template>
  <p>
    <strong>
      {{ t('education.homeworkActivityResult') }}:
      <template v-if="result.speedMeasured === false">
        {{ actT('typingSpeedUnconfirmed') }}
      </template>
      <template v-else-if="result.wpm != null">
        {{ formatNumber(result.wpm, locale) }} {{ actT('typingWpm') }}
      </template>
      <template v-else>{{ formatNumber(result.score, locale) }} {{ actT('score') }}</template>
    </strong>
    · {{ formatPercent(result.accuracy, locale) }} · {{ formatNumber(result.errors, locale) }}
    {{ t('education.errors') }}
  </p>
</template>
