<script setup lang="ts">
import { actT } from '@/modules/activity/activityI18n';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { activityApi } from '@/modules/activity/activityApi';
import ActivityRunnerView from '@/modules/activity/ActivityRunnerView.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { invalidateEducationCache } from '../cache';
import { homeworkApi } from '../homework/api';
import { useOrganizationMutation, useOrganizationResource } from '../organizationResource';
import { useEducationI18n } from '../i18n';
import EducationState from '../EducationState.vue';
import StudentLearningAssignments from './StudentLearningAssignments.vue';
import { useLearningAssignments } from './learningAssignments';
import { studentPortalApi } from './api';
import { studentSession } from './session';

const { t, locale } = useEducationI18n();
const languageOptions = [
  { value: 'ru', label: 'RU' },
  { value: 'en', label: 'EN' },
];
const difficultyOptions = [
  { value: '1', label: '1' },
  { value: '2', label: '2' },
  { value: '3', label: '3' },
];
const roundOptions = [
  { value: '5', label: '5' },
  { value: '8', label: '8' },
  { value: '10', label: '10' },
];
const route = useRoute();
const router = useRouter();
const org = computed(() => studentSession.organizationId);

const homeworkId = computed(() =>
  typeof route.query.homework === 'string' ? route.query.homework : '',
);
const learning = useLearningAssignments('platform-logic', () => homeworkId.value);
const attemptId = computed(() =>
  typeof route.query.attempt === 'string' ? route.query.attempt : '',
);

const assigned = useOrganizationResource(
  () => org.value,
  (organization, signal) =>
    homeworkId.value
      ? homeworkApi.studentDetail(organization, homeworkId.value, signal)
      : Promise.resolve(null),
  [homeworkId],
);
const attachment = useOrganizationMutation(
  () => org.value,
  () => homeworkId.value,
);

const canRunAssigned = computed(
  () =>
    assigned.data.value?.assignment.status === 'PUBLISHED' &&
    assigned.data.value.assignment.activityCode === 'platform-logic' &&
    ['NOT_STARTED', 'IN_PROGRESS', 'RETURNED'].includes(assigned.data.value.submission.state),
);

const pending = useOrganizationResource(() => org.value, studentPortalApi.home);
const resumable = computed(() =>
  (pending.data.value?.pendingAttempts ?? []).filter(
    (a) =>
      a.activityCode === 'platform-logic' &&
      a.status === 'running' &&
      (a.assignmentId ?? '') === (learning.selected.value?.id ?? ''),
  ),
);

const bootstrap = useOrganizationResource(
  () => (homeworkId.value ? '' : org.value),
  (organization, signal) => activityApi.bootstrapPlugin(organization, 'platform-logic', signal),
);
const runner = ref<InstanceType<typeof ActivityRunnerView> | null>(null);
const practiceLanguage = ref<'ru' | 'en'>('ru');
const practiceDifficulty = ref<number>(1);
const practiceRounds = ref<number>(5);

const resolvedAssignmentId = computed(() =>
  homeworkId.value
    ? (assigned.data.value?.recipient.activityAssignmentId ?? undefined)
    : (learning.selected.value?.id ?? undefined),
);
const activityId = computed(() =>
  homeworkId.value
    ? (assigned.data.value?.recipient.activityId ?? undefined)
    : (learning.selected.value?.activityId ?? bootstrap.data.value?.id),
);

const practiceConfig = computed(() => ({
  language: practiceLanguage.value,
  difficulty: practiceDifficulty.value,
  rounds: practiceRounds.value,
}));

const canMountRunner = computed(
  () =>
    Boolean(org.value && activityId.value) &&
    (homeworkId.value
      ? Boolean(canRunAssigned.value && resolvedAssignmentId.value)
      : Boolean(learning.allowed.value)),
);

function started(id: string): void {
  if (route.query.attempt !== id) {
    void router.replace({ query: { ...route.query, attempt: id } });
  }
}

function restartPractice(): void {
  runner.value?.restartPractice(practiceConfig.value);
}

async function onFinished(result: { attemptId: string }): Promise<void> {
  if (homeworkId.value && org.value && result.attemptId) {
    const organization = org.value;
    const homework = homeworkId.value;
    await attachment.run(
      () => homeworkApi.attachActivity(organization, homework, result.attemptId),
      (value) => {
        assigned.data.value = value;
      },
    );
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
  await pending.refresh();
}
</script>

<template>
  <AppPage>
    <template #header>
      <AppPageHeader
        class="edu-page-title"
        title="Platform Logic"
      >
        <template #actions>
          <RouterLink
            :to="homeworkId ? `/student/homework/${homeworkId}` : '/student/activities'"
            class="app-compact-link"
          >
            {{ t('education.back') }}
          </RouterLink>
        </template>
      </AppPageHeader>
    </template>

    <template v-if="homeworkId">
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
      <AppCard
        v-if="learning.allowed.value && !learning.selected.value"
        class="edu-logic-practice-bar"
      >
        <AppDropdown
          id="logic-practice-language"
          v-model="practiceLanguage"
          :label="t('education.language')"
          :options="languageOptions"
          show-label
        />
        <AppDropdown
          id="logic-practice-difficulty"
          :model-value="String(practiceDifficulty)"
          :label="actT('difficulty')"
          :options="difficultyOptions"
          show-label
          @update:model-value="practiceDifficulty = Number($event)"
        />
        <AppDropdown
          id="logic-practice-rounds"
          :model-value="String(practiceRounds)"
          :label="t('education.rounds')"
          :options="roundOptions"
          show-label
          @update:model-value="practiceRounds = Number($event)"
        />
        <AppButton
          variant="secondary"
          :disabled="!canMountRunner"
          @click="restartPractice"
        >
          {{ t('education.nextExercise') }}
        </AppButton>
      </AppCard>
    </template>

    <AppPageSection
      v-if="!attemptId && !homeworkId && learning.allowed.value && resumable.length"
      :title="t('education.unfinishedAttempts')"
      :heading-level="3"
    >
      <AppButton
        v-for="attempt in resumable"
        :key="attempt.id"
        :to="{ query: { ...route.query, attempt: attempt.id } }"
        variant="soft"
      >
        {{ t('education.restoreAttempt') }} ·
        {{ formatDateTime(attempt.startedAt, locale, studentSession.timezone) }}
      </AppButton>
    </AppPageSection>

    <EducationState
      :loading="bootstrap.loading.value"
      :error="bootstrap.error.value"
      @retry="bootstrap.refresh"
    />

    <EducationState :error="attachment.error.value" />
    <ActivityRunnerView
      v-if="canMountRunner"
      ref="runner"
      :key="`${org}:${homeworkId}:${learning.id.value}:${resolvedAssignmentId ?? 'open'}`"
      :organization-id="org"
      :participant-person-id="studentSession.personId"
      :activity-id="activityId"
      :assignment-id="resolvedAssignmentId"
      :attempt-id="attemptId || undefined"
      :initial-config="resolvedAssignmentId ? undefined : practiceConfig"
      embedded
      @started="started"
      @finished="onFinished"
    />

    <p
      v-if="homeworkId && assigned.data.value && !canRunAssigned"
      class="app-secondary-text"
    >
      {{ t('education.homeworkLocked') }}
    </p>
  </AppPage>
</template>

<style scoped>
.edu-logic-practice-bar {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-12);
  align-items: flex-end;
}
</style>
