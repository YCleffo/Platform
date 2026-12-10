<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppProgress from '@/shared/ui/feedback/AppProgress.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import { AppIcon } from '@/shared/ui/icons';
import { computed } from 'vue';
import EducationState from '../EducationState.vue';
import { useEducationI18n } from '../i18n';
import { educationPageErrorKind, useEducationError } from '../resources';
import type { StorageFile } from './storage';
import StudentDocumentList from './StudentDocumentList.vue';
import StudentDocumentRenameDialog from './StudentDocumentRenameDialog.vue';
import StudentDocumentsToolbar from './StudentDocumentsToolbar.vue';
import StudentDocumentVersionsDialog from './StudentDocumentVersionsDialog.vue';
import { useStudentDocuments } from './useStudentDocuments';

const { t } = useEducationI18n();
const issue = useEducationError();
const {
  data,
  loading,
  error,
  uploadBusy,
  uploadError,
  actionMessage,
  transferProgress,
  failedUpload,
  downloading,
  downloadProgress,
  folder,
  uploadFolder,
  offset,
  conflictOffset,
  versionFile,
  fileVersions,
  versionLoading,
  versionError,
  renameTarget,
  newPath,
  confirmation,
  quotaPercent,
  folders,
  childFolders,
  directory,
  visibleFiles,
  conflicts,
  parentFolder,
  refresh,
  openVersions,
  setRenameOpen,
  setVersionsOpen,
  restoreVersion,
  deleteFile,
  renameFile,
  resolveConflict,
  onFilesSelected,
  retryUpload,
  openFile,
  download,
  abortTransfer,
  abortDownload,
  confirm,
  cancelConfirmation,
  formatSize,
  formatWhen,
} = useStudentDocuments();

function startRename(file: StorageFile): void {
  renameTarget.value = file;
  newPath.value = file.path;
}
function restoreSelectedVersion(version: number): void {
  if (versionFile.value) restoreVersion(versionFile.value, version);
}
const downloadBusy = computed(() => downloading.value !== null);
const renameOpen = computed(() => Boolean(renameTarget.value));
const versionsOpen = computed(() => Boolean(versionFile.value));
const errorKind = computed(() => educationPageErrorKind(error.value));
function previousDirectoryPage(): void {
  if (directory.value) offset.value = Math.max(0, directory.value.offset - directory.value.limit);
}
function nextDirectoryPage(): void {
  const next = directory.value?.nextOffset;
  if (next != null) offset.value = next;
}
</script>

<template>
  <AppPage
    :loading="loading && !data"
    :error="error && !data ? issue(error) : null"
    :error-kind="errorKind"
    @retry="refresh"
  >
    <template #header="{ blocked }">
      <AppPageHeader
        class="edu-page-title"
        :title="t('education.documents')"
        :heading-level="2"
      >
        <template
          v-if="!blocked"
          #actions
        >
          <AppIconButton
            :label="t('education.refresh')"
            :disabled="loading || uploadBusy"
            @click="refresh"
          >
            <AppIcon
              name="restart"
              :size="18"
            />
          </AppIconButton>
          <AppButton
            :to="{ name: 'trash' }"
            variant="soft"
            size="s"
          >
            {{ $t('workspace.trashTitle') }}
          </AppButton>
        </template>
      </AppPageHeader>
    </template>
    <p
      v-if="uploadError"
      class="edu-error"
      role="alert"
    >
      {{ uploadError }}
    </p>
    <AppButton
      leading-icon="restart"
      v-if="failedUpload"
      type="button"
      :disabled="uploadBusy || downloadBusy || (failedUpload.review && !data)"
      @click="retryUpload"
      variant="soft"
    >
      {{ t('education.retryUpload', { file: failedUpload.path }) }}
    </AppButton>
    <p
      v-if="actionMessage"
      class="edu-success-banner"
      role="status"
    >
      {{ actionMessage }}
    </p>
    <template v-if="data">
      <EducationState
        v-if="error"
        :error="error"
        :on-retry="refresh"
      />
      <AppPageSection>
        <div class="edu-quota-info">
          <span>
            {{
              t('education.storageUsed', {
                used: formatSize(data.space.totalBytes),
                total: formatSize(data.space.maxBytes),
              })
            }}
          </span>
          <strong>{{ quotaPercent }}%</strong>
        </div>
        <AppProgress
          :value="quotaPercent"
          :label="t('education.documents')"
          :variant="quotaPercent >= 85 ? 'warning' : 'accent'"
        />
        <p class="edu-subtle">
          {{ t('education.fileCount', { used: data.space.fileCount, total: data.space.maxFiles }) }}
        </p>
        <p
          v-if="quotaPercent >= 85"
          class="edu-error"
        >
          {{ t('education.quotaWarning') }}
        </p>
      </AppPageSection>
      <StudentDocumentsToolbar
        v-model:folder="folder"
        v-model:upload-folder="uploadFolder"
        :folders="folders"
        :upload-busy="uploadBusy"
        :downloading="downloadBusy"
        :transfer-progress="transferProgress"
        :download-progress="downloadProgress"
        @select="onFilesSelected"
        @cancel-transfer="abortTransfer"
        @cancel-download="abortDownload"
      />
      <EducationState
        v-if="loading && !directory"
        loading
        variant="list"
      />
      <StudentDocumentList
        v-if="directory"
        :folder="folder"
        :child-folders="childFolders"
        :visible-files="visibleFiles"
        :offset="directory.offset"
        :limit="directory.limit"
        :has-more="directory.nextOffset !== null"
        :upload-busy="uploadBusy"
        :downloading-path="downloading"
        @navigate="folder = $event"
        @back="folder = parentFolder"
        @open="openFile"
        @download="download"
        @versions="openVersions"
        @rename="startRename"
        @delete="deleteFile"
        @previous="previousDirectoryPage"
        @next="nextDirectoryPage"
      />
      <AppPageSection
        v-if="conflicts.length || conflictOffset || data.conflicts.nextOffset !== null"
        :title="t('education.storageConflicts')"
        :heading-level="3"
      >
        <p class="edu-notice edu-notice--warning">
          {{ t('education.conflictHint') }}
        </p>
        <ul class="edu-list">
          <li
            v-for="conflict in conflicts"
            :key="conflict.id"
            class="edu-list__item"
          >
            <div>
              <strong>{{ conflict.path }}</strong>
              <p class="edu-subtle">
                {{ t('education.versionNumber', { version: conflict.serverVersion ?? '—' }) }} ·
                {{ formatWhen(conflict.createdAt) }}
              </p>
            </div>
            <AppButton
              type="button"
              :disabled="uploadBusy"
              @click="resolveConflict(conflict)"
              variant="soft"
            >
              {{ t('education.keepServer') }}
            </AppButton>
          </li>
        </ul>
        <AppPagination
          :label="t('education.storageConflicts')"
          :offset="conflictOffset"
          :limit="50"
          :has-more="data.conflicts.nextOffset !== null"
          @prev="conflictOffset = Math.max(0, conflictOffset - 50)"
          @next="conflictOffset = data.conflicts.nextOffset ?? 0"
        />
      </AppPageSection>
    </template>
    <StudentDocumentRenameDialog
      :open="renameOpen"
      :path="newPath"
      :busy="uploadBusy"
      @update:open="setRenameOpen"
      @update:path="newPath = $event"
      @submit="renameFile"
    />
    <StudentDocumentVersionsDialog
      :open="versionsOpen"
      :file="versionFile"
      :versions="fileVersions"
      :loading="versionLoading"
      :error="versionError"
      :busy="uploadBusy"
      @update:open="setVersionsOpen"
      @restore="restoreSelectedVersion"
    />
    <AppConfirmDialog
      :model-value="Boolean(confirmation)"
      :title="confirmation?.title ?? ''"
      :description="confirmation?.description"
      :confirm-label="confirmation?.confirmLabel ?? ''"
      :cancel-label="t('education.cancel')"
      :busy="uploadBusy"
      :danger="confirmation?.danger ?? false"
      @confirm="confirm"
      @update:model-value="
        (value) => {
          if (!value) cancelConfirmation();
        }
      "
    />
  </AppPage>
</template>

<style scoped>
.edu-quota-info {
  display: flex;
  justify-content: space-between;
  align-items: end;
  flex-wrap: wrap;
  gap: var(--space-12);
}
.edu-success-banner {
  color: var(--text-1);
  border: 1px solid var(--border);
  border-radius: var(--radius-control-m);
  padding: var(--space-8) var(--space-16);
  overflow-wrap: anywhere;
}
</style>
