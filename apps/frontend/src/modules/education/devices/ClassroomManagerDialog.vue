<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import { AppIcon } from '@/shared/ui/icons';
import EducationState from '../EducationState.vue';
import { useEducationI18n } from '../i18n';
import type { DeviceClassroom } from './api';

defineProps<{
  open: boolean;
  classrooms: DeviceClassroom[];
  loading: boolean;
  listError: unknown;
  error: string;
  busy: boolean;
  offset: number;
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
  prev: [];
  next: [];
}>();
const { t, locale } = useEducationI18n();

const newName = defineModel<string>('newName', { required: true });
const search = defineModel<string>('search', { required: true });
const showArchived = defineModel<boolean>('showArchived', { required: true });
const editingName = defineModel<string>('editingName', { required: true });

function formatDate(iso: string | null): string {
  if (!iso) return '—';
  try {
    return new Date(iso).toLocaleString(locale.value, {
      hour: '2-digit',
      minute: '2-digit',
      day: '2-digit',
      month: '2-digit',
    });
  } catch {
    return iso;
  }
}
</script>

<template>
  <AppDialog
    :model-value="open"
    :title="t('education.manageClassrooms')"
    size="l"
    @update:model-value="emit('close')"
  >
    <div class="edu-dialog-stack">
      <form
        class="edu-inline-form"
        @submit.prevent="emit('create')"
      >
        <AppInput
          id="new-classroom-name"
          v-model="newName"
          :label="t('education.classroomName')"
          maxlength="160"
          required
        />
        <AppButton
          leading-icon="check"
          type="submit"
          :disabled="busy"
          variant="primary"
        >
          {{ t('education.createClassroom') }}
        </AppButton>
      </form>

      <p
        v-if="error"
        class="edu-error"
        role="alert"
      >
        {{ error }}
      </p>

      <AppInput
        id="classroom-search"
        v-model="search"
        :label="t('education.searchClassrooms')"
        maxlength="80"
      />
      <AppCheckbox
        id="classroom-show-archived"
        v-model="showArchived"
        :label="t('education.showArchived')"
      />
      <EducationState
        :loading="loading"
        :error="listError"
        @retry="emit('retry')"
      />
      <ul class="edu-list">
        <li
          v-for="classroom in classrooms"
          :key="classroom.id"
          class="edu-list__item"
        >
          <div
            v-if="editingId === classroom.id"
            class="edu-inline-form"
          >
            <AppInput
              :id="`rename-${classroom.id}`"
              v-model="editingName"
              :label="t('education.classroomName')"
              maxlength="160"
              required
            />
            <AppButton
              leading-icon="check"
              type="button"
              :disabled="busy"
              @click="emit('rename', classroom)"
              variant="primary"
            >
              {{ t('education.save') }}
            </AppButton>
            <AppButton
              type="button"
              @click="emit('cancelEdit')"
              variant="soft"
            >
              {{ t('education.cancel') }}
            </AppButton>
          </div>
          <div
            v-else
            class="edu-list__main"
          >
            <strong>{{ classroom.name }}</strong>
            <span class="edu-subtle">{{ formatDate(classroom.createdAt) }}</span>
          </div>
          <div
            v-if="editingId !== classroom.id"
            class="edu-form-actions"
          >
            <AppButton
              :label="t('education.edit')"
              v-if="!classroom.archivedAt"
              type="button"
              :disabled="busy"
              @click="emit('edit', classroom)"
              variant="soft"
              size="s"
              tooltip
            >
              <AppIcon
                name="pencil"
                :size="18"
              />
            </AppButton>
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
      </ul>
      <div class="edu-form-actions">
        <AppButton
          v-if="offset"
          type="button"
          @click="emit('prev')"
          variant="soft"
        >
          {{ t('education.back') }}
        </AppButton>
        <AppButton
          v-if="nextOffset != null"
          type="button"
          @click="emit('next')"
          variant="soft"
        >
          {{ t('education.loadMore') }}
        </AppButton>
      </div>

      <div class="edu-form-actions">
        <AppButton
          type="button"
          @click="emit('close')"
          variant="soft"
        >
          {{ t('education.back') }}
        </AppButton>
      </div>
    </div>
  </AppDialog>
</template>

<style scoped>
.edu-inline-form {
  display: flex;
  gap: var(--space-8);
  align-items: flex-end;
}

@media (max-width: 600px) {
  .edu-inline-form {
    flex-wrap: wrap;
  }
}

.edu-dialog-stack {
  display: grid;
  gap: var(--space-16);
}
</style>
