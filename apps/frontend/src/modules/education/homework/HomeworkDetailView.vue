<script setup lang="ts">
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { educationStatusVariant } from '../status';
import { resolvePageErrorKind } from '@/shared/errors/humanize';
import { resultStatusKey } from '../journal';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import EducationStudentPicker from '../EducationStudentPicker.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import { useEducationWorkspace } from '../workspace';
import { useEducationI18n } from '../i18n';
import { useEducationFeedback } from '../resources';
import HomeworkForm from './HomeworkForm.vue';
import HomeworkFiles from './HomeworkFiles.vue';
import HomeworkActivitySummary from './HomeworkActivitySummary.vue';
import { homeworkApi } from './api';
import {
  useOrganizationMutation,
  useOrganizationResource,
} from '@/shared/composables/useOrganizationResource';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';

interface SubmissionRow {
  recipientId: string;
  submissionId?: string | null;
  studentId: string;
  name: string;
  state: string;
  submittedAt?: string | null;
  late?: boolean;
  resultStatus?: string | null;
}

const submissionColumns = computed<AppDataTableColumn<SubmissionRow>[]>(() => [
  { key: 'student', label: t('education.student'), mobile: 'primary' },
  { key: 'state', label: t('education.homeworkState') },
  { key: 'submittedAt', label: t('education.homeworkSubmittedAt') },
  { key: 'resultStatus', label: t('education.results') },
]);
const workspace = useEducationWorkspace(),
  route = useRoute(),
  { t, locale } = useEducationI18n(),
  { issue } = useEducationFeedback();
const id = computed(() => String(route.params.id ?? ''));
const offset = ref(0),
  historyOffset = ref(0),
  editing = ref(false);
const selected = ref<string[]>([]),
  confirm = ref(false),
  action = ref<'publish' | 'close' | 'archive'>('publish');
const { data, loading, error, refresh } = useOrganizationResource(
  () => workspace.organizationId,
  async (org, signal) => {
    const [detail, submissions, history] = await Promise.all([
      homeworkApi.detail(org, id.value, signal),
      homeworkApi.submissions(org, id.value, offset.value, signal),
      homeworkApi.history(org, id.value, historyOffset.value, signal),
    ]);
    return { ...detail, submissions, history };
  },
  [id, offset, historyOffset],
);
const {
  busy,
  error: actionError,
  uncertain,
  run,
} = useOrganizationMutation(
  () => workspace.organizationId,
  () => id.value,
);
watch(id, () => {
  offset.value = 0;
  historyOffset.value = 0;
  editing.value = false;
  selected.value = [];
  confirm.value = false;
});
const timezone = computed(() => workspace.header?.timezone ?? 'UTC');
function propose(value: 'publish' | 'close' | 'archive'): void {
  action.value = value;
  confirm.value = true;
}
async function lifecycle(): Promise<void> {
  if (!data.value) return;
  const version = data.value.assignment.version;
  await run(
    () => homeworkApi.lifecycle(workspace.organizationId, id.value, action.value, version),
    async () => {
      confirm.value = false;
      await refresh();
      void workspace.refreshHeader();
    },
  );
}
async function addRecipients(): Promise<void> {
  if (!data.value || !selected.value.length) return;
  await run(
    () =>
      homeworkApi.recipients(
        workspace.organizationId,
        id.value,
        data.value!.assignment.version,
        selected.value,
      ),
    async () => {
      selected.value = [];
      await refresh();
    },
  );
}
async function reconcile(): Promise<void> {
  await refresh();
  if (!error.value && data.value) {
    uncertain.value = false;
    actionError.value = null;
  }
}
</script>
<template>
  <AppEntityPage
    class="edu-page-title"
    width="wide"
    :title="data?.assignment.title ?? t('education.homework')"
    :back-to="'/homework'"
    :loading="loading"
    :error="error ? issue(error) : null"
    :error-kind="resolvePageErrorKind(error)"
    @retry="refresh"
  >
    <p
      v-if="actionError"
      class="app-feedback-error"
      role="alert"
    >
      {{ issue(actionError) }}
    </p>
    <p
      v-if="uncertain"
      role="alert"
    >
      {{ t('education.homeworkUncertain') }}
      <AppButton
        icon="restart"
        :label="t('education.homeworkReload')"
        variant="secondary"
        @click="reconcile"
      />
    </p>
    <template v-if="data">
      <HomeworkForm
        v-if="editing"
        :assignment="data.assignment"
        @saved="
          editing = false;
          refresh();
        "
        @cancel="editing = false"
      />
      <template v-else>
        <AppPageSection>
          <div class="app-inline-actions">
            <AppBadge
              size="s"
              :variant="educationStatusVariant(data.assignment.status)"
            >
              {{ t(`education.homework${data.assignment.status}`) }}
            </AppBadge>
            <span>{{ t('education.homeworkVersion') }} {{ data.assignment.version }}</span>
          </div>
          <p class="app-multiline">{{ data.assignment.description }}</p>
          <h2>{{ t('common.instructions') }}</h2>
          <p class="app-multiline">{{ data.assignment.instructions }}</p>
          <p>
            {{ t('education.homeworkDue') }}:
            {{
              data.assignment.dueAt
                ? formatDateTime(data.assignment.dueAt, locale, timezone)
                : t('education.homeworkNoDue')
            }}
            <span v-if="data.assignment.allowLate">· {{ t('education.homeworkLateAllowed') }}</span>
          </p>
          <HomeworkActivitySummary
            v-if="data.assignment.type === 'typing' || data.assignment.type === 'activity'"
            :assignment="data.assignment"
          />
          <RouterLink
            v-if="data.assignment.lessonId"
            :to="`/lessons/${data.assignment.lessonId}`"
            class="app-compact-link"
          >
            {{ t('education.lesson') }}
          </RouterLink>
          <div class="app-inline-actions">
            <AppButton
              leading-icon="pencil"
              v-if="['DRAFT', 'PUBLISHED'].includes(data.assignment.status)"
              variant="secondary"
              :disabled="busy || uncertain"
              @click="editing = true"
            >
              {{ t('education.edit') }}
            </AppButton>
            <AppButton
              v-if="data.assignment.status === 'DRAFT'"
              :disabled="busy || uncertain"
              @click="propose('publish')"
            >
              {{ t('education.homeworkPublish') }}
            </AppButton>
            <AppButton
              v-if="data.assignment.status === 'PUBLISHED'"
              variant="secondary"
              :disabled="busy || uncertain"
              @click="propose('close')"
            >
              {{ t('education.homeworkClose') }}
            </AppButton>
            <AppButton
              v-if="data.assignment.status === 'CLOSED'"
              variant="secondary"
              :disabled="busy || uncertain"
              @click="propose('archive')"
            >
              {{ t('education.homeworkArchive') }}
            </AppButton>
          </div>
          <HomeworkFiles
            :organization-id="workspace.organizationId"
            :assignment-id="id"
            :files="data.assignment.files ?? []"
            :editable="data.assignment.status === 'DRAFT'"
            :title="t('education.homeworkMaterials')"
            @changed="refresh"
          />
        </AppPageSection>
        <AppPageSection :title="t('education.homeworkRecipients')">
          <div
            v-if="data.assignment.status === 'PUBLISHED'"
            class="app-field-stack"
          >
            <EducationStudentPicker
              v-model="selected"
              multiple
              :label="t('education.students')"
              :disabled="busy || uncertain"
            />
            <div class="app-inline-actions">
              <AppButton
                variant="secondary"
                :disabled="!selected.length || busy || uncertain"
                @click="addRecipients"
              >
                {{ t('education.homeworkAddRecipients') }}
              </AppButton>
            </div>
          </div>
          <AppDataTable
            :columns="submissionColumns"
            :pagination="{
              offset: data.submissions.offset,
              limit: data.submissions.limit,
              total: null,
              nextOffset: data.submissions.nextOffset,
              label: t('education.homeworkRecipients'),
              loading,
            }"
            @update:offset="offset = $event"
            :rows="data.submissions.items"
            row-key="recipientId"
            :label="t('education.homeworkRecipients')"
            :empty="t('education.noHomework')"
            :refreshable="{ loading }"
            mobile-layout="accordion"
            @retry="refresh"
          >
            <template #cell-student="{ row }">
              <RouterLink
                v-if="row.submissionId"
                :to="`/homework/submissions/${row.submissionId}`"
                class="app-compact-link"
              >
                {{ row.name }}
              </RouterLink>
              <RouterLink
                v-else
                :to="`/students/${row.studentId}`"
                class="app-compact-link"
              >
                {{ row.name }}
              </RouterLink>
            </template>
            <template #cell-state="{ row }">
              {{ t(`education.homework${row.state}`) }}
            </template>
            <template #cell-submittedAt="{ row }">
              {{ formatDateTime(row.submittedAt, locale, timezone) }}
              <strong
                v-if="row.late"
                class="app-feedback-error"
              >
                · {{ t('education.homeworkLate') }}
              </strong>
            </template>
            <template #cell-resultStatus="{ row }">
              {{ row.resultStatus ? t(`education.${resultStatusKey(row.resultStatus)}`) : '—' }}
            </template>
          </AppDataTable>
        </AppPageSection>
        <AppPageSection :title="t('education.homeworkHistory')">
          <AppItemList flush>
            <li
              v-for="revision in data.history.items"
              :key="revision.version"
              class="app-item-list__row"
            >
              <span>
                {{ t('education.homeworkVersion') }} {{ revision.version }} ·
                {{ t(`education.homeworkEvent${revision.action}`) }}
              </span>
              <time>{{ formatDateTime(revision.createdAt, locale, timezone) }}</time>
            </li>
          </AppItemList>
          <AppPagination
            mode="offset"
            :offset="data.history.offset"
            :limit="data.history.limit"
            :next-offset="data.history.nextOffset"
            :loading="loading"
            :label="t('education.homeworkHistory')"
            @update:offset="historyOffset = $event"
          />
        </AppPageSection>
      </template>
    </template>
    <AppConfirmDialog
      v-model="confirm"
      :title="t(`education.homework${action[0]!.toUpperCase()}${action.slice(1)}`)"
      :description="
        t(action === 'publish' ? 'education.homeworkPublishHint' : 'education.homeworkCloseHint')
      "
      :confirm-label="t(`education.homework${action[0]!.toUpperCase()}${action.slice(1)}`)"
      :busy="busy"
      @confirm="lifecycle"
    />
  </AppEntityPage>
</template>
