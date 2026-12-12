<script setup lang="ts">
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { useEducationI18n } from '../i18n';
import type { FileVersion, StorageFile } from './storage';

defineProps<{
  open: boolean;
  file: StorageFile | null;
  versions: FileVersion[];
  loading: boolean;
  error: string;
  busy: boolean;
}>();
const emit = defineEmits<{
  'update:open': [value: boolean];
  restore: [version: number];
}>();
const { t, locale } = useEducationI18n();
</script>

<template>
  <AppDialog
    :model-value="open"
    :title="t('education.fileVersions')"
    :description="file?.path"
    @update:model-value="(value) => emit('update:open', value)"
  >
    <div class="edu-dialog-stack">
      <template v-if="file">
        <p
          v-if="loading"
          class="app-secondary-text"
        >
          {{ t('education.loading') }}
        </p>
        <p
          v-if="error"
          class="app-feedback-error"
          role="alert"
        >
          {{ error }}
        </p>
        <AppItemList>
          <li
            v-for="version in versions"
            :key="version.id"
            class="app-item-list__row"
          >
            <div>
              <strong>{{ t('education.versionNumber', { version: version.version }) }}</strong>
              <p class="app-secondary-text">
                {{ formatFileSize(version.sizeBytes, locale) }} ·
                {{ formatDateTime(version.createdAt, locale) }}
              </p>
            </div>
            <AppButton
              type="button"
              :disabled="loading || busy || version.version === file.version"
              @click="emit('restore', version.version)"
              variant="soft"
            >
              {{
                t(
                  version.version === file.version
                    ? 'education.currentVersion'
                    : 'education.restoreVersion',
                )
              }}
            </AppButton>
          </li>
        </AppItemList>
        <AppButton
          type="button"
          @click="emit('update:open', false)"
          variant="soft"
        >
          {{ t('education.back') }}
        </AppButton>
      </template>
    </div>
  </AppDialog>
</template>

<style scoped>
.edu-dialog-stack {
  display: grid;
  gap: var(--space-16);
}
</style>
