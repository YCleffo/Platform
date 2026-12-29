<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { resolvePageErrorKind } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppErrorState, { isTerminalPageError } from '@/shared/ui/feedback/AppErrorState.vue';
import { useToast } from '@/shared/composables/useToast';
import { zonedDateTimeToIso } from '@/shared/formatting/calendar';
import { formatDateTime } from '@/shared/formatting/date';
import { formatPercent } from '@/shared/formatting/number';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppFormDialog from '@/shared/ui/overlays/AppFormDialog.vue';
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useEducationI18n } from '../i18n';
import { useEducationWorkspace } from '../workspace';
import { useTeacherActivityCatalog } from '../activityCatalog';
import { useEducationFeedback, useEducationMutation, useEducationResource } from '../resources';
import type { Group } from '../educationTypes';
import EducationGroupPicker from '../EducationGroupPicker.vue';
import EducationStudentPicker from '../EducationStudentPicker.vue';
import { activityApi, type ActivityItem } from '@/modules/activity/activityApi';
import { actT } from '@/modules/activity/activityI18n';
import RevokeAssignmentButton from '@/modules/activity/components/RevokeAssignmentButton.vue';
import { useActivityAccess } from '@/modules/activity/activityAccess';

const emit = defineEmits<{
  create: [];
  edit: [id: string];
  preview: [id: string];
}>();

const router = useRouter();
const workspace = useEducationWorkspace();
const access = useActivityAccess();
const catalog = useTeacherActivityCatalog();
const available = computed(() => access.canUse.value && catalog.has('platform-assessment'));
const { t } = useEducationI18n();
const { locale } = useI18n();
const { issue, stateError, actionFailure } = useEducationFeedback();
const toast = useToast();

function handleCreate(): void {
  if (!available.value || !access.canCreate.value) return;
  emit('create');
  if (router) {
    void router.push({ name: 'education-assessment-create' });
  }
}

function handleEdit(id: string): void {
  if (!available.value) return;
  emit('edit', id);
  if (router) {
    void router.push({ name: 'education-assessment-edit', params: { id } });
  }
}

const search = ref('');
const submittedSearch = ref('');
const statusFilter = ref<string>('');
const publication = useEducationMutation(() => available.value && access.canCreate.value);
const { busy: publishing } = publication;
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
  () => available.value,
);
const items = computed(() => assessments.data.value?.items ?? []);
const { loading } = assessments;
const error = computed(() =>
  catalog.error.value
    ? issue(catalog.error.value)
    : assessments.error.value
      ? issue(assessments.error.value)
      : publication.uncertain.value
        ? actT('activityUncertain')
        : publication.error.value
          ? issue(publication.error.value)
          : '',
);
const errorKind = computed(() =>
  access.canUse.value
    ? resolvePageErrorKind(catalog.error.value ?? assessments.error.value)
    : 'access-denied',
);
const pagination = computed(() => ({
  offset: offset.value,
  limit,
  total: null,
  nextOffset: assessments.data.value?.nextOffset ?? null,
  loading: loading.value,
}));
const columns = computed<AppDataTableColumn<ActivityItem>[]>(() => [
  { key: 'title', label: t('education.test'), mobile: 'primary' },
  { key: 'status', label: t('education.assessmentAttemptStatus') },
  {
    key: 'versionNumber',
    label: t('education.assessmentAttemptVersion'),
    format: 'number',
  },
  {
    key: 'questionsCount',
    label: t('education.questions'),
    format: 'number',
    value: (row) => row.questionsCount ?? 0,
  },
  {
    key: 'attemptsCount',
    label: t('education.reviewAttempts'),
    description: actT('completedAttemptCount'),
    format: 'number',
    value: (row) => row.attemptsCount ?? 0,
  },
  { key: 'avgScore', label: actT('typingAccuracy'), description: t('education.averageAccuracy') },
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
const assignTimeError = ref('');
const assignAllowLate = ref(false);
const assignGroup = ref<Group | null>(null);
const assignTargetTypeOptions = computed(() => [
  { value: 'group', label: actT('assignGroup') },
  { value: 'student', label: actT('assignStudent') },
]);
function setAssignTargetType(value: string | string[]): void {
  const next = Array.isArray(value) ? value[0] : value;
  assignTargetType.value = next === 'student' ? 'student' : 'group';
  assignTargetId.value = '';
  assignGroup.value = null;
}
const assignment = useEducationMutation(() => [
  showAssignModal.value,
  assignTargetType.value,
  assignTargetId.value,
]);
const { busy: assigning, uncertain, error: assignmentError } = assignment;

function openAssignModal(item: ActivityItem): void {
  if (!available.value || !access.canAssign.value || item.status !== 'PUBLISHED') return;
  assignAssessment.value = item;
  assignTargetType.value = 'group';
  assignTargetId.value = '';
  assignGroup.value = null;
  assignOpensAt.value = '';
  assignDueAt.value = '';
  assignTimeError.value = '';
  assignAllowLate.value = false;
  showAssignModal.value = true;
}
const assignReady = computed(
  () =>
    available.value &&
    access.canAssign.value &&
    showAssignModal.value &&
    !!assignTargetId.value &&
    (assignTargetType.value === 'student' || assignGroup.value?.id === assignTargetId.value),
);
const history = useEducationResource(
  async (org, signal) => {
    const targetId = assignTargetId.value;
    const targetType = assignTargetType.value;
    const activityId = assignAssessment.value?.id;
    let offset: number | undefined;
    for (;;) {
      const page = await activityApi.listAssignments(org, { targetId, activityId, offset }, signal);
      signal.throwIfAborted();
      const previous = page.items.find(
        (item) =>
          item.activityId === activityId &&
          item.targetId === targetId &&
          item.targetType === targetType,
      );
      if (previous || page.nextOffset == null) return { previous };
      if (!Number.isSafeInteger(page.nextOffset) || page.nextOffset <= (offset ?? 0)) {
        throw new Error('invalid_pagination');
      }
      offset = page.nextOffset;
    }
  },
  [assignTargetId, assignTargetType, () => assignAssessment.value?.id],
  () => assignReady.value && !!assignAssessment.value,
);
const previousAssignment = computed(() => history.data.value?.previous);
const canAssign = computed(
  () =>
    assignReady.value &&
    !!history.data.value &&
    !history.loading.value &&
    !history.error.value &&
    !assigning.value &&
    !uncertain.value,
);
watch([() => workspace.revision, access.canAssign, available], () => {
  assignAssessment.value = null;
  showAssignModal.value = false;
  assignTargetId.value = '';
  assignGroup.value = null;
});

async function checkAssignments(): Promise<void> {
  await history.refresh();
  if (!history.loading.value && !history.error.value && history.data.value) {
    uncertain.value = false;
    assignmentError.value = null;
  }
}
function submitAssign(): void {
  const assessmentId = assignAssessment.value?.id;
  if (!assessmentId || !canAssign.value) return;
  assignTimeError.value = '';
  let opensAt: string | undefined;
  let dueAt: string | undefined;
  try {
    if (assignOpensAt.value)
      opensAt = zonedDateTimeToIso(assignOpensAt.value, workspace.header!.timezone);
    if (assignDueAt.value)
      dueAt = zonedDateTimeToIso(assignDueAt.value, workspace.header!.timezone);
  } catch {
    assignTimeError.value = t('education.invalidTime');
    return;
  }
  void assignment.run(
    () =>
      activityApi.assignActivity(workspace.organizationId, assessmentId, {
        targetType: assignTargetType.value,
        targetId: assignTargetId.value,
        opensAt,
        dueAt,
        allowLate: assignAllowLate.value,
      }),
    () => {
      toast.success(actT('assignSuccess'));
      showAssignModal.value = false;
    },
  );
}

function viewAttempts(assessment: ActivityItem): void {
  if (router) {
    void router.push({ name: 'education-assessment-results', params: { id: assessment.id } });
  }
}

async function refreshAssessments(): Promise<void> {
  if (!available.value) {
    await catalog.refresh();
    return;
  }
  await assessments.refresh();
  if (assessments.data.value && !assessments.error.value) {
    publication.error.value = null;
    publication.uncertain.value = false;
  }
}

function rowMenu(row: ActivityItem): ContextMenuItem[] {
  if (!available.value) return [];
  const commands: ContextMenuItem[] = [];
  const canEdit = access.canEdit(row);
  if (canEdit) commands.push({ id: 'edit', label: t('education.edit'), icon: 'pencil' });
  if (access.canReview.value)
    commands.push({ id: 'attempts', label: t('education.reviewAttempts'), icon: 'history' });
  if (row.status === 'PUBLISHED' && access.canAssign.value)
    commands.push({ id: 'assign', label: actT('assignSubmit'), icon: 'user-plus' });
  if (row.status === 'DRAFT' && canEdit)
    commands.push({
      id: 'publish',
      label: actT('publish'),
      icon: 'check',
      disabled: publishing.value || publication.uncertain.value,
    });
  return commands;
}

function rowCommand({ id }: MenuItem, row: ActivityItem): void {
  if (!rowMenu(row).some((command) => command.id === id && !command.disabled)) return;
  if (id === 'edit') handleEdit(row.id);
  if (id === 'attempts') viewAttempts(row);
  if (id === 'assign') openAssignModal(row);
  if (id === 'publish') void quickPublish(row);
}

async function quickPublish(item: ActivityItem): Promise<void> {
  const org = workspace.organizationId;
  if (!org || !available.value || item.status !== 'DRAFT' || !access.canEdit(item)) return;
  await publication.run(
    () =>
      activityApi.updateActivity(org, item.id, {
        publish: true,
        expectedUpdatedAt: item.updatedAt,
      }),
    refreshAssessments,
  );
}
</script>

<template>
  <AppCollectionPage
    class="edu-page-title"
    :title="t('education.assessments')"
    :loading="!available && catalog.loading.value"
    :error="catalog.error.value || isTerminalPageError(errorKind) ? error : null"
    :error-kind="errorKind"
    :empty="
      access.canUse.value && !available && !catalog.loading.value && !catalog.error.value
        ? actT('activityUnavailable')
        : null
    "
    :show-pagination="false"
    @retry="refreshAssessments"
  >
    <AppDataTable
      v-if="available"
      refreshable
      :columns="columns"
      :rows="items"
      :label="t('education.assessments')"
      :loading="loading"
      :error="error || null"
      :empty="t('education.noAssessments')"
      :search-active="Boolean(submittedSearch || search.trim() || statusFilter)"
      :search-empty="t('education.noSearchResults')"
      mobile-layout="accordion"
      :pagination="pagination"
      row-key="id"
      :row-menu="rowMenu"
      @row-command="rowCommand"
      @clear-search="clearSearch"
      @retry="refreshAssessments"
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
          fit="content"
          v-model="statusFilter"
          :label="t('education.assessmentAttemptStatus')"
          :options="statusOptions"
          show-label
          @update:model-value="submitSearch"
        />
      </template>
      <template
        v-if="access.canCreate.value"
        #toolbar-actions
      >
        <AppButton
          type="button"
          leading-icon="plus"
          variant="primary"
          @click="handleCreate"
        >
          {{ t('education.create') }}
        </AppButton>
      </template>
      <template #row-description="{ row }">
        <p
          v-if="row.description"
          class="app-secondary-text"
        >
          {{ row.description }}
        </p>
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
        {{ formatPercent(row.avgScore, locale) }}
      </template>
    </AppDataTable>

    <!-- Assign Modal -->
    <template #overlays>
      <AppFormDialog
        v-model="showAssignModal"
        :submitting="assigning"
        :submit-disabled="!canAssign"
        :confirm-close="
          !uncertain &&
          Boolean(
            assignTargetId ||
            assignTargetType !== 'group' ||
            assignOpensAt ||
            assignDueAt ||
            assignAllowLate,
          )
        "
        :submit-label="actT(previousAssignment ? 'assignAgain' : 'assignSubmit')"
        @submit="submitAssign"
        :title="actT('assignAssessment')"
        :description="assignAssessment?.title"
      >
        <AppDropdown
          id="assessment-assign-target-type"
          v-model="assignTargetType"
          :label="actT('assignTargetType')"
          :options="assignTargetTypeOptions"
          :disabled="assigning"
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
        <EducationStudentPicker
          v-else
          id="assessment-assign-target"
          v-model="assignTargetId"
          :label="actT('assignTarget')"
          :disabled="assigning"
        />
        <AppContentState
          v-if="assignReady"
          compact
          :loading="history.loading.value"
          v-bind="stateError(history.error.value)"
          retry
          @retry="checkAssignments"
        >
          <p
            v-if="previousAssignment"
            role="status"
          >
            {{
              actT('assignPrevious', {
                date: formatDateTime(
                  previousAssignment.createdAt,
                  locale,
                  workspace.header?.timezone,
                ),
              })
            }}
          </p>
          <RevokeAssignmentButton
            v-if="previousAssignment?.canRevoke"
            :organization-id="workspace.organizationId"
            :assignment-id="previousAssignment.id"
            :disabled="assigning || uncertain"
            @revoked="checkAssignments"
          />
        </AppContentState>
        <div class="edu-grid-2">
          <AppInput
            id="assessment-assign-opens-at"
            v-model="assignOpensAt"
            :disabled="assigning"
            :label="actT('opensAtLabel')"
            type="datetime-local"
          />
          <AppInput
            id="assessment-assign-due-at"
            v-model="assignDueAt"
            :disabled="assigning"
            :label="actT('dueAtLabel')"
            type="datetime-local"
          />
        </div>
        <AppCheckbox
          id="assessment-assign-allow-late"
          v-model="assignAllowLate"
          :disabled="assigning"
          :label="actT('allowLateLabel')"
        />
        <AppErrorState
          v-if="!history.loading.value && !history.error.value"
          inline
          v-bind="
            assignTimeError
              ? { message: assignTimeError }
              : actionFailure(assignmentError, uncertain)
          "
          @retry="checkAssignments"
        />
      </AppFormDialog>
    </template>
  </AppCollectionPage>
</template>

<style scoped>
.edu-grid-2 {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
  gap: var(--space-12);
}
</style>
