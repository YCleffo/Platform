<script setup lang="ts">
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
import { computed, nextTick, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { SupersededOperationError } from '@/shared/api/errors';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import type { MenuItem } from '@/shared/ui/menus/types';
import { Archive, Trash2 } from '@/shared/ui/icons';
import { educationApi, type Student } from './api';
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
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
const route = useRoute();
const workspace = useEducationWorkspace();
const auth = useAdminAuthStore();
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
const canManageRoster = computed(
  () => data.value?.group.id === id.value && !archived.value && auth.can('education.people.manage'),
);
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
          id: 'archive',
          label: t('education.archive'),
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
  const reason =
    transientReason.value ??
    (!transferTargets.value.length ? t('education.noTransferTargets') : undefined);
  return [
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
  const duplicates = data.value?.roster.items.some(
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
    const row = [...(section?.querySelectorAll<HTMLElement>('[data-student-id]') ?? [])].find(
      (item) => item.dataset.studentId === id,
    );
    const target =
      row?.querySelector<HTMLElement>('button[aria-haspopup="menu"]') ??
      row?.querySelector<HTMLElement>('a[href]');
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
  ([, workspaceRevision], [, previousWorkspaceRevision]) => {
    groupRevision++;
    offset.value = 0;
    archiveOpen.value = false;
    removeOpen.value = false;
    transferOpen.value = false;
    selected.value = null;
    targetGroupId.value = '';
    actionError.value = null;
    uncertain.value = false;
    if (workspaceRevision !== previousWorkspaceRevision) busy.value = false;
    lastNeighbors = [];
  },
  { flush: 'sync' },
);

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
  if (!canManageRoster.value) return;
  const requestedName = name.value;
  await runGroupAction(
    (orgId, groupId) => educationApi.updateGroup(orgId, groupId, requestedName),
    async () => {
      await refresh();
      await workspace.refreshHeader();
    },
  );
}
async function archive(): Promise<void> {
  if (!archiveOpen.value || !canManageRoster.value) return;
  await runGroupAction(
    (orgId, groupId) => educationApi.archiveGroup(orgId, groupId),
    async () => {
      archiveOpen.value = false;
      await refresh();
    },
  );
}
function chooseStudentAction(studentId: string, item: MenuItem): void {
  const currentAction = studentActions.value.find((action) => action.id === item.id);
  const student = data.value?.roster.items.find((item) => item.id === studentId);
  if (!student || !currentAction || currentAction.disabled || busy.value || uncertain.value) return;
  selected.value = student;
  lastNeighbors = rosterNeighbors(student.id);
  actionError.value = null;
  if (currentAction.id === 'remove') removeOpen.value = true;
  else if (currentAction.id === 'transfer') {
    targetGroupId.value = transferTargets.value[0]?.id ?? '';
    transferOpen.value = true;
  }
}
async function finishStudentChange(): Promise<void> {
  const neighbors = lastNeighbors;
  const revision = groupRevision;
  removeOpen.value = false;
  transferOpen.value = false;
  selected.value = null;
  await refresh();
  if (revision === groupRevision) await focusRoster(neighbors);
}
async function remove(): Promise<void> {
  const student = selected.value;
  if (!student || !removeOpen.value || !canManageRoster.value) return;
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
    !transferTargets.value.some((group) => group.id === targetGroupId.value)
  )
    return;
  const target = targetGroupId.value;
  await runGroupAction(
    (orgId, groupId) => educationApi.transferStudent(orgId, groupId, student.id, target),
    finishStudentChange,
  );
}
function chooseGroupAction(item: MenuItem): void {
  if (item.id !== 'archive' || !canManageRoster.value || busy.value || uncertain.value) return;
  actionError.value = null;
  archiveOpen.value = true;
}
function closeDialogs(): void {
  if (busy.value) return;
  removeOpen.value = false;
  transferOpen.value = false;
  selected.value = null;
  actionError.value = null;
}
async function reconcile(): Promise<void> {
  const revision = groupRevision;
  const wasOpen = removeOpen.value || transferOpen.value;
  const student = selected.value;
  await refresh();
  if (!error.value && revision === groupRevision) {
    uncertain.value = false;
    actionError.value = null;
    if (wasOpen && student && !data.value?.roster.items.some((row) => row.id === student.id)) {
      removeOpen.value = false;
      transferOpen.value = false;
      selected.value = null;
      await focusRoster(lastNeighbors);
    }
  }
}
</script>
<template>
  <AppEntityPage
    width="wide"
    class="edu-page-title"
    :title="data?.group.name ?? t('education.group')"
    :back-to="'/people?tab=groups'"
    :loading="loading"
    :error="error ? issue(error) : null"
    :error-kind="educationPageErrorKind(error)"
    @retry="refresh"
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
      #tabs
    >
      <GroupNavigation
        :group-id="id"
        active="roster"
      />
    </template>
    <template
      v-if="canManageRoster"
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
      v-if="groupActions.length"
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

    <template v-if="data">
      <p
        v-if="archived"
        class="edu-notice edu-notice--warning"
      >
        {{ t('education.groupArchived') }}
      </p>
      <AppPageSection
        v-if="canManageRoster"
        :title="t('education.renameGroup')"
        padding="compact"
      >
        <form
          class="edu-form"
          @submit.prevent="saveName"
        >
          <AppInput
            id="education-group-name"
            :hint="t('education.groupNameHint')"
            v-model="name"
            :label="t('education.groupName')"
            size="s"
            :maxlength="160"
            required
            :disabled="busy || uncertain"
          />
          <div class="edu-form-actions">
            <AppButton
              leading-icon="check"
              type="submit"
              :disabled="busy || uncertain"
              variant="secondary"
              size="s"
              touch-target="compact"
            >
              {{ t('education.save') }}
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
        ref="rosterSection"
        :title="t('education.groupStudents')"
        padding="compact"
      >
        <template #actions>
          <AppBadge>
            {{ t('education.resultsCount', { count: data.roster.items.length }) }}
          </AppBadge>
        </template>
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
        <ul
          v-else
          class="edu-list edu-list--flush"
        >
          <AppContextMenu
            v-for="student in data.roster.items"
            :key="student.id"
            as="li"
            class="edu-list__item"
            :data-student-id="student.id"
            :items="studentActions"
            :label="t('education.studentRosterActions', { student: personLabel(student) })"
            show-trigger
            @select="chooseStudentAction(student.id, $event)"
          >
            <RouterLink
              :to="`/students/${student.id}`"
              class="edu-list__main"
            >
              <strong>{{ personLabel(student) }}</strong>
            </RouterLink>
          </AppContextMenu>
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
          size="s"
          :options="transferTargets.map((group) => ({ value: group.id, label: group.name }))"
          :disabled="busy || uncertain"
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
            :disabled="!transferTargets.length || !targetGroupId || uncertain || !canManageRoster"
            @click="transfer"
          >
            {{ t('education.transfer') }}
          </AppButton>
        </div>
      </template>
    </AppDialog>
  </AppEntityPage>
</template>
