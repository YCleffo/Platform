<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import { useEducationFeedback } from '../resources';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { useEducationI18n } from '../i18n';
import type { DeviceClassroom } from './api';
const { stateError } = useEducationFeedback();

defineProps<{
  open: boolean;
  classrooms: DeviceClassroom[];
  loading: boolean;
  listError: unknown;
  error: string;
  busy: boolean;
  offset: number;
  limit?: number;
  nextOffset: number | null;
  editingId: string | null;
}>();
const emit = defineEmits<{
  close: [];
  create: [];
  rename: [classroom: DeviceClassroom];
  edit: [classroom: DeviceClassroom];
  cancelEdit: [];
  restore: [classroom: DeviceClassroom];
  archive: [classroom: DeviceClassroom];
  retry: [];
  'update:offset': [offset: number];
}>();
const { t, locale } = useEducationI18n();

const newName = defineModel<string>('newName', { required: true });
const search = defineModel<string>('search', { required: true });
const showArchived = defineModel<boolean>('showArchived', { required: true });
const editingName = defineModel<string>('editingName', { required: true });
</script>

<template>
  <AppDialog
    :model-value="open"
    :title="t('education.manageClassrooms')"
    size="l"
    @update:model-value="emit('close')"
  >
    <div class="edu-dialog-stack">
      <AppFormPage
        width="full"
        :submitting="busy"
        :submit-disabled="busy || !newName.trim()"
        :submit-label="t('education.createClassroom')"
        :show-cancel="false"
        @submit="emit('create')"
      >
        <AppInput
          id="new-classroom-name"
          v-model="newName"
          :label="t('education.classroomName')"
          maxlength="160"
          required
          :disabled="busy"
        />
      </AppFormPage>

      <AppErrorState
        v-if="error"
        :message="error"
        inline
      />

      <AppSearchField
        id="classroom-search"
        v-model="search"
        :label="t('education.searchClassrooms')"
        show-label
        maxlength="80"
      />
      <AppCheckbox
        id="classroom-show-archived"
        v-model="showArchived"
        :label="t('education.showArchived')"
      />
      <AppContentState
        :loading="loading"
        v-bind="stateError(listError)"
        :empty="!classrooms.length && !offset ? t('education.noClassrooms') : undefined"
        :search-empty="
          !classrooms.length && search.trim() ? t('education.noSearchResults') : undefined
        "
        :allow-global-search="false"
        compact
        retry
        @clear-search="search = ''"
        @retry="emit('retry')"
      />
      <AppItemList v-if="classrooms.length && !listError && !loading">
        <li
          v-for="classroom in classrooms"
          :key="classroom.id"
          class="app-item-list__row"
        >
          <AppFormPage
            v-if="editingId === classroom.id"
            class="edu-classroom-name-editor"
            width="full"
            :submitting="busy"
            :submit-disabled="!editingName.trim()"
            :submit-label="t('education.save')"
            :cancel-label="t('education.cancel')"
            @submit="emit('rename', classroom)"
            @cancel="emit('cancelEdit')"
          >
            <AppInput
              :id="`rename-${classroom.id}`"
              v-model="editingName"
              :label="t('education.classroomName')"
              maxlength="160"
              required
              :disabled="busy"
            />
          </AppFormPage>
          <div
            v-else
            class="app-item-list__main"
          >
            <strong>{{ classroom.name }}</strong>
            <span class="app-secondary-text">
              {{ formatDateTime(classroom.createdAt, locale) }}
            </span>
          </div>
          <div
            v-if="editingId !== classroom.id"
            class="app-inline-actions"
          >
            <AppIconButton
              v-if="!classroom.archivedAt"
              icon="pencil"
              :label="t('education.edit')"
              :disabled="busy"
              @click="emit('edit', classroom)"
              variant="soft"
              size="s"
            />
            <AppButton
              type="button"
              :disabled="busy"
              @click="
                classroom.archivedAt ? emit('restore', classroom) : emit('archive', classroom)
              "
              variant="soft"
              size="s"
            >
              {{ t(classroom.archivedAt ? 'education.restoreClassroom' : 'education.archive') }}
            </AppButton>
          </div>
        </li>
      </AppItemList>
      <AppPagination
        :label="t('education.manageClassrooms')"
        :offset="offset"
        :limit="limit"
        :next-offset="nextOffset"
        :loading="loading || busy"
        @update:offset="emit('update:offset', $event)"
      />
    </div>
    <template #footer="{ requestClose }">
      <AppButton
        type="button"
        variant="secondary"
        @click="requestClose"
      >
        {{ t('education.back') }}
      </AppButton>
    </template>
  </AppDialog>
</template>

<style scoped>
.edu-classroom-name-editor {
  flex: 1 1 100%;
  min-inline-size: 0;
}

.edu-dialog-stack {
  display: grid;
  gap: var(--space-16);
}
</style>
