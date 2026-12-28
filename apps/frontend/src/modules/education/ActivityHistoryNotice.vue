<script setup lang="ts">
import type { ActivityProgress } from './activityTypes';
import { useEducationI18n } from './i18n';

defineProps<{ progress: ActivityProgress }>();
const { t } = useEducationI18n();
</script>

<template>
  <p
    v-if="progress.historyTruncated"
    class="app-caption"
  >
    {{ t('education.activityHistoryLimit', { count: progress.historyLimit ?? 500 }) }}
  </p>
  <p
    v-if="progress.logicHistoryIncomplete"
    role="status"
    class="app-secondary-text"
  >
    {{ t('education.logicHistoryIncomplete') }}
  </p>
</template>
