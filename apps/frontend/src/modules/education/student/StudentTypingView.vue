<script setup lang="ts">
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { activityApi } from '@/modules/activity/activityApi';
import ActivityRunnerView from '@/modules/activity/ActivityRunnerView.vue';
import { invalidateEducationCache } from '../cache';
import { homeworkApi } from '../homework/api';
import { useOrganizationMutation, useOrganizationResource } from '../organizationResource';
import { useEducationI18n } from '../i18n';
import EducationState from '../EducationState.vue';
import StudentLearningAssignments from './StudentLearningAssignments.vue';
import { useLearningAssignments } from './learningAssignments';
import { studentSession } from './session';

const { t } = useEducationI18n();
const org = computed(() => studentSession.organizationId);
const route = useRoute();
const router = useRouter();

const homeworkId = computed(() =>
  typeof route.query.homework === 'string' ? route.query.homework : '',
);
const attemptId = computed(() =>
  typeof route.query.attempt === 'string' ? route.query.attempt : '',
);
const learning = useLearningAssignments('platform-typing', () => homeworkId.value);
const assigned = useOrganizationResource(
  () => org.value,
  (organization, signal) =>
    homeworkId.value
      ? homeworkApi.studentDetail(organization, homeworkId.value, signal)
      : Promise.resolve(null),
  [homeworkId],
);
const bootstrap = useOrganizationResource(
  () => (homeworkId.value ? '' : org.value),
  activityApi.bootstrapTyping,
);
const attachment = useOrganizationMutation(
  () => org.value,
  () => homeworkId.value,
);

const canRunAssigned = computed(
  () =>
    assigned.data.value?.assignment.status === 'PUBLISHED' &&
    assigned.data.value.assignment.activityCode === 'platform-typing' &&
    Boolean(assigned.data.value.recipient.activityAssignmentId) &&
    ['NOT_STARTED', 'IN_PROGRESS', 'RETURNED'].includes(assigned.data.value.submission.state),
);
const assignmentId = computed(() =>
  homeworkId.value
    ? (assigned.data.value?.recipient.activityAssignmentId ?? undefined)
    : learning.selected.value?.id,
);
const activityId = computed(() =>
  homeworkId.value
    ? (assigned.data.value?.recipient.activityId ?? undefined)
    : (learning.selected.value?.activityId ?? bootstrap.data.value?.id),
);
const canRun = computed(() => (homeworkId.value ? canRunAssigned.value : learning.allowed.value));

function started(id: string): void {
  if (route.query.attempt !== id) {
    void router.replace({ query: { ...route.query, attempt: id } });
  }
}

async function finished(result: { attemptId: string }): Promise<void> {
  if (homeworkId.value && org.value) {
    const organization = org.value;
    const homework = homeworkId.value;
    await attachment.run(
      () => homeworkApi.attachActivity(organization, homework, result.attemptId),
      (value) => {
        assigned.data.value = value;
      },
    );
  }
  invalidateEducationCache([
    'homework',
    'student',
    'students',
    'groups',
    'lessons',
    'messages',
    'header',
  ]);
}
</script>

<template>
  <AppPage>
    <template #header>
      <AppPageHeader
        class="edu-page-title"
        title="Platform Typing"
      >
        <template #actions>
          <RouterLink
            to="/student/activities"
            class="app-compact-link"
          >
            {{ t('education.activities') }}
          </RouterLink>
        </template>
      </AppPageHeader>
    </template>

    <template v-if="homeworkId">
      <RouterLink
        :to="`/student/homework/${homeworkId}`"
        class="app-compact-link"
      >
        {{ t('education.homeworkBack') }}
      </RouterLink>
      <p>{{ t('education.homeworkAssignedTyping') }}</p>
      <EducationState
        :loading="assigned.loading.value"
        :error="assigned.error.value"
        @retry="assigned.refresh"
      />
      <p v-if="assigned.data.value">
        {{ assigned.data.value.assignment.title }} · {{ t('education.homeworkMaxAttempts') }}:
        {{ assigned.data.value.assignment.maxAttempts }}
      </p>
    </template>

    <template v-else>
      <StudentLearningAssignments
        :items="learning.items.value"
        :selected-id="learning.id.value"
      />
      <EducationState
        :loading="learning.loading.value"
        :error="learning.error.value"
        @retry="learning.refresh"
      />
      <p
        v-if="!learning.allowed.value && !learning.loading.value && !learning.error.value"
        class="app-secondary-text"
      >
        {{ t('education.learningAssignmentUnavailable') }}
      </p>
    </template>

    <EducationState
      :loading="bootstrap.loading.value"
      :error="bootstrap.error.value"
      @retry="bootstrap.refresh"
    />

    <p
      v-if="homeworkId && assigned.data.value && !canRunAssigned"
      class="app-secondary-text"
    >
      {{ t('education.homeworkLocked') }}
    </p>

    <EducationState :error="attachment.error.value" />
    <ActivityRunnerView
      v-if="canRun && activityId"
      :key="`${org}:${homeworkId}:${learning.id.value}`"
      :organization-id="org"
      :participant-person-id="studentSession.personId"
      :activity-id="activityId"
      :assignment-id="assignmentId"
      :attempt-id="attemptId || undefined"
      embedded
      @started="started"
      @finished="finished"
    />
  </AppPage>
</template>
