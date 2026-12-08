<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import { useEducationI18n } from '../i18n';
import { isLearningAssignmentOpen } from './learningAssignments';
import { studentSession } from './session';
import type { StudentAssignment } from './api';

defineProps<{ items: readonly StudentAssignment[]; selectedId: string }>();
const { t, locale } = useEducationI18n();
function when(value: string): string {
  return new Intl.DateTimeFormat(locale.value, {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: studentSession.timezone,
  }).format(new Date(value));
}
</script>

<template>
  <AppPageSection
    v-if="items.length || selectedId"
    :title="t('education.activityAssignments')"
    :heading-level="3"
  >
    <template
      v-if="selectedId"
      #actions
    >
      <RouterLink
        :to="{ query: {} }"
        class="edu-link"
      >
        {{ t('education.practiceActivity') }}
      </RouterLink>
    </template>
    <ul
      v-if="items.length"
      class="edu-list"
    >
      <li
        v-for="assignment in items"
        :key="assignment.id"
        class="edu-list__item"
      >
        <div>
          <strong>{{ assignment.groupName ?? t('education.individualActivityAssignment') }}</strong>
          <p
            v-if="assignment.createdAt"
            class="edu-subtle"
          >
            {{ when(assignment.createdAt) }}
          </p>
        </div>
        <strong v-if="assignment.id === selectedId">
          {{ t('education.selectedActivityAssignment') }}
        </strong>
        <AppButton
          v-else-if="isLearningAssignmentOpen(assignment)"
          :to="{ query: { assignment: assignment.id } }"
          variant="soft"
        >
          {{ t('education.openActivity') }}
        </AppButton>
        <span v-else>{{ t('education.learningAssignmentUnavailable') }}</span>
      </li>
    </ul>
  </AppPageSection>
</template>
