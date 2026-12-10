<script setup lang="ts">
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
import { computed, nextTick, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { ApiError, SupersededOperationError } from '@/shared/api/errors';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import type { MenuItem } from '@/shared/ui/menus/types';
import { Archive, Trash2 } from '@/shared/ui/icons';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import { educationApi, type Group, type Student } from './api';
import { useEducationWorkspace } from './workspace';
import {
  educationPageErrorKind,
  useEducationError,
  useEducationMutation,
  useEducationResource,
} from './resources';
import { useEducationI18n } from './i18n';
import EducationState from './EducationState.vue';
import EducationActionError from './EducationActionError.vue';
import GroupCurriculumPanel from './GroupCurriculumPanel.vue';
import GroupTeachersPanel from './GroupTeachersPanel.vue';
import GroupNavigation from './GroupNavigation.vue';
import GroupLinksPanel from './GroupLinksPanel.vue';
import EducationGroupPicker from './EducationGroupPicker.vue';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
const route = useRoute();
const router = useRouter();
const workspace = useEducationWorkspace();
const auth = useAdminAuthStore();
const { t, students } = useEducationI18n();
const issue = useEducationError();
const id = computed(() => String(route.params.id ?? ''));
const active = computed(() => {
  switch (route.name) {
    case 'education-group-attendance':
      return 'attendance';
    case 'education-group-journal':
      return 'journal';
    case 'education-group-activities':
      return 'activities';
    default:
      return 'roster';
  }
});
const showRoster = computed(() => active.value === 'roster');
const offset = ref(0);
const groupResource = useEducationResource(
  (org, signal) => educationApi.group(org, id.value, signal),
  [id],
);
const roster = useEducationResource(
  async (org, signal) => {
    if (!showRoster.value) return null;
    const groupId = id.value;
    return { groupId, page: await educationApi.groupStudents(org, groupId, offset.value, signal) };
  },
  [id, offset, showRoster],
);
const group = computed(() =>
  groupResource.data.value?.id === id.value ? groupResource.data.value : null,
);
const rosterPage = computed(() =>
  roster.data.value?.groupId === id.value ? roster.data.value.page : null,
);
const rosterRows = computed(() => rosterPage.value?.items ?? []);
const rosterColumns = computed<AppDataTableColumn<Student>[]>(() => [
  { key: 'name', label: t('education.students'), mobile: 'primary' },
]);
const name = ref('');
const archived = computed(() => !!group.value?.archivedAt);
const canManageRoster = computed(
  () => !!group.value && !archived.value && auth.can('education.people.manage'),
);
const canManage = computed(() => auth.can('education.people.manage'));
const mutation = useEducationMutation(id);
const { busy, error: actionError, uncertain } = mutation;
const renameOpen = ref(false);
const archiveOpen = ref(false);
const removeOpen = ref(false);
const transferOpen = ref(false);
const selected = ref<Student | null>(null);
const targetGroupId = ref('');
const targetGroup = ref<Group | null>(null);
const openLessons = ref(false);
const lessonsOffset = ref(0);
const lessonsHeading = ref<InstanceType<typeof AppPageSection> | null>(null);
const scheduled = useEducationResource(
  (org, signal) =>
    openLessons.value
      ? educationApi.groupScheduledLessons(org, id.value, lessonsOffset.value, signal)
      : Promise.resolve(null),
  [id, openLessons, lessonsOffset],
);
const membershipNotice = ref<{ id: string; group: string; enrolled: boolean }[]>([]);
let membershipChange: { studentId: string; target: Group | null } | null = null;
const rosterSection = ref<InstanceType<typeof AppPageSection> | null>(null);
const transientReason = computed(() =>
  uncertain.value
    ? t('education.uncertain')
    : busy.value
      ? t('education.groupOperationInProgress')
      : undefined,
);
const groupActions = computed<MenuItem[]>(() =>
  canManageRoster.value
    ? [
        {
          id: 'rename',
          label: t('education.renameGroup'),
          disabled: !!transientReason.value,
          description: transientReason.value,
        },
        {
          id: 'archive',
          label: t('education.archiveGroup'),
          icon: Archive,
          danger: true,
          disabled: !!transientReason.value,
          description: transientReason.value,
        },
      ]
    : [],
);
const studentActions = computed<MenuItem[]>(() => {
  if (!canManageRoster.value) return [];
  const reason = transientReason.value;
  return [
    { id: 'add', label: t('education.addToAnotherGroup'), disabled: !!reason, description: reason },
    { id: 'transfer', label: t('education.transfer'), disabled: !!reason, description: reason },
    { id: 'separate-remove', kind: 'separator', label: '' },
    {
      id: 'remove',
      label: t('education.removeFromGroup'),
      icon: Trash2,
      danger: true,
      disabled: !!transientReason.value,
      description: transientReason.value,
    },
  ];
});

function personLabel(student: Student): string {
  const name = student.name?.trim();
  if (!name) return student.id;
  const duplicates = rosterRows.value.some(
    (person) => person.id !== student.id && person.name?.trim() === name,
  );
  return duplicates ? `${name} (${student.id.slice(0, 8)})` : name;
}

function rosterElement(): HTMLElement | null {
  const element: unknown = rosterSection.value?.$el;
  return element instanceof HTMLElement ? element : null;
}
function rosterNeighbors(studentId: string): string[] {
  const ids = [...(rosterElement()?.querySelectorAll<HTMLElement>('[data-student-id]') ?? [])].map(
    (row) => row.dataset.studentId ?? '',
  );
  const index = ids.indexOf(studentId);
  return index >= 0 ? [...ids.slice(index + 1), ...ids.slice(0, index).reverse()] : [];
}
async function focusRoster(neighbors: readonly string[]): Promise<void> {
  await nextTick();
  const section = rosterElement();
  for (const id of neighbors) {
    const link = [...(section?.querySelectorAll<HTMLElement>('[data-student-id]') ?? [])].find(
      (item) => item.dataset.studentId === id,
    );
    const target =
      link?.closest('[data-row-key]')?.querySelector<HTMLElement>('button[data-context-trigger]') ??
      link;
    if (target) {
      target.focus();
      return;
    }
  }
  const heading = section?.querySelector('h2');
  if (heading) {
    heading.tabIndex = -1;
    heading.focus();
  }
}
let lastNeighbors: string[] = [];
let groupRevision = 0;

watch(
  [id, () => workspace.revision],
  () => {
    groupRevision++;
    offset.value = 0;
    renameOpen.value = false;
    archiveOpen.value = false;
    removeOpen.value = false;
    transferOpen.value = false;
    selected.value = null;
    targetGroupId.value = '';
    targetGroup.value = null;
    openLessons.value = false;
    lessonsOffset.value = 0;
    membershipChange = null;
    membershipNotice.value = [];
    lastNeighbors = [];
  },
  { flush: 'sync' },
);
watch(showRoster, (visible) => {
  if (!visible) {
    renameOpen.value = false;
    archiveOpen.value = false;
    closeDialogs();
  }
});

async function runGroupAction<T>(
  action: (organizationId: string, groupId: string) => Promise<T>,
  accept: () => Promise<void>,
): Promise<void> {
  const revision = groupRevision;
  const groupId = id.value;
  const organizationId = workspace.organizationId;
  await mutation.run(
    async () => {
      try {
        return await action(organizationId, groupId);
      } catch (error) {
        if (revision !== groupRevision) throw new SupersededOperationError();
        throw error;
      }
    },
    async () => {
      if (revision === groupRevision) await accept();
    },
  );
}

async function saveName(): Promise<void> {
  const requestedName = name.value.trim();
  if (
    !canManageRoster.value ||
    !renameOpen.value ||
    !requestedName ||
    requestedName === group.value?.name
  )
    return;
  await runGroupAction(
    (orgId, groupId) => educationApi.updateGroup(orgId, groupId, requestedName),
    async () => {
      await groupResource.refresh();
      renameOpen.value = false;
    },
  );
}
async function archive(): Promise<void> {
  if (!archiveOpen.value || !canManageRoster.value) return;
  const revision = groupRevision;
  await runGroupAction(
    (orgId, groupId) => educationApi.archiveGroup(orgId, groupId),
    async () => {
      archiveOpen.value = false;
      openLessons.value = false;
      await groupResource.refresh();
    },
  );
  const failure = actionError.value;
  if (
    revision === groupRevision &&
    failure instanceof ApiError &&
    failure.meta?.educationCode === 'group_has_scheduled_lessons'
  ) {
    archiveOpen.value = false;
    openLessons.value = true;
    await nextTick();
    const heading = (lessonsHeading.value?.$el as HTMLElement | undefined)?.querySelector('h2');
    if (heading) {
      heading.tabIndex = -1;
      heading.focus();
    }
  }
}
function chooseStudentAction(studentId: string, item: MenuItem): void {
  const currentAction = studentActions.value.find((action) => action.id === item.id);
  const student = rosterRows.value.find((item) => item.id === studentId);
  if (!student || !currentAction || currentAction.disabled || busy.value || uncertain.value) return;
  selected.value = student;
  lastNeighbors = rosterNeighbors(student.id);
  actionError.value = null;
  membershipNotice.value = [];
  if (currentAction.id === 'add') {
    void router.push({
      name: 'education-enroll-student',
      query: { student: student.id, fromGroup: id.value },
    });
  } else if (currentAction.id === 'remove') removeOpen.value = true;
  else if (currentAction.id === 'transfer') {
    targetGroupId.value = '';
    targetGroup.value = null;
    transferOpen.value = true;
  }
}
async function finishStudentChange(): Promise<void> {
  const neighbors = lastNeighbors;
  const revision = groupRevision;
  removeOpen.value = false;
  transferOpen.value = false;
  selected.value = null;
  membershipChange = null;
  await Promise.all([roster.refresh(), groupResource.refresh()]);
  if (revision === groupRevision) await focusRoster(neighbors);
}
async function remove(): Promise<void> {
  const student = selected.value;
  if (!student || !removeOpen.value || !canManageRoster.value) return;
  if (busy.value || uncertain.value) return;
  membershipChange = { studentId: student.id, target: null };
  await runGroupAction(
    (orgId, groupId) => educationApi.removeGroupStudent(orgId, groupId, student.id),
    finishStudentChange,
  );
}
async function transfer(): Promise<void> {
  const student = selected.value;
  if (
    !student ||
    !transferOpen.value ||
    !canManageRoster.value ||
    !targetGroup.value ||
    busy.value ||
    uncertain.value
  )
    return;
  const target = targetGroup.value.id;
  membershipChange = { studentId: student.id, target: targetGroup.value };
  await runGroupAction(
    (orgId, groupId) => educationApi.transferStudent(orgId, groupId, student.id, target),
    finishStudentChange,
  );
}
function chooseGroupAction(item: MenuItem): void {
  if (!canManageRoster.value || busy.value || uncertain.value) return;
  actionError.value = null;
  if (item.id === 'archive') archiveOpen.value = true;
  else if (item.id === 'rename' && group.value) {
    name.value = group.value.name;
    renameOpen.value = true;
  }
}
function closeDialogs(): void {
  if (busy.value) return;
  removeOpen.value = false;
  transferOpen.value = false;
  selected.value = null;
  if (!uncertain.value) actionError.value = null;
}
async function reconcile(): Promise<void> {
  if (busy.value) return;
  const revision = groupRevision;
  const request = membershipChange;
  const org = workspace.organizationId;
  const groupId = id.value;
  busy.value = true;
  try {
    await Promise.all([roster.refresh(), groupResource.refresh()]);
    if (
      groupResource.error.value ||
      roster.error.value ||
      revision !== groupRevision ||
      !group.value
    )
      return;
    if (request) {
      const card = await educationApi.student(org, request.studentId);
      if (revision !== groupRevision) return;
      const groups = card.groups;
      const stillInSource = groups.some((group) => group.id === groupId);
      const inTarget = !!request.target && groups.some((group) => group.id === request.target!.id);
      membershipNotice.value = [{ id: groupId, group: group.value.name, enrolled: stillInSource }];
      if (request.target)
        membershipNotice.value.push({
          id: request.target.id,
          group: request.target.name,
          enrolled: inTarget,
        });
      if (!stillInSource) await finishStudentChange();
    }
    if (revision !== groupRevision) return;
    if (archived.value) archiveOpen.value = false;
    if (renameOpen.value && group.value.name === name.value.trim()) renameOpen.value = false;
    uncertain.value = false;
    actionError.value = null;
  } catch (caught) {
    if (revision === groupRevision) actionError.value = caught;
  } finally {
    if (revision === groupRevision) busy.value = false;
  }
}
</script>
<template>
  <AppEntityPage
    width="wide"
    :title="group?.name ?? t('education.group')"
    back-to="/people?tab=groups"
    :back-label="t('education.groups')"
    :loading="groupResource.loading.value && !group"
    :error="groupResource.error.value ? issue(groupResource.error.value) : null"
    :error-kind="educationPageErrorKind(groupResource.error.value)"
    @retry="groupResource.refresh"
  >
    <template
      v-if="group && (archived || group.studentCount !== undefined)"
      #status
    >
      <span v-if="group.studentCount !== undefined">{{ students(group.studentCount) }}</span>
      <EducationStatusBadge
        v-if="archived"
        status="cancelled"
      >
        {{ t('education.archived') }}
      </EducationStatusBadge>
    </template>
    <template
      v-if="group"
      #tabs
    >
      <GroupNavigation
        :group-id="id"
        :active="active"
      />
    </template>
    <template
      v-if="showRoster && canManageRoster"
      #actions
    >
      <AppButton
        :to="{
          path: '/students/new',
          query: {
            group: id,
            mode: auth.can('education.students.create') ? undefined : 'existing',
          },
        }"
        variant="primary"
        size="s"
      >
        {{ t('education.addStudentToGroup') }}
      </AppButton>
    </template>
    <template
      v-if="showRoster && groupActions.length"
      #menu
    >
      <AppContextMenu
        show-trigger
        :contextual="false"
        :items="groupActions"
        :label="t('education.groupActions')"
        @select="chooseGroupAction"
      />
    </template>

    <RouterView
      v-if="group && !showRoster"
      v-slot="{ Component }"
    >
      <component
        :is="Component"
        v-bind="active === 'journal' ? { groupName: group.name } : {}"
      />
    </RouterView>
    <template v-if="group && showRoster">
      <AppPageSection
        v-if="openLessons"
        ref="lessonsHeading"
        :title="t('education.openScheduledLessons')"
        padding="compact"
      >
        <p class="edu-subtle">{{ t('education.archiveBlocked') }}</p>
        <EducationState
          :loading="scheduled.loading.value"
          :error="scheduled.error.value"
          :empty="!scheduled.data.value?.items.length ? t('education.noLessons') : undefined"
          @retry="scheduled.refresh"
        />
        <ul
          v-if="scheduled.data.value?.items.length"
          class="edu-list edu-list--flush"
        >
          <li
            v-for="lesson in scheduled.data.value.items"
            :key="lesson.id"
            class="edu-list__item"
          >
            <RouterLink
              :to="`/lessons/${lesson.id}`"
              class="edu-list__main"
            >
              {{ lesson.title }}
            </RouterLink>
          </li>
        </ul>
        <AppPagination
          v-if="scheduled.data.value"
          mode="offset"
          :label="t('education.openScheduledLessons')"
          :offset="lessonsOffset"
          :limit="scheduled.data.value.limit"
          :has-more="scheduled.data.value.nextOffset !== null"
          @prev="lessonsOffset = Math.max(0, lessonsOffset - scheduled.data.value.limit)"
          @next="lessonsOffset = scheduled.data.value.nextOffset ?? lessonsOffset"
        />
      </AppPageSection>
      <AppPageSection
        ref="rosterSection"
        :title="t('education.groupStudents')"
        padding="compact"
      >
        <EducationActionError
          v-if="!renameOpen && !archiveOpen && !removeOpen && !transferOpen && !openLessons"
          :error="actionError"
          :uncertain="uncertain"
          @retry="reconcile"
        />
        <p
          v-for="item in membershipNotice"
          :key="item.id"
          class="edu-subtle"
          role="status"
        >
          {{
            t('education.rosterMembership', {
              group: item.group,
              status: t(item.enrolled ? 'education.inGroup' : 'education.notInGroup'),
            })
          }}
        </p>
        <AppDataTable
          :columns="rosterColumns"
          :rows="rosterRows"
          row-key="id"
          :label="t('education.groupStudents')"
          :loading="roster.loading.value && !rosterPage"
          :error="roster.error.value ? issue(roster.error.value) : null"
          :empty="t('education.noGroupStudents')"
          mobile-layout="list"
          @retry="roster.refresh"
        >
          <template #cell-name="{ row }">
            <RouterLink
              :to="`/students/${row.id}`"
              :data-student-id="row.id"
              class="edu-link"
            >
              {{ personLabel(row) }}
            </RouterLink>
          </template>
          <template
            v-if="studentActions.length"
            #actions="{ row }"
          >
            <AppContextMenu
              :items="studentActions"
              :label="t('education.studentRosterActions', { student: personLabel(row) })"
              show-trigger
              :contextual="false"
              @select="chooseStudentAction(row.id, $event)"
            />
          </template>
        </AppDataTable>
        <AppPagination
          v-if="rosterPage"
          mode="offset"
          :offset="offset"
          :limit="50"
          :has-more="rosterPage.nextOffset !== null"
          :label="t('education.groupStudents')"
          @update:offset="offset = $event"
          @prev="offset = Math.max(0, offset - 50)"
          @next="offset = rosterPage.nextOffset ?? offset"
        />
      </AppPageSection>
      <GroupLinksPanel
        :key="id"
        :group-id="id"
        :archived="archived"
        :can-manage="canManage"
      />
      <AppDisclosure :label="t('education.groupAssignments')">
        <GroupCurriculumPanel
          :group-id="id"
          :archived="archived"
        />
        <GroupTeachersPanel
          :group-id="id"
          :archived="archived"
        />
      </AppDisclosure>
    </template>
    <AppDialog
      v-model="renameOpen"
      :title="t('education.renameGroup')"
      :confirm-close="name !== group?.name"
      size="s"
      :persistent="busy"
    >
      <form
        id="education-rename-group"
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
        <EducationActionError
          :error="actionError"
          :uncertain="uncertain"
          @retry="reconcile"
        />
      </form>
      <template #footer="{ requestClose }">
        <AppButton
          variant="secondary"
          :disabled="busy"
          @click="requestClose"
        >
          {{ t('education.cancel') }}
        </AppButton>
        <AppButton
          type="submit"
          form="education-rename-group"
          :loading="busy"
          :disabled="uncertain || !name.trim() || name.trim() === group?.name"
        >
          {{ t('education.save') }}
        </AppButton>
      </template>
    </AppDialog>
    <AppConfirmDialog
      v-model="archiveOpen"
      :title="t('education.archiveGroup')"
      :description="t('education.archiveGroupConfirm')"
      :confirm-label="t('education.archiveGroup')"
      :cancel-label="t('education.cancel')"
      :busy="busy"
      :confirm-disabled="uncertain || !canManageRoster"
      danger
      @confirm="archive"
    >
      <EducationActionError
        :error="actionError"
        :uncertain="uncertain"
        @retry="reconcile"
      />
    </AppConfirmDialog>
    <AppConfirmDialog
      v-model="removeOpen"
      :title="t('education.removeFromGroup')"
      :description="
        selected
          ? t('education.removeStudentConfirm', { student: personLabel(selected) })
          : undefined
      "
      :confirm-label="t('education.removeFromGroup')"
      :cancel-label="t('education.cancel')"
      :busy="busy"
      :confirm-disabled="uncertain || !canManageRoster"
      danger
      @confirm="remove"
    >
      <EducationActionError
        :error="actionError"
        :uncertain="uncertain"
        @retry="reconcile"
      />
    </AppConfirmDialog>
    <AppDialog
      v-model="transferOpen"
      :title="t('education.transferStudent')"
      :description="t('education.transferExplanation')"
      size="s"
      :persistent="busy"
      @update:model-value="
        (value) => {
          if (!value) closeDialogs();
        }
      "
    >
      <form
        v-if="transferOpen"
        class="edu-form"
        @submit.prevent="transfer"
      >
        <p v-if="selected">{{ personLabel(selected) }}</p>
        <EducationGroupPicker
          id="education-transfer-target"
          v-model="targetGroupId"
          :label="t('education.transferTo')"
          :exclude-id="id"
          :same-owner-as="id"
          :disabled="busy || uncertain"
          @update:selection="targetGroup = $event"
        />
        <EducationActionError
          :error="actionError"
          :uncertain="uncertain"
          @retry="reconcile"
        />
      </form>
      <template #footer>
        <div class="edu-form-actions">
          <AppButton
            variant="secondary"
            size="s"
            :disabled="busy"
            @click="closeDialogs"
          >
            {{ t('education.cancel') }}
          </AppButton>
          <AppButton
            size="s"
            :loading="busy"
            :disabled="!targetGroup || uncertain || !canManageRoster"
            @click="transfer"
          >
            {{ t('education.transfer') }}
          </AppButton>
        </div>
      </template>
    </AppDialog>
  </AppEntityPage>
</template>
