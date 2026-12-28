<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { resolvePageErrorKind } from '@/shared/errors/humanize';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppProgress from '@/shared/ui/feedback/AppProgress.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppNameDialog from '@/shared/ui/overlays/AppNameDialog.vue';
import { AppIcon } from '@/shared/ui/icons';
import { formatDateTime } from '@/shared/formatting/date';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { computed } from 'vue';
import { useEducationI18n } from '../i18n';
import { formatPercent } from '@/shared/formatting/number';
import { useEducationFeedback } from '../resources';
import type { StorageFile } from './storage';
import StudentDocumentList from './StudentDocumentList.vue';
import StudentDocumentsToolbar from './StudentDocumentsToolbar.vue';
import StudentDocumentVersionsDialog from './StudentDocumentVersionsDialog.vue';
import { useStudentDocuments } from './useStudentDocuments';

const { t, locale } = useEducationI18n();
const { issue, stateError } = useEducationFeedback();
const {
  data,
  loading,
  error,
  uploadBusy,
  uploadPreview,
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
const errorKind = computed(() => resolvePageErrorKind(error.value));
</script>

<template>
  <AppCollectionPage
    :title="t('education.documents')"
    title-class="edu-page-title"
    :show-pagination="false"
    :loading="loading && !data"
    :error="error && !data ? issue(error) : null"
    :error-kind="errorKind"
    @retry="refresh"
  >
    <template #header-actions>
      <AppIconButton
        :label="t('education.refresh')"
        :disabled="loading || uploadBusy"
        @click="refresh"
      >
        <AppIcon
          name="restart"
          size="var(--icon-control)"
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
    <p
      v-if="uploadError"
      class="app-feedback-error"
      role="alert"
    >
      {{ uploadError }}
    </p>
    <div
      v-if="failedUpload"
      class="app-inline-actions"
    >
      <bdi class="app-multiline">{{ failedUpload.path }}</bdi>
      <AppButton
        leading-icon="restart"
        type="button"
        :label="t('education.retryUpload', { file: failedUpload.path })"
        :disabled="uploadBusy || downloadBusy || (failedUpload.review && !data)"
        @click="retryUpload"
        variant="soft"
      >
        {{ t('education.retry') }}
      </AppButton>
    </div>
    <p
      v-if="actionMessage"
      class="edu-success-banner"
      role="status"
    >
      {{ actionMessage }}
    </p>
    <template v-if="data">
      <AppContentState
        v-if="error"
        v-bind="stateError(error)"
        retry
        @retry="refresh"
      />
      <AppPageSection>
        <div class="edu-quota-info">
          <span>
            {{
              t('education.storageUsed', {
                used: formatFileSize(data.space.totalBytes, locale),
                total: formatFileSize(data.space.maxBytes, locale),
              })
            }}
          </span>
          <strong>{{ formatPercent(quotaPercent, locale) }}</strong>
        </div>
        <AppProgress
          :value="quotaPercent"
          :label="t('education.documents')"
          :variant="quotaPercent >= 85 ? 'warning' : 'accent'"
        />
        <p class="app-secondary-text">
          {{ t('education.fileCount', { used: data.space.fileCount, total: data.space.maxFiles }) }}
        </p>
        <p
          v-if="quotaPercent >= 85"
          class="app-feedback-error"
        >
          {{ t('education.quotaWarning') }}
        </p>
      </AppPageSection>
      <StudentDocumentsToolbar
        v-model:folder="folder"
        v-model:upload-folder="uploadFolder"
        :folders="folders"
        :upload-busy="uploadBusy"
        :upload-preview="uploadPreview"
        :downloading="downloadBusy"
        :transfer-progress="transferProgress"
        :download-progress="downloadProgress"
        @select="onFilesSelected"
        @cancel-transfer="abortTransfer"
        @cancel-download="abortDownload"
      />
      <AppContentState
        v-if="loading && !directory"
        loading
        loading-variant="list"
      />
      <StudentDocumentList
        v-if="directory"
        :folder="folder"
        :child-folders="childFolders"
        :visible-files="visibleFiles"
        :offset="directory.offset"
        :limit="directory.limit"
        :next-offset="directory.nextOffset"
        :loading="loading"
        :upload-busy="uploadBusy"
        :downloading-path="downloading"
        @navigate="folder = $event"
        @back="folder = parentFolder"
        @open="openFile"
        @download="download"
        @versions="openVersions"
        @rename="startRename"
        @delete="deleteFile"
        @update:offset="offset = $event"
      />
      <AppPageSection
        v-if="conflicts.length || conflictOffset || data.conflicts.nextOffset !== null"
        :title="t('education.storageConflicts')"
        :heading-level="3"
      >
        <p class="app-notice app-notice--warning">
          {{ t('education.conflictHint') }}
        </p>
        <AppItemList>
          <li
            v-for="conflict in conflicts"
            :key="conflict.id"
            class="app-item-list__row"
          >
            <div>
              <strong>{{ conflict.path }}</strong>
              <p class="app-secondary-text">
                {{ t('education.versionNumber', { version: conflict.serverVersion ?? '—' }) }} ·
                {{ formatDateTime(conflict.createdAt, locale) }}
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
        </AppItemList>
        <AppPagination
          :label="t('education.storageConflicts')"
          :offset="data.conflicts.offset"
          :limit="data.conflicts.limit"
          :next-offset="data.conflicts.nextOffset"
          :loading="loading"
          @update:offset="conflictOffset = $event"
        />
      </AppPageSection>
    </template>
    <template #overlays>
      <AppNameDialog
        v-model="newPath"
        :open="renameOpen"
        :title="t('education.renameFile')"
        :label="t('education.newFilePath')"
        :maxlength="500"
        :busy="uploadBusy"
        @update:open="setRenameOpen"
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
    </template>
  </AppCollectionPage>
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
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-control-m);
  padding: var(--space-8) var(--space-16);
  overflow-wrap: anywhere;
}
</style>
