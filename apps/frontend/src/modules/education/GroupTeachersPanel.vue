<script setup lang="ts">
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import { ref, watch } from 'vue';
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
  <AppCard
    class="edu-module"
    as="article"
  >
    <h2>{{ t('education.teacherAssignments') }}</h2>
    <EducationState
      :loading="loading && !data"
      :error="error"
      @retry="refresh"
    />
    <form
      v-if="data"
      class="edu-form"
      @submit.prevent="save"
    >
      <p class="edu-subtle">{{ t('education.teacherAssignmentHint') }}</p>
      <template
        v-for="teacher in data.items"
        :key="teacher.accountId"
      >
        <AppCheckbox
          v-if="(data.canAssign && !archived) || teacher.assigned"
          :id="`teacher-${teacher.accountId}`"
          :model-value="selected.includes(teacher.accountId)"
          :label="teacher.name"
          :disabled="!data.canAssign || archived || busy || uncertain"
          @update:model-value="setTeacher(teacher.accountId, $event)"
        />
      </template>
      <EducationActionError
        :error="actionError"
        :uncertain="uncertain"
        @retry="refresh"
      />
      <AppButton
        leading-icon="check"
        v-if="data.canAssign && !archived"
        type="submit"
        :disabled="busy || uncertain"
        variant="soft"
      >
        {{ t('education.save') }}
      </AppButton>
    </form>
  </AppCard>
</template>
