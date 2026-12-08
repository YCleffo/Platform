<script setup lang="ts">
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { educationApi, type Student } from './api';
import { useEducationWorkspace } from './workspace';
import { useEducationError, useEducationMutation, useEducationResource } from './resources';
import { useEducationI18n } from './i18n';
import EducationState from './EducationState.vue';
import EducationActionError from './EducationActionError.vue';
import GroupCurriculumPanel from './GroupCurriculumPanel.vue';
import GroupTeachersPanel from './GroupTeachersPanel.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
const route = useRoute();
const workspace = useEducationWorkspace();
const { t, students } = useEducationI18n();
const issue = useEducationError();
const id = computed(() => String(route.params.id ?? ''));
const offset = ref(0);
const { data, loading, error, refresh } = useEducationResource(
  async (org, signal) => {
    const [group, roster, groups] = await Promise.all([
      educationApi.group(org, id.value, signal),
      educationApi.groupStudents(org, id.value, offset.value, signal),
      educationApi.groups(org, 0, signal),
    ]);
    return { group, roster, groups };
  },
  [id, offset],
);
const name = ref('');
watch(
  () => data.value?.group.name,
  (value) => {
    if (value) name.value = value;
  },
  { immediate: true },
);
const archived = computed(() => !!data.value?.group.archivedAt);
const transferTargets = computed(() =>
  (data.value?.groups.items ?? []).filter((item) => item.id !== id.value && !item.archivedAt),
);
const mutation = useEducationMutation();
const { busy, error: actionError, uncertain } = mutation;
const archiveOpen = ref(false);
const removeOpen = ref(false);
const transferOpen = ref(false);
const selected = ref<Student | null>(null);
const targetGroupId = ref('');
async function saveName(): Promise<void> {
  await mutation.run(
    () => educationApi.updateGroup(workspace.organizationId, id.value, name.value),
    async () => {
      await refresh();
      await workspace.refreshHeader();
    },
  );
}
async function archive(): Promise<void> {
  await mutation.run(
    () => educationApi.archiveGroup(workspace.organizationId, id.value),
    async () => {
      archiveOpen.value = false;
      await refresh();
    },
  );
}
function askRemove(student: Student): void {
  selected.value = student;
  removeOpen.value = true;
}
async function remove(): Promise<void> {
  const student = selected.value;
  if (!student) return;
  await mutation.run(
    () => educationApi.removeGroupStudent(workspace.organizationId, id.value, student.id),
    async () => {
      removeOpen.value = false;
      selected.value = null;
      await refresh();
    },
  );
}
function askTransfer(student: Student): void {
  selected.value = student;
  targetGroupId.value = transferTargets.value[0]?.id ?? '';
  transferOpen.value = true;
}
async function transfer(): Promise<void> {
  const student = selected.value;
  if (!student || !targetGroupId.value) return;
  await mutation.run(
    () =>
      educationApi.transferStudent(
        workspace.organizationId,
        id.value,
        student.id,
        targetGroupId.value,
      ),
    async () => {
      transferOpen.value = false;
      selected.value = null;
      await refresh();
    },
  );
}
function closeDialogs(): void {
  if (busy.value) return;
  removeOpen.value = false;
  transferOpen.value = false;
  selected.value = null;
  actionError.value = null;
}
async function reconcile(): Promise<void> {
  await refresh();
  if (!error.value) {
    uncertain.value = false;
    actionError.value = null;
  }
}
</script>
<template>
  <AppPage width="wide">
    <template #header>
      <AppPageHeader
        class="edu-page-title"
        :title="data?.group.name ?? t('education.group')"
        :back-to="'/people?tab=groups'"
      >
        <template
          v-if="data"
          #status
        >
          <span>{{ students(data.group.studentCount ?? data.roster.items.length) }}</span>
          <EducationStatusBadge
            v-if="archived"
            status="cancelled"
          >
            {{ t('education.archived') }}
          </EducationStatusBadge>
        </template>
        <template
          v-if="data"
          #actions
        >
          <AppButton
            :to="`/groups/${data.group.id}/attendance`"
            variant="soft"
          >
            {{ t('education.attendance') }}
          </AppButton>
          <AppButton
            :to="`/groups/${data.group.id}/journal`"
            variant="soft"
          >
            {{ t('education.openJournal') }}
          </AppButton>
          <AppButton
            :to="`/groups/${data.group.id}/activities`"
            variant="soft"
          >
            {{ t('education.activities') }}
          </AppButton>
          <AppButton
            :to="`/homework?groupId=${data.group.id}`"
            variant="soft"
          >
            {{ t('education.homework') }}
          </AppButton>
          <AppButton
            v-if="!archived"
            :to="`/students/new?group=${data.group.id}`"
            variant="primary"
          >
            {{ t('education.addStudentToGroup') }}
          </AppButton>
        </template>
      </AppPageHeader>
    </template>
    <EducationState
      :loading="loading"
      :error="error"
      @retry="refresh"
    />
    <template v-if="data">
      <p
        v-if="archived"
        class="edu-notice edu-notice--warning"
      >
        {{ t('education.groupArchived') }}
      </p>
      <AppPageSection
        v-if="!archived"
        :title="t('education.renameGroup')"
        :description="t('education.groupNameHint')"
      >
        <form
          class="edu-form"
          @submit.prevent="saveName"
        >
          <AppInput
            id="education-group-name"
            v-model="name"
            :label="t('education.groupName')"
            :maxlength="160"
            required
            :disabled="busy || uncertain"
          />
          <div class="edu-form-actions">
            <AppButton
              type="submit"
              :disabled="busy || uncertain"
              variant="primary"
            >
              {{ t('education.save') }}
            </AppButton>
            <AppButton
              type="button"
              :disabled="busy || uncertain"
              variant="danger"
              @click="archiveOpen = true"
            >
              {{ t('education.archive') }}
            </AppButton>
          </div>
        </form>
      </AppPageSection>
      <div class="edu-detail-grid">
        <GroupCurriculumPanel
          :group-id="id"
          :archived="archived"
        />
        <GroupTeachersPanel
          :group-id="id"
          :archived="archived"
        />
      </div>
      <AppPageSection
        :title="t('education.groupStudents')"
        :description="t('education.resultsCount', { count: data.roster.items.length })"
      >
        <EducationActionError
          v-if="!removeOpen && !transferOpen"
          :error="actionError"
          :uncertain="uncertain"
          @retry="reconcile"
        />
        <EducationState
          v-if="!data.roster.items.length"
          :empty="t('education.noGroupStudents')"
        />
        <ul class="edu-list">
          <li
            v-for="student in data.roster.items"
            :key="student.id"
            class="edu-list__item"
            :data-student-id="student.id"
          >
            <RouterLink
              :to="`/students/${student.id}`"
              class="edu-list__main"
            >
              <strong>{{ student.name }}</strong>
            </RouterLink>
            <div
              v-if="!archived"
              class="edu-form-actions"
            >
              <AppButton
                type="button"
                :disabled="busy || uncertain"
                variant="soft"
                @click="askTransfer(student)"
              >
                {{ t('education.transfer') }}
              </AppButton>
              <AppButton
                type="button"
                :disabled="busy || uncertain"
                variant="soft"
                @click="askRemove(student)"
              >
                {{ t('education.removeFromGroup') }}
              </AppButton>
            </div>
          </li>
        </ul>
        <AppPagination
          mode="offset"
          :offset="offset"
          :limit="50"
          :has-more="data.roster.nextOffset !== null"
          :label="t('education.groupStudents')"
          @update:offset="offset = $event"
          @prev="offset = Math.max(0, offset - 50)"
          @next="offset = data.roster.nextOffset ?? offset"
        />
      </AppPageSection>
    </template>
    <AppConfirmDialog
      v-model="archiveOpen"
      :title="t('education.archive')"
      :description="t('education.archiveGroupConfirm')"
      :confirm-label="t('education.archive')"
      :cancel-label="t('education.cancel')"
      :busy="busy"
      danger
      @confirm="archive"
    />
    <AppConfirmDialog
      v-model="removeOpen"
      :title="t('education.removeFromGroup')"
      :description="t('education.removeStudentConfirm')"
      :confirm-label="t('education.removeFromGroup')"
      :cancel-label="t('education.cancel')"
      :busy="busy"
      danger
      @confirm="remove"
    >
      <p
        v-if="actionError"
        class="edu-error"
        role="alert"
      >
        {{ uncertain ? t('education.uncertain') : issue(actionError) }}
      </p>
    </AppConfirmDialog>
    <AppDialog
      v-model="transferOpen"
      :title="t('education.transferStudent')"
      :description="selected?.name"
      size="s"
      :persistent="busy"
      @update:model-value="
        (value) => {
          if (!value) closeDialogs();
        }
      "
    >
      <EducationState
        v-if="!transferTargets.length"
        :empty="t('education.noTransferTargets')"
      />
      <form
        v-else
        class="edu-form"
        @submit.prevent="transfer"
      >
        <AppDropdown
          id="education-transfer-target"
          v-model="targetGroupId"
          :label="t('education.transferTo')"
          show-label
          :options="transferTargets.map((group) => ({ value: group.id, label: group.name }))"
          :disabled="busy || uncertain"
        />
        <p
          v-if="actionError"
          class="edu-error"
          role="alert"
        >
          {{ uncertain ? t('education.uncertain') : issue(actionError) }}
        </p>
      </form>
      <template #footer>
        <div class="edu-form-actions">
          <AppButton
            variant="secondary"
            :disabled="busy"
            @click="closeDialogs"
          >
            {{ t('education.cancel') }}
          </AppButton>
          <AppButton
            :loading="busy"
            :disabled="!transferTargets.length || !targetGroupId || uncertain"
            @click="transfer"
          >
            {{ t('education.transfer') }}
          </AppButton>
        </div>
      </template>
    </AppDialog>
  </AppPage>
</template>
