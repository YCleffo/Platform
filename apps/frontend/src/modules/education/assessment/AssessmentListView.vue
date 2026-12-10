<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import { AppIcon } from '@/shared/ui/icons';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import { computed, onMounted, onScopeDispose, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useEducationI18n } from '../i18n';
import { useEducationWorkspace } from '../workspace';
import { useEducationError, useEducationResource } from '../resources';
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

const items = ref<ActivityItem[]>([]);
const loading = ref(false);
const error = ref('');
const search = ref('');
const statusFilter = ref<string>('');
const statusTabs = computed<AppTabItem[]>(() =>
  ['', 'PUBLISHED', 'DRAFT', 'CLOSED'].map((value) => ({
    value,
    label: value === '' ? t('education.filterAll') : t(`education.status${value}`),
  })),
);
function onStatus(value: string): void {
  statusFilter.value = value;
  void loadAssessments();
}
let loadGeneration = 0;
let searchTimer: ReturnType<typeof setTimeout> | null = null;

function queueSearch(): void {
  if (searchTimer) clearTimeout(searchTimer);
  searchTimer = setTimeout(() => {
    void loadAssessments();
  }, 300);
}
onScopeDispose(() => {
  if (searchTimer) clearTimeout(searchTimer);
});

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

async function loadAssessments(): Promise<void> {
  const version = ++loadGeneration;
  loading.value = true;
  error.value = '';
  const org = workspace.organizationId;
  if (!org) {
    items.value = [];
    loading.value = false;
    return;
  }
  try {
    const res = await activityApi.listActivities(org, {
      pluginCode: 'platform-assessment',
      q: search.value.trim() || undefined,
      status: statusFilter.value || undefined,
    });
    if (version === loadGeneration) items.value = res.items;
  } catch (caught) {
    if (version === loadGeneration) {
      items.value = [];
      error.value = issue(caught);
    }
  } finally {
    if (version === loadGeneration) loading.value = false;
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
  try {
    await activityApi.updateActivity(org, item.id, { publish: true });
    await loadAssessments();
  } catch (caught) {
    error.value = issue(caught);
  }
}

onMounted(() => {
  void loadAssessments();
});
</script>

<template>
  <AppCollectionPage
    class="edu-assessment-list-view edu-page-title"
    :title="t('education.assessments')"
    :loading="loading"
    :error="error || null"
    :empty="
      items.length === 0 && !search.trim() && !statusFilter ? t('education.noAssessments') : null
    "
    :search-active="Boolean((search.trim() || statusFilter) && !loading && items.length === 0)"
    :search-empty="t('education.noSearchResults')"
    :show-pagination="false"
    @clear-search="
      search = '';
      statusFilter = '';
      loadAssessments();
    "
    @retry="loadAssessments"
  >
    <template #header-actions>
      <AppButton
        type="button"
        variant="primary"
        @click="handleCreate"
      >
        <AppIcon
          name="plus"
          :size="18"
        />
        {{ t('education.createAssessment') }}
      </AppButton>
    </template>
    <template #toolbar>
      <div class="edu-filter-bar__fields">
        <AppInput
          id="assessment-list-search"
          v-model="search"
          type="search"
          class="edu-assessment-list-view__search"
          :label="t('education.quizTitlePlaceholder')"
          hide-label
          :placeholder="t('education.quizTitlePlaceholder')"
          @update:model-value="queueSearch"
        />
        <AppTabs
          class="edu-assessment-list-view__status-filters"
          :model-value="statusFilter"
          :items="statusTabs"
          :label="t('education.assessments')"
          size="s"
          scrollable
          @update:model-value="onStatus"
        />
      </div>
      <p
        class="edu-filter-summary"
        role="status"
      >
        {{ t('education.resultsCount', { count: items.length }) }}
      </p>
    </template>
    <template #empty-action>
      <AppButton
        type="button"
        variant="primary"
        @click="handleCreate"
      >
        <AppIcon
          name="plus"
          :size="18"
        />
        {{ t('education.createAssessment') }}
      </AppButton>
    </template>
    <div class="edu-assessment-grid">
      <AppCard
        v-for="item in items"
        :key="item.id"
        as="article"
        class="edu-assessment-card"
      >
        <header class="edu-assessment-card__header">
          <AppBadge
            :variant="item.status === 'PUBLISHED' ? 'success' : 'neutral'"
            size="s"
          >
            {{ t(`education.status${item.status}`) }}
          </AppBadge>

          <span
            v-if="item.versionNumber"
            class="edu-assessment-card__ver"
          >
            v{{ item.versionNumber }}
          </span>
        </header>

        <h2 class="edu-assessment-card__title">{{ item.title }}</h2>
        <p class="edu-assessment-card__desc">
          {{ item.description || t('education.assessmentStudio') }}
        </p>

        <div class="edu-assessment-card__meta">
          <div class="edu-assessment-stat">
            <span class="edu-assessment-stat__val">{{ item.questionsCount ?? 0 }}</span>
            <span class="edu-assessment-stat__label">{{ t('education.questionsCount') }}</span>
          </div>
          <div class="edu-assessment-stat">
            <span class="edu-assessment-stat__val">{{ item.attemptsCount ?? 0 }}</span>
            <span class="edu-assessment-stat__label">{{ t('education.completedAttempts') }}</span>
          </div>
          <div class="edu-assessment-stat">
            <span class="edu-assessment-stat__val">
              {{ item.avgScore != null ? `${item.avgScore}%` : '—' }}
            </span>
            <span class="edu-assessment-stat__label">{{ t('education.averageAccuracy') }}</span>
          </div>
        </div>

        <footer class="edu-assessment-card__footer">
          <AppButton
            type="button"
            @click="handleEdit(item.id)"
            size="s"
          >
            {{ t('education.editAssessment') }}
          </AppButton>
          <AppButton
            type="button"
            @click="viewAttempts(item)"
            variant="secondary"
            size="s"
          >
            {{ t('education.reviewAttempts') }}
          </AppButton>
          <AppButton
            v-if="item.status === 'PUBLISHED'"
            type="button"
            @click="openAssignModal(item)"
            variant="primary"
            size="s"
          >
            {{ actT('assignAssessment') }}
          </AppButton>
          <AppButton
            v-if="item.status === 'DRAFT'"
            type="button"
            @click="quickPublish(item)"
            variant="primary"
            size="s"
          >
            {{ t('education.publishAssessment') }}
          </AppButton>
        </footer>
      </AppCard>
    </div>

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
          <div class="edu-review-form__actions">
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
.edu-assessment-list-view {
  display: grid;
  gap: var(--space-20);
  min-width: 0;
  color: var(--text-1);
}

.edu-assessment-list-view__search {
  max-width: 320px;
}

.edu-assessment-list-view__status-filters {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}

.edu-assessment-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(100%, 320px), 1fr));
  gap: var(--space-20);
}

.edu-assessment-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
  min-width: 0;
}

.edu-assessment-card__header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-8);
}

.edu-assessment-card__ver {
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
}

.edu-assessment-card__title {
  margin: 0;
  font-size: var(--type-h3-size);
  font-weight: var(--type-h3-weight);
  line-height: var(--type-h3-line);
  overflow-wrap: anywhere;
}

.edu-assessment-card__desc {
  margin: 0;
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
  overflow-wrap: anywhere;
}

.edu-assessment-card__meta {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 90px), 1fr));
  gap: var(--space-8);
  padding-top: var(--space-12);
  border-top: 1px solid var(--border);
}

.edu-assessment-stat {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--space-2);
  min-width: 0;
}

.edu-assessment-stat__val {
  font-size: var(--type-h3-size);
  font-weight: var(--type-h3-weight);
  line-height: var(--type-h3-line);
  font-variant-numeric: tabular-nums;
}

.edu-assessment-stat__label {
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
}

.edu-assessment-card__footer {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
  margin-top: auto;
}

.edu-assign-form {
  display: flex;
  flex-direction: column;
  gap: var(--space-20);
}
</style>
