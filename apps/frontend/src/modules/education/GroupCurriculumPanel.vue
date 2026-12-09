<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import { computed, ref, useId } from 'vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import { educationApi } from './api';
import { useEducationWorkspace } from './workspace';
import { useEducationResource, useEducationMutation } from './resources';
import { useEducationI18n } from './i18n';
import EducationState from './EducationState.vue';
import EducationActionError from './EducationActionError.vue';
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
        class="edu-link"
      >
        {{ t('education.programs') }}
      </RouterLink>
    </template>
    <EducationState
      :loading="loading && !data"
      :error="error"
      @retry="refresh"
    />
    <template v-if="data">
      <p
        v-if="!data.assigned.items.length"
        class="edu-subtle"
      >
        {{ t('education.noAssignedPrograms') }}
      </p>
      <div
        v-for="program in data.progress.programs"
        :key="program.assignmentId"
      >
        <strong>{{ program.name }}</strong>
        <div class="edu-progress">
          <progress
            :value="program.completedLessons"
            :max="program.totalLessons || 1"
            :aria-label="program.name"
          ></progress>
          <span>
            {{ program.completedLessons }} / {{ program.totalLessons }} · {{ program.percent }}%
          </span>
        </div>
        <ul class="edu-module__lessons">
          <li
            v-for="m in program.modules"
            :key="m.id ?? m.name"
          >
            <div>
              <strong>{{ m.name }}</strong>
              <p class="edu-subtle">
                {{ m.completedLessons }} / {{ m.totalLessons }} · {{ m.percent }}%
              </p>
            </div>
          </li>
        </ul>
      </div>
      <form
        v-if="!archived && programs.length"
        class="edu-form"
        @submit.prevent="assign"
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
          class="edu-subtle"
        >
          {{ t('education.catalogHistoryHint') }}
        </p>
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
      </form>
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
    <EducationActionError
      :error="actionError"
      :uncertain="uncertain"
      @retry="refresh"
    />
  </AppPageSection>
</template>
