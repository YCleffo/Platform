<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import { AppIcon } from '@/shared/ui/icons';
import { computed } from 'vue';
import EducationState from '../EducationState.vue';
import { useEducationI18n } from '../i18n';
import type { StorageFile } from './storage';
import StudentDocumentList from './StudentDocumentList.vue';
import StudentDocumentRenameDialog from './StudentDocumentRenameDialog.vue';
import StudentDocumentsToolbar from './StudentDocumentsToolbar.vue';
import StudentDocumentVersionsDialog from './StudentDocumentVersionsDialog.vue';
import { useStudentDocuments } from './useStudentDocuments';

const { t } = useEducationI18n();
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
  matchingFiles,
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
</script>

<template>
  <section class="edu-documents-view">
    <header class="edu-page-title">
      <h2>{{ t('education.documents') }}</h2>
      <AppButton
        :label="t('education.refresh')"
        type="button"
        :disabled="loading || uploadBusy"
        @click="refresh"
        variant="soft"
        tooltip
      >
        <AppIcon
          name="restart"
          :size="18"
        />
      </AppButton>
    </header>
    <EducationState
      :loading="loading"
      :error="error"
      @retry="refresh"
    />
    <p
      v-if="uploadError"
      class="edu-error"
      role="alert"
    >
      {{ uploadError }}
    </p>
    <AppButton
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
      <AppCard class="edu-quota-card">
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
        <progress
          :value="data.space.totalBytes"
          :max="Math.max(1, data.space.maxBytes)"
          :aria-label="t('education.documents')"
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
      </AppCard>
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
      <StudentDocumentList
        :folder="folder"
        :parent-folder="parentFolder"
        :child-folders="childFolders"
        :visible-files="visibleFiles"
        :matching-file-count="matchingFiles.length"
        :offset="offset"
        :upload-busy="uploadBusy"
        :downloading-path="downloading"
        @navigate="folder = $event"
        @back="folder = parentFolder"
        @open="openFile"
        @download="download"
        @versions="openVersions"
        @rename="startRename"
        @delete="deleteFile"
        @previous="offset = Math.max(0, offset - 50)"
        @next="offset += 50"
      />
      <AppCard
        v-if="conflicts.length || conflictOffset || data.conflicts.nextOffset !== null"
        as="section"
      >
        <h3>{{ t('education.storageConflicts') }}</h3>
        <p class="edu-subtle">{{ t('education.conflictHint') }}</p>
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
        <div class="edu-form-actions">
          <AppButton
            v-if="conflictOffset"
            type="button"
            @click="conflictOffset = Math.max(0, conflictOffset - 50)"
            variant="soft"
          >
            {{ t('education.back') }}
          </AppButton>
          <AppButton
            v-if="data.conflicts.nextOffset !== null"
            type="button"
            @click="conflictOffset = data.conflicts.nextOffset ?? 0"
            variant="soft"
          >
            {{ t('education.loadMore') }}
          </AppButton>
        </div>
      </AppCard>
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
  </section>
</template>

<style scoped>
.edu-documents-view {
  display: flex;
  flex-direction: column;
  gap: var(--space-20);
  min-width: 0;
}
.edu-quota-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
  padding: var(--space-12);
  min-width: 0;
}
.edu-quota-info {
  display: flex;
  justify-content: space-between;
  align-items: end;
  flex-wrap: wrap;
  gap: var(--space-12);
}
progress {
  width: 100%;
  accent-color: var(--accent);
}
.edu-success-banner {
  color: var(--text-1);
  border: 1px solid var(--border);
  border-radius: 6px;
  padding: var(--space-8) var(--space-16);
  overflow-wrap: anywhere;
}
</style>
