<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import CurriculumProgressList from './CurriculumProgressList.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import { computed, ref, useId } from 'vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import { educationApi } from './api';
import { useEducationWorkspace } from './workspace';
import { useEducationFeedback, useEducationResource, useEducationMutation } from './resources';
import { useEducationI18n } from './i18n';
const { stateError, actionFailure } = useEducationFeedback();

const props = defineProps<{ groupId: string; archived?: boolean }>();
const workspace = useEducationWorkspace();
const { t } = useEducationI18n();
const programId = ref('');
const historyHintId = useId();
const { data, loading, error, refresh } = useEducationResource(
  async (org, signal) => {
    const [catalog, assigned, progress] = await Promise.all([
      educationApi.programs(org, 0, signal),
      educationApi.groupPrograms(org, props.groupId, signal),
      educationApi.groupProgress(org, props.groupId, signal),
    ]);
    return { catalog, assigned, progress };
  },
  [() => props.groupId],
);
const programs = computed(() => data.value?.catalog.items.filter((p) => !p.archivedAt) ?? []);
const mutation = useEducationMutation();
const { busy, error: actionError, uncertain } = mutation;
async function assign(): Promise<void> {
  if (props.archived || !programs.value.some(({ id }) => id === programId.value)) return;
  await mutation.run(
    () => educationApi.assignProgram(workspace.organizationId, props.groupId, programId.value),
    () => refresh(),
  );
}
</script>
<template>
  <AppPageSection
    :title="t('education.assignedPrograms')"
    padding="compact"
  >
    <template #actions>
      <RouterLink
        to="/programs"
        class="app-compact-link"
      >
        {{ t('education.programs') }}
      </RouterLink>
    </template>
    <AppContentState
      :loading="loading && !data"
      v-bind="stateError(error)"
      retry
      @retry="refresh"
    />
    <template v-if="data">
      <p
        v-if="!data.assigned.items.length"
        class="app-secondary-text"
      >
        {{ t('education.noAssignedPrograms') }}
      </p>
      <CurriculumProgressList :programs="data.progress.programs" />
      <AppFormPage
        v-if="!archived && programs.length"
        width="full"
        :submitting="busy"
        :submit-disabled="!programId || uncertain"
        @submit="assign"
      >
        <AppDropdown
          id="group-program"
          v-model="programId"
          :label="t('education.program')"
          show-label
          size="s"
          :aria-describedby="historyHintId"
          :options="programs.map((p) => ({ value: p.id, label: p.name }))"
          :disabled="busy || uncertain"
        />
        <p
          :id="historyHintId"
          class="app-secondary-text"
        >
          {{ t('education.catalogHistoryHint') }}
        </p>
        <template #actions>
          <AppButton
            leading-icon="check"
            type="submit"
            :disabled="!programId || busy || uncertain"
            variant="soft"
            size="s"
            touch-target="compact"
          >
            {{ t('education.assignProgram') }}
          </AppButton>
        </template>
      </AppFormPage>
      <AppButton
        leading-icon="plus"
        v-if="!archived && data.assigned.items.length"
        :to="`/lessons/new?group=${groupId}`"
        variant="soft"
        size="s"
        touch-target="compact"
      >
        {{ t('education.createLesson') }}
      </AppButton>
    </template>
    <AppErrorState
      inline
      v-bind="actionFailure(actionError, uncertain)"
      @retry="refresh"
    />
  </AppPageSection>
</template>
