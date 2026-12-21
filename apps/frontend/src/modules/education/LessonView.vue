<script setup lang="ts">
import { personLabel } from '@/shared/formatting/person';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { resolvePageErrorKind } from '@/shared/errors/humanize';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import type { ContextMenuItem } from '@/shared/ui/menus/types';
import { computed, nextTick, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppUnsavedChangesDialog from '@/shared/ui/overlays/AppUnsavedChangesDialog.vue';
import { useUnsavedChangesGuard } from '@/shared/composables/useUnsavedChangesGuard';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { formatCalendarDate, formatZonedTime, zonedDay } from '@/shared/formatting/calendar';
import type { Lesson, Participant, ResultStatus } from './educationTypes';
import { educationApi } from './api';
import { curriculumSnapshotLabel } from './curriculum';
import { useEducationWorkspace } from './workspace';
import { useEducationMutation, useEducationResource, useEducationFeedback } from './resources';
import { useEducationI18n } from './i18n';
import { resultStatusKey } from './journal';
import { educationStatusVariant, lessonDisplayStatus, lessonStarted } from './status';
import MaterialList from './MaterialList.vue';
import EducationAttendanceCell from './EducationAttendanceCell.vue';
import { useAttendanceMarking } from './attendance';
const props = withDefaults(
  defineProps<{ mode?: 'detail' | 'participants' | 'materials' | 'results' | 'current' }>(),
  { mode: 'detail' },
);
const route = useRoute();
const auth = useAdminAuthStore();
const workspace = useEducationWorkspace();
const { t, locale, students } = useEducationI18n();
const offset = ref(0);
const { issue } = useEducationFeedback();
const { data, loading, error, refresh } = useEducationResource(
  async (org, signal) => {
    const id = String(route.params.id ?? '');
    const lesson =
      props.mode === 'current'
        ? await educationApi.current(org, signal)
        : await educationApi.lesson(org, id, signal);
    return {
      lesson,
      participants:
        props.mode === 'participants' && lesson
          ? await educationApi.participants(org, lesson.id, signal)
          : null,
      results:
        props.mode === 'results' && lesson
          ? await educationApi.lessonResults(org, lesson.id, signal)
          : null,
      materials:
        props.mode === 'materials' && lesson
          ? await educationApi.files(org, offset.value, lesson.id, signal)
          : null,
    };
  },
  [offset, () => route.params.id, () => props.mode],
);
const participantColumns = computed<AppDataTableColumn<Participant>[]>(() => [
  {
    key: 'name',
    label: t('education.students'),
    mobile: 'primary',
    value: (row) => personLabel(row.name),
  },
  { key: 'status', label: t('education.attendance') },
]);
let focusedResult = '';
watch(
  [() => route.fullPath, () => data.value?.results],
  async () => {
    if (focusedResult && focusedResult !== route.fullPath) focusedResult = '';
    if (
      props.mode !== 'results' ||
      !route.hash.startsWith('#result-student-') ||
      focusedResult ||
      !data.value?.results
    )
      return;
    await nextTick();
    const target = document.getElementById(route.hash.slice(1));
    if (!target) return;
    focusedResult = route.fullPath;
    target.focus({ preventScroll: true });
    target.scrollIntoView({ block: 'start' });
  },
  { flush: 'post', immediate: true },
);
const lessonContext = () => `${String(route.params.id ?? '')}:${props.mode}`;
const mutation = useEducationMutation(lessonContext);
const { busy, error: actionError, uncertain } = mutation;
const marking = useAttendanceMarking(
  lessonContext,
  () => (data.value?.lesson ? [data.value.lesson] : []),
  (lessonId, studentId, observed) => {
    const current = data.value;
    if (!current?.participants || current.lesson?.id !== lessonId) return;
    data.value = {
      ...current,
      participants: {
        items: current.participants.items.flatMap((item) =>
          item.id === studentId ? (observed ? [observed] : []) : [item],
        ),
      },
    };
  },
);
const homeworkRoute = computed(() => {
  const lesson = data.value?.lesson;
  return lesson
    ? { path: '/homework/new', query: { lessonId: lesson.id, groupId: lesson.groupId } }
    : undefined;
});
const lessonActions = computed<ContextMenuItem[]>(() => {
  const lesson = data.value?.lesson;
  if (!lesson) return [];
  const actions: ContextMenuItem[] = [];
  if (lesson.status !== 'completed' && homeworkRoute.value)
    actions.push({
      id: 'homework',
      label: t('education.homeworkCreateFromLesson'),
      icon: 'file-text',
      to: homeworkRoute.value,
    });
  if (lesson.status === 'scheduled' && marking.canManage())
    actions.push(
      {
        id: 'edit',
        label: t('education.editLesson'),
        icon: 'pencil',
        to: `/lessons/${lesson.id}/edit`,
      },
      { id: 'separator', kind: 'separator', label: '' },
      {
        id: 'cancel',
        label: t('education.cancelLesson'),
        icon: 'close',
        danger: true,
        disabled: busy.value || uncertain.value,
      },
    );
  return actions;
});
const started = computed(
  () => !!data.value?.lesson && lessonStarted(data.value.lesson, marking.now.value),
);
const displayStatus = computed<Lesson['status'] | 'now'>(() =>
  data.value?.lesson ? lessonDisplayStatus(data.value.lesson, marking.now.value) : 'scheduled',
);
const programLesson = computed(() =>
  curriculumSnapshotLabel(data.value?.lesson?.curriculumSnapshot),
);
const currentTab = computed(() =>
  props.mode === 'current' || props.mode === 'detail' ? 'detail' : props.mode,
);
const lessonTabs = computed<AppTabItem[]>(() => {
  const lessonId = data.value?.lesson?.id ?? String(route.params.id ?? '');
  return [
    { value: 'detail', label: t('education.openLesson'), to: `/lessons/${lessonId}` },
    {
      value: 'participants',
      label: t('education.participants'),
      to: `/lessons/${lessonId}/participants`,
    },
    { value: 'results', label: t('education.results'), to: `/lessons/${lessonId}/results` },
    {
      value: 'materials',
      label: t('education.materials'),
      to: `/lessons/${lessonId}/materials`,
    },
  ];
});
const confirmOpen = ref(false);
const pendingAction = ref<'complete' | 'cancel' | null>(null);
function statusLabel(value: Lesson['status'] | 'now'): string {
  return t(`education.${value === 'now' ? 'inProgress' : value}`);
}
function ask(action: 'complete' | 'cancel'): void {
  if (!marking.canManage()) return;
  pendingAction.value = action;
  confirmOpen.value = true;
}
async function confirmStatus(): Promise<void> {
  const lesson = data.value?.lesson;
  const action = pendingAction.value;
  if (!lesson || !action || !marking.canManage()) return;
  await mutation.run(
    () =>
      action === 'complete'
        ? educationApi.completeLesson(workspace.organizationId, lesson.id)
        : educationApi.cancelLesson(workspace.organizationId, lesson.id),
    async () => {
      confirmOpen.value = false;
      pendingAction.value = null;
      await refresh();
      await workspace.refreshHeader();
    },
  );
}
function time(value: string): string {
  return formatZonedTime(value, locale.value, workspace.header!.timezone);
}
function attendance(person: Participant, value?: string): void {
  const lesson = data.value?.lesson;
  if (!lesson || lesson.id !== String(route.params.id)) return;
  if (value === undefined) void marking.reconcile(lesson, person);
  else void marking.save(lesson, person, value);
}
async function reconcile(): Promise<void> {
  await refresh();
  if (!error.value) {
    uncertain.value = false;
    actionError.value = null;
  }
}
const resultStatuses: ResultStatus[] = ['pending', 'mastered', 'developing', 'needs_support'];
const reportDraft = reactive({ topic: '', summary: '', teacherComment: '' });
const resultDrafts = reactive(new Map<string, { status: ResultStatus; comment: string }>());
const dirtyResults = reactive(new Set<string>());
const dirtyReport = ref(false);
const draftKey = (lessonId: string, studentId: string) => `${lessonId}:${studentId}`;

const { discardOpen, confirmDiscard } = useUnsavedChangesGuard(
  computed(() => dirtyReport.value || dirtyResults.size > 0),
);

watch(
  () => [data.value?.lesson?.id, data.value?.results] as const,
  ([lessonId, value]) => {
    if (!lessonId || !value) return;
    if (!dirtyReport.value) {
      if (value.report) {
        reportDraft.topic = value.report.topic;
        reportDraft.summary = value.report.summary;
        reportDraft.teacherComment = value.report.teacherComment ?? '';
      } else {
        reportDraft.topic = '';
        reportDraft.summary = '';
        reportDraft.teacherComment = '';
      }
    }
    for (const item of value.items) {
      const key = draftKey(lessonId, item.id);
      if (!dirtyResults.has(key)) {
        resultDrafts.set(key, { status: item.status, comment: item.comment ?? '' });
      }
    }
  },
  { immediate: true },
);
async function saveReport(): Promise<void> {
  const lesson = data.value?.lesson;
  if (!lesson || !marking.canManage()) return;
  await mutation.run(
    () =>
      educationApi.saveLessonReport(workspace.organizationId, lesson.id, {
        topic: reportDraft.topic,
        summary: reportDraft.summary,
        teacherComment:
          reportDraft.teacherComment.trim() === '' ? null : reportDraft.teacherComment,
      }),
    async () => {
      dirtyReport.value = false;
      await refresh();
    },
  );
}
async function saveResult(studentId: string): Promise<void> {
  if (!marking.canManage()) return;
  const lesson = data.value?.lesson;
  const key = lesson ? draftKey(lesson.id, studentId) : '';
  const draft = key ? resultDrafts.get(key) : undefined;
  if (!lesson || !draft) return;
  await mutation.run(
    () =>
      educationApi.saveLessonResult(workspace.organizationId, lesson.id, studentId, {
        status: draft.status,
        comment: draft.comment.trim() === '' ? null : draft.comment,
      }),
    async () => {
      dirtyResults.delete(key);
      await refresh();
    },
  );
}
</script>
<template>
  <AppEntityPage
    width="wide"
    :tabs="data?.lesson ? lessonTabs : undefined"
    :active-tab="currentTab"
    :tabs-label="t('education.openLesson')"
    :title="data?.lesson?.title ?? t('education.openLesson')"
    :back-to="'/calendar'"
    :loading="loading"
    :error="error ? issue(error) : null"
    :error-kind="resolvePageErrorKind(error)"
    @retry="refresh"
  >
    <template
      v-if="data?.lesson"
      #status
    >
      <AppBadge
        size="s"
        data-lesson-status
        :variant="educationStatusVariant(displayStatus)"
      >
        {{ statusLabel(displayStatus) }}
      </AppBadge>
    </template>
    <template
      v-if="data?.lesson"
      #meta
    >
      <RouterLink
        :to="`/groups/${data.lesson.groupId}`"
        class="app-compact-link"
      >
        {{ data.lesson.groupName }}
      </RouterLink>
      <span>
        {{
          formatCalendarDate(zonedDay(data.lesson.startsAt, workspace.header!.timezone), locale, {
            dateStyle: 'long',
          })
        }}
        · {{ time(data.lesson.startsAt) }} – {{ time(data.lesson.endsAt) }}
      </span>
      <span v-if="data.lesson.location">{{ data.lesson.location }}</span>
    </template>
    <template
      v-if="data?.lesson"
      #actions
    >
      <AppButton
        v-if="data.lesson.status === 'completed' && auth.can('education.homework.manage')"
        :to="homeworkRoute"
        :variant="props.mode === 'detail' || props.mode === 'current' ? 'primary' : 'secondary'"
      >
        {{ t('education.homeworkCreateFromLesson') }}
      </AppButton>
      <AppButton
        v-if="data.lesson.status === 'scheduled' && marking.canManage()"
        type="button"
        :disabled="busy || uncertain || !started"
        variant="primary"
        @click="ask('complete')"
      >
        {{ t('education.completeLesson') }}
      </AppButton>
    </template>
    <template
      v-if="lessonActions.length"
      #menu
    >
      <AppContextMenu
        show-trigger
        :contextual="false"
        :items="lessonActions"
        :label="t('menus.actionsFor', { name: data?.lesson?.title ?? '' })"
        @select="
          (item) => {
            if (item.id === 'cancel') ask('cancel');
          }
        "
      />
    </template>

    <AppEmptyState
      v-if="data && !data.lesson"
      :title="t('education.noCurrent')"
    >
      <AppButton
        leading-icon="plus"
        to="/lessons/new"
        variant="soft"
      >
        {{ t('education.createLesson') }}
      </AppButton>
    </AppEmptyState>
    <template v-if="data?.lesson">
      <AppPageSection
        v-if="props.mode === 'detail' || props.mode === 'current'"
        padding="compact"
      >
        <p>{{ students(data.lesson.studentCount) }} · {{ workspace.header!.timezone }}</p>
        <p v-if="programLesson">
          <strong>{{ t('education.curriculumLesson') }}</strong>
          · {{ programLesson }}
        </p>
      </AppPageSection>
      <p
        v-if="
          data.lesson.status !== 'scheduled' &&
          (props.mode === 'detail' || props.mode === 'participants')
        "
        class="app-secondary-text"
      >
        {{ t('education.lessonLocked') }}
      </p>
      <AppPageSection
        v-if="data.participants"
        :title="t('education.attendance')"
      >
        <AppDataTable
          :columns="participantColumns"
          :rows="data.participants.items"
          row-key="id"
          :label="t('education.attendance')"
          :empty="t('education.noParticipants')"
          mobile-layout="list"
        >
          <template #cell-status="{ row: person }">
            <EducationAttendanceCell
              :id="`education-attendance-${person.id}`"
              :label="`${t('education.attendance')}: ${personLabel(person.name)}`"
              :status="person.status"
              :reason="marking.reason(data.lesson)"
              :state="marking.cell(data.lesson.id, person.id)"
              @change="attendance(person, $event)"
              @reconcile="attendance(person)"
            />
          </template>
        </AppDataTable>
      </AppPageSection>
      <AppPageSection
        v-if="data.results"
        :title="t('education.results')"
      >
        <p
          v-if="actionError"
          class="app-feedback-error"
          role="alert"
        >
          {{ uncertain ? t('education.uncertain') : issue(actionError) }}
        </p>
        <AppButton
          v-if="uncertain"
          type="button"
          @click="reconcile"
          variant="soft"
        >
          {{ t('education.checkList') }}
        </AppButton>
        <p
          v-if="data.lesson.status === 'scheduled'"
          class="app-secondary-text"
        >
          {{ t('education.resultsNotCompleted') }}
        </p>
        <p
          v-if="data.lesson.status === 'cancelled'"
          class="app-secondary-text"
        >
          {{ t('education.resultsCancelled') }}
        </p>
        <template v-if="data.lesson.status === 'completed'">
          <AppDisclosure :label="t('education.lessonReport')">
            <AppFormPage
              width="full"
              :show-actions="marking.canManage()"
              :show-cancel="false"
              :submit-disabled="!marking.canManage() || busy || uncertain"
              :submit-label="t('education.saveReport')"
              @submit="saveReport"
            >
              <AppInput
                id="education-report-topic"
                v-model="reportDraft.topic"
                :label="t('education.reportTopic')"
                :maxlength="240"
                required
                :disabled="busy || uncertain"
                :readonly="!marking.canManage()"
                @update:model-value="dirtyReport = true"
              />
              <AppInput
                id="education-report-summary"
                v-model="reportDraft.summary"
                :label="t('education.reportSummary')"
                multiline
                :rows="4"
                :maxlength="4000"
                required
                :disabled="busy || uncertain"
                :readonly="!marking.canManage()"
                @update:model-value="dirtyReport = true"
              />
              <AppInput
                id="education-report-comment"
                v-model="reportDraft.teacherComment"
                :label="t('education.teacherComment')"
                multiline
                :rows="4"
                :maxlength="4000"
                :disabled="busy || uncertain"
                :readonly="!marking.canManage()"
                @update:model-value="dirtyReport = true"
              />
            </AppFormPage>
          </AppDisclosure>
          <h3>{{ t('education.students') }}</h3>
          <AppContentState
            v-if="!data.results.items.length"
            :empty="t('education.noLessonResults')"
          />
          <AppItemList v-else>
            <li
              v-for="person in data.results.items"
              :key="person.id"
              :id="`result-student-${person.id}`"
              tabindex="-1"
              class="app-item-list__row"
              data-result-student
            >
              <div class="app-field-stack">
                <strong>{{ personLabel(person.name) }}</strong>
                <AppFormPage
                  v-if="marking.canManage()"
                  width="full"
                  :show-cancel="false"
                  :submit-disabled="busy || uncertain"
                  :submit-label="t('education.saveResult')"
                  @submit="saveResult(person.id)"
                >
                  <AppDropdown
                    :id="`education-result-${person.id}`"
                    :label="`${t('education.results')}: ${personLabel(person.name)}`"
                    :model-value="
                      resultDrafts.get(draftKey(data.lesson.id, person.id))?.status ?? person.status
                    "
                    :options="
                      resultStatuses.map((value) => ({
                        value,
                        label: t(`education.${resultStatusKey(value)}`),
                      }))
                    "
                    :disabled="busy || uncertain"
                    show-label
                    @update:model-value="
                      (value) => {
                        const key = draftKey(data!.lesson!.id, person.id);
                        dirtyResults.add(key);
                        resultDrafts.set(key, {
                          status: String(value) as ResultStatus,
                          comment: resultDrafts.get(key)?.comment ?? person.comment ?? '',
                        });
                      }
                    "
                  />
                  <AppInput
                    :id="`education-result-comment-${person.id}`"
                    class="app-secondary-text"
                    :label="t('education.resultComment')"
                    multiline
                    :rows="2"
                    :model-value="
                      resultDrafts.get(draftKey(data.lesson.id, person.id))?.comment ??
                      person.comment ??
                      ''
                    "
                    :maxlength="1000"
                    :disabled="busy || uncertain"
                    @update:model-value="
                      (value) => {
                        const key = draftKey(data!.lesson!.id, person.id);
                        dirtyResults.add(key);
                        const draft = resultDrafts.get(key) ?? {
                          status: person.status,
                          comment: '',
                        };
                        draft.comment = String(value);
                        resultDrafts.set(key, draft);
                      }
                    "
                  />
                </AppFormPage>
                <template v-else>
                  <AppBadge
                    size="s"
                    :variant="educationStatusVariant(person.status)"
                  >
                    {{ t(`education.${resultStatusKey(person.status)}`) }}
                  </AppBadge>
                  <p v-if="person.comment">{{ person.comment }}</p>
                </template>
              </div>
            </li>
          </AppItemList>
        </template>
        <AppItemList v-if="data.lesson.status === 'cancelled' && data.results.items.length">
          <li
            v-for="person in data.results.items"
            :key="person.id"
            class="app-item-list__row"
          >
            <strong>{{ personLabel(person.name) }}</strong>
            <span>
              {{ t(`education.${resultStatusKey(person.status)}`) }}
              <template v-if="person.comment">· {{ person.comment }}</template>
            </span>
          </li>
        </AppItemList>
      </AppPageSection>
      <AppPageSection
        v-if="data.materials"
        :title="t('education.materials')"
      >
        <AppButton
          v-if="data.lesson.status !== 'cancelled'"
          :to="`/materials/upload?lesson=${data.lesson.id}`"
          variant="soft"
        >
          {{ t('education.uploadMaterials') }}
        </AppButton>
        <p
          v-if="data.lesson.status === 'completed'"
          class="app-secondary-text"
        >
          {{ t('education.materialLocked') }}
        </p>
        <MaterialList
          :page="data.materials"
          :deletable="data.lesson.status !== 'completed'"
          @refresh="refresh"
        />
        <AppPagination
          mode="offset"
          :offset="offset"
          :limit="50"
          :next-offset="data.materials.nextOffset"
          :loading="loading"
          :label="t('education.materials')"
          @update:offset="offset = $event"
        />
      </AppPageSection>
    </template>
    <AppConfirmDialog
      v-model="confirmOpen"
      :title="
        pendingAction === 'cancel' ? t('education.cancelLesson') : t('education.completeLesson')
      "
      :description="
        pendingAction === 'cancel' ? t('education.cancelConfirm') : t('education.completeConfirm')
      "
      :confirm-label="
        pendingAction === 'cancel' ? t('education.cancelLesson') : t('education.completeLesson')
      "
      :cancel-label="t('education.cancel')"
      :busy="busy"
      :danger="pendingAction === 'cancel'"
      @confirm="confirmStatus"
    >
      <p
        v-if="actionError"
        class="app-feedback-error"
        role="alert"
      >
        {{ uncertain ? t('education.uncertain') : issue(actionError) }}
      </p>
    </AppConfirmDialog>
  </AppEntityPage>
  <AppUnsavedChangesDialog
    v-model="discardOpen"
    @discard="confirmDiscard"
  />
</template>
