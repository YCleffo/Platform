<script setup lang="ts">
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import { computed, ref, watch } from 'vue';
import { educationApi } from './api';
import { useEducationWorkspace } from './workspace';
import { useEducationResource, useEducationMutation } from './resources';
import { useEducationI18n } from './i18n';
import EducationState from './EducationState.vue';
import EducationActionError from './EducationActionError.vue';
const props = defineProps<{ groupId: string; archived?: boolean }>();
const workspace = useEducationWorkspace();
const { t } = useEducationI18n();
const selected = ref<string[]>([]);
const { data, loading, error, refresh } = useEducationResource(
  (org, signal) => educationApi.groupTeachers(org, props.groupId, signal),
  [() => props.groupId],
);
const canEdit = computed(() => !!data.value?.canAssign && !props.archived);
const teachers = computed(
  () => data.value?.items.filter((item) => canEdit.value || item.assigned) ?? [],
);
watch(data, (value) => {
  if (value)
    selected.value = value.items.filter((item) => item.assigned).map((item) => item.accountId);
});
const mutation = useEducationMutation();
const { busy, error: actionError, uncertain } = mutation;
async function save(): Promise<void> {
  await mutation.run(
    () => educationApi.assignTeachers(workspace.organizationId, props.groupId, selected.value),
    () => refresh(),
  );
}
function setTeacher(accountId: string, checked: boolean): void {
  selected.value = checked
    ? [...new Set([...selected.value, accountId])]
    : selected.value.filter((id) => id !== accountId);
}
</script>
<template>
  <AppPageSection
    :title="t('education.teacherAssignments')"
    padding="compact"
  >
    <EducationState
      :loading="loading && !data"
      :error="error"
      @retry="refresh"
    />
    <form
      v-if="teachers.length"
      class="edu-form"
      @submit.prevent="save"
    >
      <fieldset class="edu-teacher-options">
        <legend class="visually-hidden">{{ t('education.teacherAssignments') }}</legend>
        <AppCheckbox
          v-for="teacher in teachers"
          :key="teacher.accountId"
          :id="`teacher-${teacher.accountId}`"
          :model-value="selected.includes(teacher.accountId)"
          :label="teacher.name"
          size="s"
          :disabled="!canEdit || busy || uncertain"
          @update:model-value="setTeacher(teacher.accountId, $event)"
        />
      </fieldset>
      <EducationActionError
        :error="actionError"
        :uncertain="uncertain"
        @retry="refresh"
      />
      <AppButton
        leading-icon="check"
        v-if="canEdit"
        type="submit"
        :disabled="busy || uncertain"
        variant="soft"
        size="s"
        touch-target="compact"
      >
        {{ t('education.save') }}
      </AppButton>
    </form>
    <p
      v-else-if="data"
      class="edu-subtle"
    >
      {{ t('education.noGroupTeachers') }}
    </p>
  </AppPageSection>
</template>

<style scoped>
.edu-teacher-options {
  display: grid;
  gap: var(--space-4);
  min-inline-size: 0;
  margin: 0;
  padding: 0;
  border: 0;
}
</style>
