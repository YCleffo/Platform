<script setup lang="ts">
import { computed } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppMetadataList from '@/shared/ui/surfaces/AppMetadataList.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { useEducationI18n } from '../i18n';
import type { HomeworkAssignment } from './api';

const props = defineProps<{
  assignment: HomeworkAssignment;
  timezone: string;
  lessonTo?: RouteLocationRaw;
  overdue?: boolean;
}>();
const { t, locale } = useEducationI18n();
const metadata = computed(() => [
  {
    label: t('education.homeworkDue'),
    value: props.assignment.dueAt
      ? formatDateTime(props.assignment.dueAt, locale.value, props.timezone)
      : t('education.homeworkNoDue'),
  },
]);
</script>

<template>
  <AppPageSection :title="t('common.instructions')">
    <p
      v-if="assignment.description"
      class="app-multiline"
    >
      {{ assignment.description }}
    </p>
    <p class="app-multiline">{{ assignment.instructions }}</p>
    <AppMetadataList
      :items="metadata"
      :columns="1"
    >
      <template #value="{ value }">
        {{ value }}
        <strong
          v-if="overdue"
          class="app-feedback-error"
        >
          · {{ t('education.homeworkOverdue') }}
        </strong>
        <span v-if="assignment.allowLate">· {{ t('education.homeworkLateAllowed') }}</span>
      </template>
    </AppMetadataList>
    <slot name="activity" />
    <AppButton
      v-if="lessonTo"
      :to="lessonTo"
      variant="ghost"
      size="s"
    >
      {{ t('education.lesson') }}
    </AppButton>
    <slot />
  </AppPageSection>
</template>
