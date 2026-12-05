<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import { AppIcon } from '@/shared/ui/icons';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import { computed, onMounted, onScopeDispose, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useEducationI18n } from '../i18n';
import { useEducationWorkspace } from '../workspace';
import { useEducationError } from '../resources';
import { educationApi, type Group, type Student } from '../api';
import { activityApi } from '@/modules/activity/activityApi';
import { actT } from '@/modules/activity/activityI18n';
import { assessmentApi } from './assessmentApi';
import type { AssessmentItem, AssessmentAttempt } from '../activityTypes';

const emit = defineEmits<{
  create: [];
  edit: [id: string];
  preview: [id: string];
}>();

const router = useRouter();
const workspace = useEducationWorkspace();
const { t, locale } = useEducationI18n();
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

const items = ref<AssessmentItem[]>([]);
const loading = ref(false);
const error = ref('');
const search = ref('');
const statusFilter = ref<string>('');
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

// Attempts drawer / modal state
const selectedAssessment = ref<AssessmentItem | null>(null);
const attempts = ref<Array<AssessmentAttempt & { studentName: string; versionNumber: number }>>([]);
const loadingAttempts = ref(false);
const attemptsError = ref('');
const showAttemptsDrawer = ref(false);

// Manual review state
const reviewAttemptId = ref<string | null>(null);
const reviewNotes = ref('');
const reviewScore = ref<number | null>(null);
const savingReview = ref(false);

// Assign modal state
const showAssignModal = ref(false);
const assignAssessment = ref<AssessmentItem | null>(null);
const assignTargetType = ref<'group' | 'student'>('group');
const assignTargetId = ref('');
const assignOpensAt = ref('');
const assignDueAt = ref('');
const assignAllowLate = ref(false);
const assignGroups = ref<Group[]>([]);
const assignStudents = ref<Student[]>([]);
const assignTargetTypeOptions = [
  { value: 'group', label: actT('assignGroup') },
  { value: 'student', label: actT('assignStudent') },
];
const assignTargetOptions = computed(() =>
  (assignTargetType.value === 'group' ? assignGroups.value : assignStudents.value).map((item) => ({
    value: item.id,
    label: item.name ?? item.id,
  })),
);
function setAssignTargetType(value: string | string[]): void {
  const next = Array.isArray(value) ? value[0] : value;
  assignTargetType.value = next === 'student' ? 'student' : 'group';
  assignTargetId.value =
    assignTargetType.value === 'group'
      ? (assignGroups.value[0]?.id ?? '')
      : (assignStudents.value[0]?.id ?? '');
}
const assigning = ref(false);
const assignMessage = ref('');

async function resolveAssignOrg(): Promise<string> {
  return workspace.organizationId || '';
}

async function openAssignModal(item: AssessmentItem): Promise<void> {
  assignAssessment.value = item;
  assignTargetType.value = 'group';
  assignTargetId.value = '';
  assignOpensAt.value = '';
  assignDueAt.value = '';
  assignAllowLate.value = false;
  assignMessage.value = '';
  showAssignModal.value = true;
  const org = await resolveAssignOrg();
  if (org) {
    try {
      const [gRes, sRes] = await Promise.all([
        educationApi.groups(org),
        educationApi.students(org),
      ]);
      assignGroups.value = gRes.items;
      assignStudents.value = sRes.items;
      if (gRes.items[0]) assignTargetId.value = gRes.items[0].id;
    } catch {
      // ignore
    }
  }
}

async function submitAssign(): Promise<void> {
  const org = await resolveAssignOrg();
  if (!org || !assignAssessment.value || !assignTargetId.value) return;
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
    assignMessage.value = actT('assignSuccess');
    setTimeout(() => {
      showAssignModal.value = false;
    }, 600);
  } catch (caught) {
    assignMessage.value = issue(caught);
  } finally {
    assigning.value = false;
  }
}

async function loadAssessments(): Promise<void> {
  const version = ++loadGeneration;
  loading.value = true;
  error.value = '';
  try {
    const res = await assessmentApi.listAssessments({
      search: search.value.trim() || undefined,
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

async function viewAttempts(assessment: AssessmentItem): Promise<void> {
  if (router) {
    void router.push({ name: 'education-assessment-results', params: { id: assessment.id } });
    return;
  }
  selectedAssessment.value = assessment;
  showAttemptsDrawer.value = true;
  loadingAttempts.value = true;
  attemptsError.value = '';
  try {
    attempts.value = await assessmentApi.listAssessmentAttempts(assessment.id);
  } catch (caught) {
    attempts.value = [];
    attemptsError.value = issue(caught);
  } finally {
    loadingAttempts.value = false;
  }
}

function openReview(attempt: AssessmentAttempt & { studentName: string }): void {
  reviewAttemptId.value = attempt.id;
  reviewNotes.value = attempt.manualReviewNotes || '';
  reviewScore.value = attempt.score ?? null;
}

async function saveReview(): Promise<void> {
  if (!reviewAttemptId.value) return;
  savingReview.value = true;
  try {
    await assessmentApi.reviewAttempt(reviewAttemptId.value, {
      manualReviewNotes: reviewNotes.value,
      score: reviewScore.value ?? undefined,
    });
    if (selectedAssessment.value) {
      attempts.value = await assessmentApi.listAssessmentAttempts(selectedAssessment.value.id);
    }
    reviewAttemptId.value = null;
  } catch {
    // ignore
  } finally {
    savingReview.value = false;
  }
}

async function quickPublish(item: AssessmentItem): Promise<void> {
  try {
    await assessmentApi.publishAssessment(item.id);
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
  <section class="edu-assessment-list-view">
    <header class="edu-page-title">
      <div>
        <h1>{{ t('education.assessments') }}</h1>
        <p class="edu-page-description">{{ t('education.assessmentStudio') }}</p>
      </div>
      <div class="edu-page-title__actions">
        <AppButton
          type="button"
          @click="handleCreate"
          variant="primary"
        >
          <AppIcon
            name="plus"
            :size="18"
          />
          {{ t('education.createAssessment') }}
        </AppButton>
      </div>
    </header>

    <div class="edu-filter-bar">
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

        <div
          class="edu-assessment-list-view__status-filters"
          role="group"
          :aria-label="t('education.assessments')"
        >
          <AppButton
            v-for="s in ['', 'PUBLISHED', 'DRAFT', 'CLOSED']"
            :key="s"
            type="button"
            :variant="statusFilter === s ? 'primary' : 'secondary'"
            :aria-pressed="statusFilter === s"
            @click="
              statusFilter = s;
              loadAssessments();
            "
            size="s"
          >
            {{ s === '' ? t('education.filterAll') : t(`education.status${s}`) }}
          </AppButton>
        </div>
      </div>
      <p
        class="edu-filter-summary"
        role="status"
      >
        {{ t('education.resultsCount', { count: items.length }) }}
      </p>
    </div>

    <AppErrorState
      v-if="error"
      :message="error"
      @retry="loadAssessments"
    />

    <div
      v-if="loading"
      class="edu-assessment-grid"
      role="status"
      :aria-label="t('education.loading')"
    >
      <AppSkeleton
        v-for="n in 3"
        :key="n"
        variant="card"
      />
    </div>

    <div
      v-else-if="!error && items.length === 0"
      class="edu-assessment-list-view__empty"
    >
      <p>
        {{
          t(search.trim() || statusFilter ? 'education.noSearchResults' : 'education.noAssessments')
        }}
      </p>
      <AppButton
        v-if="!search.trim() && !statusFilter"
        type="button"
        @click="handleCreate"
        variant="primary"
      >
        <AppIcon
          name="plus"
          :size="18"
        />
        {{ t('education.createAssessment') }}
      </AppButton>
      <AppButton
        v-else
        type="button"
        variant="soft"
        icon="close"
        :label="t('education.resetFilters')"
        @click="
          search = '';
          statusFilter = '';
          loadAssessments();
        "
      />
    </div>

    <div
      v-else-if="!error"
      class="edu-assessment-grid"
    >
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
            v-if="item.latestVersionNumber"
            class="edu-assessment-card__ver"
          >
            v{{ item.latestVersionNumber }}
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
              {{ item.avgScore !== null ? `${item.avgScore}%` : '—' }}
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

    <!-- Attempts Drawer -->
    <AppDialog
      v-model="showAttemptsDrawer"
      :title="selectedAssessment?.title ?? t('education.reviewAttempts')"
      :description="t('education.reviewAttempts')"
      size="l"
    >
      <div class="edu-attempts-drawer">
        <div
          v-if="loadingAttempts"
          class="edu-attempts-state"
        >
          {{ t('education.transfer_verifying') }}…
        </div>
        <p
          v-else-if="attemptsError"
          class="edu-error"
          role="alert"
        >
          {{ attemptsError }}
        </p>
        <div
          v-else-if="attempts.length === 0"
          class="edu-attempts-state"
        >
          {{ t('education.noResultsYet') }}
        </div>
        <div
          v-else
          class="edu-table-wrap"
          tabindex="0"
          :aria-label="t('education.reviewAttempts')"
        >
          <table class="edu-table">
            <caption class="edu-sr-only">{{ t('education.reviewAttempts') }}</caption>
            <thead>
              <tr>
                <th scope="col">{{ t('education.studentOne') }}</th>
                <th scope="col">{{ t('education.assessmentAttemptVersion') }}</th>
                <th scope="col">{{ t('education.assessmentAttemptStatus') }}</th>
                <th
                  scope="col"
                  class="edu-table__num"
                >
                  {{ t('education.parentScore') }}
                </th>
                <th
                  scope="col"
                  class="edu-table__num"
                >
                  %
                </th>
                <th scope="col">{{ t('education.date') }}</th>
                <th scope="col">{{ t('education.assessmentAttemptActions') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="att in attempts"
                :key="att.id"
              >
                <td>{{ att.studentName }}</td>
                <td>v{{ att.versionNumber }}</td>
                <td>
                  <AppBadge
                    :variant="att.passed ? 'success' : 'danger'"
                    size="s"
                  >
                    {{ t(`education.assessmentAttempt_${att.state}`) }}
                  </AppBadge>
                </td>
                <td class="edu-table__num">
                  {{ att.score !== null ? `${att.score} / ${att.maxScore}` : '—' }}
                </td>
                <td class="edu-table__num">
                  {{ att.percentage !== null ? `${att.percentage}%` : '—' }}
                </td>
                <td>{{ new Date(att.startedAt).toLocaleDateString(locale) }}</td>
                <td>
                  <AppButton
                    type="button"
                    @click="openReview(att)"
                    size="s"
                  >
                    {{ t('education.manualReview') }}
                  </AppButton>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Manual Review Form -->
        <div
          v-if="reviewAttemptId"
          class="edu-review-form"
        >
          <h3 class="edu-review-form__title">{{ t('education.manualReview') }}</h3>
          <div class="edu-grid-2">
            <AppInput
              id="assessment-review-score"
              :model-value="reviewScore ?? ''"
              @update:model-value="reviewScore = $event === '' ? null : Number($event)"
              :label="t('education.overrideScore')"
              type="number"
            />
            <AppInput
              id="assessment-review-notes"
              v-model="reviewNotes"
              :label="t('education.manualReviewNotes')"
              type="text"
              :placeholder="t('education.explanation')"
            />
          </div>
          <div class="edu-review-form__actions">
            <AppButton
              type="button"
              @click="reviewAttemptId = null"
              variant="secondary"
              size="s"
            >
              {{ t('education.cancel') }}
            </AppButton>
            <AppButton
              type="button"
              :loading="savingReview"
              :disabled="savingReview"
              @click="saveReview"
              variant="primary"
              size="s"
            >
              {{ t('education.save') }}
            </AppButton>
          </div>
        </div>
      </div>
    </AppDialog>

    <!-- Assign Modal -->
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
        <AppDropdown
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
            :disabled="assigning || !assignTargetId"
            @click="submitAssign"
            variant="primary"
          >
            {{ actT('assignSubmit') }}
          </AppButton>
        </div>
      </div>
    </AppDialog>
  </section>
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

.edu-attempts-drawer,
.edu-assign-form {
  display: flex;
  flex-direction: column;
  gap: var(--space-20);
}

.edu-review-form {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
  padding: var(--space-16);
  border: 1px solid var(--border);
  border-radius: var(--radius-control-m);
  background: var(--surface-2);
}

.edu-review-form__title {
  margin: 0;
  font-size: var(--type-body-medium-emphasis-size);
  font-weight: var(--type-body-medium-emphasis-weight);
  line-height: var(--type-body-medium-emphasis-line);
}

.edu-review-form__actions {
  display: flex;
  justify-content: flex-end;
  gap: var(--space-8);
}

.edu-assessment-list-view__empty,
.edu-attempts-state {
  padding: var(--space-48) var(--space-16);
  color: var(--text-2);
  text-align: center;
  overflow-wrap: anywhere;
}

.edu-assessment-list-view__empty {
  display: grid;
  justify-items: center;
  gap: var(--space-12);
}
</style>
