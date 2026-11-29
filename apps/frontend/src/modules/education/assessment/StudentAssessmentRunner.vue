<script setup lang="ts">
import ActivityRunnerView from '@/modules/activity/ActivityRunnerView.vue';
import type { ActivityFinishedResult } from '@/modules/activity/activityApi';
import { studentSession } from '../student/session';

defineProps<{
  assessmentId?: string;
  attemptId?: string;
  assignmentId?: string;
  showClose?: boolean;
}>();

const emit = defineEmits<{
  finished: [result: ActivityFinishedResult];
  close: [];
}>();
</script>

<template>
  <ActivityRunnerView
    :organization-id="studentSession.organizationId"
    :participant-person-id="studentSession.personId"
    :activity-id="assessmentId"
    :attempt-id="attemptId"
    :assignment-id="assignmentId"
    :show-close="showClose"
    embedded
    @finished="emit('finished', $event)"
    @close="emit('close')"
  />
</template>
