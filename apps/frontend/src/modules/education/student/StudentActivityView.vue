<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { useEducationFeedback } from '../resources';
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
import { useStudentActivityCatalog } from '../activityCatalog';
import { homeworkActivityCode } from '../activityTypes';
import { homeworkApi } from '../homework/api';
import {
  useOrganizationMutation,
  useOrganizationResource,
} from '@/shared/composables/useOrganizationResource';
import { useEducationI18n } from '../i18n';
import StudentLearningAssignments from './StudentLearningAssignments.vue';
import { type StudentActivityCode, useLearningAssignments } from './learningAssignments';
import { studentPortalApi } from './api';
import { studentRunnerContext, studentSession } from './session';
const { stateError } = useEducationFeedback();

const { t, locale } = useEducationI18n();
const props = defineProps<{ plugin: StudentActivityCode }>();
const logic = computed(() => props.plugin === 'platform-logic');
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
const catalog = useStudentActivityCatalog();
const available = computed(
  () => catalog.has(props.plugin) && (!route.params?.code || route.params.code === props.plugin),
);

const homeworkId = computed(() =>
  typeof route.query.homework === 'string' ? route.query.homework : '',
);
const learning = useLearningAssignments(
  () => props.plugin,
  () => homeworkId.value,
  () => available.value,
);
const attemptId = computed(() =>
  typeof route.query.attempt === 'string' ? route.query.attempt : '',
);

const assigned = useOrganizationResource(
  () => (available.value && homeworkId.value ? org.value : ''),
  (organization, signal) => homeworkApi.studentDetail(organization, homeworkId.value, signal),
  [homeworkId],
);
const attachment = useOrganizationMutation(
  () => org.value,
  () => `${props.plugin}:${homeworkId.value}`,
);

const canRunAssigned = computed(
  () =>
    available.value &&
    assigned.data.value?.assignment.status === 'PUBLISHED' &&
    homeworkActivityCode(assigned.data.value.assignment) === props.plugin &&
    Boolean(assigned.data.value.recipient.activityAssignmentId) &&
    ['NOT_STARTED', 'IN_PROGRESS', 'RETURNED'].includes(assigned.data.value.submission.state),
);

const pending = useOrganizationResource(
  () => (available.value && logic.value && !homeworkId.value ? org.value : ''),
  studentPortalApi.home,
);
const resumable = computed(() =>
  (pending.data.value?.pendingAttempts ?? []).filter(
    (a) =>
      a.activityCode === props.plugin &&
      a.status === 'running' &&
      (a.assignmentId ?? '') === (learning.selected.value?.id ?? ''),
  ),
);

const bootstrap = useOrganizationResource(
  () => (!available.value || homeworkId.value || learning.id.value ? '' : org.value),
  (organization, signal) => activityApi.bootstrapPlugin(organization, props.plugin, signal),
  [() => props.plugin],
);
const runner = ref<InstanceType<typeof ActivityRunnerView> | null>(null);
const practiceLanguage = ref<'ru' | 'en'>(locale.value === 'en' ? 'en' : 'ru');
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

const practiceConfig = computed(() =>
  logic.value && !resolvedAssignmentId.value
    ? {
        language: practiceLanguage.value,
        difficulty: practiceDifficulty.value,
        rounds: practiceRounds.value,
      }
    : undefined,
);

const canMountRunner = computed(
  () =>
    available.value &&
    Boolean(org.value && activityId.value) &&
    (homeworkId.value ? canRunAssigned.value : learning.allowed.value),
);

function started(id: string): void {
  if (route.query.attempt !== id) {
    void router.replace({ query: { ...route.query, attempt: id } });
  }
}

function restartPractice(): void {
  if (practiceConfig.value) runner.value?.restartPractice(practiceConfig.value);
}

async function onFinished(result: { attemptId: string }): Promise<void> {
  if (homeworkId.value && canRunAssigned.value && org.value && result.attemptId) {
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
  if (logic.value && !homeworkId.value) await pending.refresh();
}
</script>

<template>
  <AppPage
    :loading="!available && catalog.loading.value"
    v-bind="stateError(catalog.error.value)"
    :empty="
      !available && !catalog.loading.value && !catalog.error.value
        ? actT('activityUnavailable')
        : null
    "
    @retry="catalog.refresh"
  >
    <template #header>
      <AppPageHeader
        class="edu-page-title"
        :title="t(logic ? 'education.platformLogic' : 'education.platformTyping')"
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
      <p v-if="!logic">{{ t('education.homeworkAssignedTyping') }}</p>
      <AppContentState
        :loading="assigned.loading.value"
        v-bind="stateError(assigned.error.value)"
        retry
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
      <AppContentState
        :loading="learning.loading.value"
        v-bind="stateError(learning.error.value)"
        retry
        @retry="learning.refresh"
      />
      <p
        v-if="!learning.allowed.value && !learning.loading.value && !learning.error.value"
        class="app-secondary-text"
      >
        {{ t('education.learningAssignmentUnavailable') }}
      </p>
      <AppCard
        v-if="logic && learning.allowed.value && !learning.selected.value"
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

    <AppContentState
      :loading="bootstrap.loading.value"
      v-bind="stateError(bootstrap.error.value)"
      retry
      @retry="bootstrap.refresh"
    />

    <AppContentState v-bind="stateError(attachment.error.value)" />
    <ActivityRunnerView
      v-if="canMountRunner"
      ref="runner"
      :key="`${plugin}:${org}:${homeworkId}:${resolvedAssignmentId ?? 'open'}`"
      v-bind="studentRunnerContext"
      :activity-id="activityId"
      :assignment-id="resolvedAssignmentId"
      :attempt-id="attemptId || undefined"
      :initial-config="practiceConfig"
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
