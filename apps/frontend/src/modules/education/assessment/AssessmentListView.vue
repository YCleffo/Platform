<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { isTerminalPageError } from '@/shared/ui/feedback/AppErrorState.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useEducationI18n } from '../i18n';
import { useEducationWorkspace } from '../workspace';
import { educationPageErrorKind, useEducationError, useEducationResource } from '../resources';
import { educationApi, type Group } from '../api';
import EducationGroupPicker from '../EducationGroupPicker.vue';
import EducationState from '../EducationState.vue';
import { activityApi, type ActivityItem } from '@/modules/activity/activityApi';
import { actT } from '@/modules/activity/activityI18n';

const emit = defineEmits<{
  create: [];
  edit: [id: string];
  preview: [id: string];
}>();

const router = useRouter();
const workspace = useEducationWorkspace();
const { t } = useEducationI18n();
const { n } = useI18n();
const issue = useEducationError();

function handleCreate(): void {
  emit('create');
  if (router) {
    void router.push({ name: 'education-assessment-create' });
  }
}

function handleEdit(id: string): void {
  emit('edit', id);
  if (router) {
    void router.push({ name: 'education-assessment-edit', params: { id } });
  }
}

const search = ref('');
const submittedSearch = ref('');
const statusFilter = ref<string>('');
const actionError = ref('');
const offset = ref(0);
const limit = 25;
const assessments = useEducationResource(
  (org, signal) =>
    activityApi.listActivities(
      org,
      {
        pluginCode: 'platform-assessment',
        q: submittedSearch.value || undefined,
        status: statusFilter.value || undefined,
        offset: offset.value,
        limit,
      },
      signal,
    ),
  [submittedSearch, statusFilter, offset],
);
const items = computed(() => assessments.data.value?.items ?? []);
const { loading } = assessments;
const error = computed(() =>
  assessments.error.value ? issue(assessments.error.value) : actionError.value,
);
const errorKind = computed(() => educationPageErrorKind(assessments.error.value));
const pagination = computed(() => ({
  offset: offset.value,
  limit,
  total: null,
  nextOffset: assessments.data.value?.nextOffset ?? null,
  loading: loading.value,
}));
const columns = computed<AppDataTableColumn<ActivityItem>[]>(() => [
  { key: 'title', label: t('education.assessments'), mobile: 'primary' },
  { key: 'status', label: t('education.assessmentAttemptStatus') },
  {
    key: 'versionNumber',
    label: t('education.assessmentAttemptVersion'),
    format: 'number',
    mobile: 'hidden',
  },
  {
    key: 'questionsCount',
    label: actT('questionsCount'),
    format: 'number',
    value: (row) => row.questionsCount ?? 0,
  },
  {
    key: 'attemptsCount',
    label: actT('completedAttemptCount'),
    format: 'number',
    value: (row) => row.attemptsCount ?? 0,
  },
  { key: 'avgScore', label: t('education.averageAccuracy') },
]);
watch(search, (value, _old, cleanup) => {
  const timer = setTimeout(() => {
    submittedSearch.value = value.trim();
  }, 300);
  cleanup(() => clearTimeout(timer));
});
watch([submittedSearch, statusFilter, () => workspace.revision], () => (offset.value = 0), {
  flush: 'sync',
});
const statusOptions = computed(() =>
  (['', 'PUBLISHED', 'DRAFT', 'CLOSED'] as const).map((value) => ({
    value,
    label: value === '' ? t('education.filterAll') : actT(`status${value}`),
  })),
);
function submitSearch(): void {
  submittedSearch.value = search.value.trim();
}

function clearSearch(): void {
  search.value = '';
  submittedSearch.value = '';
  statusFilter.value = '';
}

const showAssignModal = ref(false);
const assignAssessment = ref<ActivityItem | null>(null);
const assignTargetType = ref<'group' | 'student'>('group');
const assignTargetId = ref('');
const assignOpensAt = ref('');
const assignDueAt = ref('');
const assignAllowLate = ref(false);
const assignGroup = ref<Group | null>(null);
const assignStudents = useEducationResource(
  (org, signal) =>
    showAssignModal.value && assignTargetType.value === 'student'
      ? educationApi.students(org, 0, signal)
      : Promise.resolve(null),
  [showAssignModal, assignTargetType],
);
const assignTargetTypeOptions = [
  { value: 'group', label: actT('assignGroup') },
  { value: 'student', label: actT('assignStudent') },
];
const assignTargetOptions = computed(() =>
  (assignStudents.data.value?.items ?? []).map((item) => ({
    value: item.id,
    label: item.name ?? item.id,
  })),
);
function setAssignTargetType(value: string | string[]): void {
  const next = Array.isArray(value) ? value[0] : value;
  assignTargetType.value = next === 'student' ? 'student' : 'group';
  assignTargetId.value = '';
  assignGroup.value = null;
}
const assigning = ref(false);
const assignMessage = ref('');

function openAssignModal(item: ActivityItem): void {
  assignAssessment.value = item;
  assignTargetType.value = 'group';
  assignTargetId.value = '';
  assignGroup.value = null;
  assignOpensAt.value = '';
  assignDueAt.value = '';
  assignAllowLate.value = false;
  assignMessage.value = '';
  showAssignModal.value = true;
}
const assignReady = computed(
  () =>
    !!assignTargetId.value &&
    (assignTargetType.value === 'student' || assignGroup.value?.id === assignTargetId.value),
);
watch(
  () => workspace.revision,
  () => {
    actionError.value = '';
    showAssignModal.value = false;
    assigning.value = false;
    assignTargetId.value = '';
    assignGroup.value = null;
  },
);

async function submitAssign(): Promise<void> {
  const org = workspace.organizationId;
  if (!org || !assignAssessment.value || !assignReady.value || assigning.value) return;
  const revision = workspace.revision;
  assigning.value = true;
  assignMessage.value = '';
  try {
    await activityApi.assignActivity(org, assignAssessment.value.id, {
      targetType: assignTargetType.value,
      targetId: assignTargetId.value,
      opensAt: assignOpensAt.value ? new Date(assignOpensAt.value).toISOString() : undefined,
      dueAt: assignDueAt.value ? new Date(assignDueAt.value).toISOString() : undefined,
      allowLate: assignAllowLate.value,
    });
    if (revision !== workspace.revision) return;
    assignMessage.value = actT('assignSuccess');
    setTimeout(() => {
      if (revision === workspace.revision) showAssignModal.value = false;
    }, 600);
  } catch (caught) {
    if (revision === workspace.revision) assignMessage.value = issue(caught);
  } finally {
    if (revision === workspace.revision) assigning.value = false;
  }
}

function viewAttempts(assessment: ActivityItem): void {
  if (router) {
    void router.push({ name: 'education-assessment-results', params: { id: assessment.id } });
  }
}

async function quickPublish(item: ActivityItem): Promise<void> {
  const org = workspace.organizationId;
  if (!org) return;
  const revision = workspace.revision;
  actionError.value = '';
  try {
    await activityApi.updateActivity(org, item.id, {
      publish: true,
      expectedUpdatedAt: item.updatedAt,
    });
    if (revision === workspace.revision) await assessments.refresh();
  } catch (caught) {
    if (revision === workspace.revision) actionError.value = issue(caught);
  }
}
</script>

<template>
  <AppCollectionPage
    class="edu-page-title"
    :title="t('education.assessments')"
    :error="isTerminalPageError(errorKind) ? error : null"
    :error-kind="errorKind"
    :show-pagination="false"
    @retry="assessments.refresh"
  >
    <AppDataTable
      :columns="columns"
      :rows="items"
      :label="t('education.assessments')"
      :loading="loading"
      :error="error || null"
      :empty="t('education.noAssessments')"
      :search-active="Boolean(submittedSearch || statusFilter)"
      :search-empty="t('education.noSearchResults')"
      mobile-layout="accordion"
      :pagination="pagination"
      row-key="id"
      @clear-search="clearSearch"
      @retry="assessments.refresh"
      @update:offset="offset = $event"
    >
      <template #search>
        <AppSearchField
          id="assessment-list-search"
          v-model="search"
          :label="t('education.search')"
          header-search="local"
          @submit="submitSearch"
          @clear="submitSearch"
        />
      </template>
      <template #filters>
        <AppDropdown
          id="assessment-list-status"
          v-model="statusFilter"
          :label="t('education.assessmentAttemptStatus')"
          :options="statusOptions"
          show-label
          @update:model-value="submitSearch"
        />
      </template>
      <template #toolbar-actions="{ compact }">
        <AppButton
          :label="t('education.refresh')"
          :icon="compact ? undefined : 'restart'"
          :leading-icon="compact ? 'restart' : undefined"
          :loading="loading"
          variant="secondary"
          @click="assessments.refresh"
        >
          <template v-if="compact">{{ t('education.refresh') }}</template>
        </AppButton>
        <AppButton
          type="button"
          leading-icon="plus"
          variant="primary"
          @click="handleCreate"
        >
          {{ actT('createAssessment') }}
        </AppButton>
      </template>
      <template #cell-title="{ row }">
        <div class="app-row-meta">
          <strong>{{ row.title }}</strong>
          <span v-if="row.description">{{ row.description }}</span>
        </div>
      </template>
      <template #cell-status="{ row }">
        <AppBadge
          :variant="row.status === 'PUBLISHED' ? 'success' : 'neutral'"
          size="s"
        >
          {{ actT(`status${row.status}`) }}
        </AppBadge>
      </template>
      <template #cell-avgScore="{ row }">
        {{
          row.avgScore != null
            ? n(row.avgScore / 100, { style: 'percent', maximumFractionDigits: 1 })
            : '—'
        }}
      </template>
      <template #actions="{ row }">
        <AppButton
          type="button"
          @click="handleEdit(row.id)"
          size="s"
        >
          {{ actT('editAssessment') }}
        </AppButton>
        <AppButton
          type="button"
          @click="viewAttempts(row)"
          variant="secondary"
          size="s"
        >
          {{ t('education.reviewAttempts') }}
        </AppButton>
        <AppButton
          v-if="row.status === 'PUBLISHED'"
          type="button"
          @click="openAssignModal(row)"
          variant="primary"
          size="s"
        >
          {{ actT('assignAssessment') }}
        </AppButton>
        <AppButton
          v-if="row.status === 'DRAFT'"
          type="button"
          @click="quickPublish(row)"
          variant="primary"
          size="s"
        >
          {{ actT('publishAssessment') }}
        </AppButton>
      </template>
    </AppDataTable>

    <!-- Assign Modal -->
    <template #overlays>
      <AppDialog
        v-model="showAssignModal"
        :title="actT('assignAssessment')"
        :description="assignAssessment?.title"
      >
        <div class="edu-assign-form">
          <AppDropdown
            id="assessment-assign-target-type"
            v-model="assignTargetType"
            :label="actT('assignTargetType')"
            :options="assignTargetTypeOptions"
            show-label
            @update:model-value="setAssignTargetType"
          />
          <EducationGroupPicker
            v-if="assignTargetType === 'group'"
            id="assessment-assign-target"
            v-model="assignTargetId"
            :label="actT('assignTarget')"
            :disabled="assigning"
            @update:selection="assignGroup = $event"
          />
          <EducationState
            v-else-if="assignStudents.error.value || assignStudents.loading.value"
            :error="assignStudents.error.value"
            :loading="assignStudents.loading.value"
            @retry="assignStudents.refresh"
          />
          <AppDropdown
            v-else
            id="assessment-assign-target"
            v-model="assignTargetId"
            :label="actT('assignTarget')"
            :options="assignTargetOptions"
            show-label
          />
          <div class="edu-grid-2">
            <AppInput
              id="assessment-assign-opens-at"
              v-model="assignOpensAt"
              :label="actT('opensAtLabel')"
              type="datetime-local"
            />
            <AppInput
              id="assessment-assign-due-at"
              v-model="assignDueAt"
              :label="actT('dueAtLabel')"
              type="datetime-local"
            />
          </div>
          <AppCheckbox
            id="assessment-assign-allow-late"
            v-model="assignAllowLate"
            :label="actT('allowLateLabel')"
          />
          <p v-if="assignMessage">{{ assignMessage }}</p>
          <div class="app-inline-actions">
            <AppButton
              type="button"
              :disabled="assigning || !assignReady"
              @click="submitAssign"
              variant="primary"
            >
              {{ actT('assignSubmit') }}
            </AppButton>
          </div>
        </div>
      </AppDialog>
    </template>
  </AppCollectionPage>
</template>

<style scoped>
.edu-assign-form {
  display: flex;
  flex-direction: column;
  gap: var(--space-20);
}

.edu-grid-2 {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
  gap: var(--space-12);
}
</style>
