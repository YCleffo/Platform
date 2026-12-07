<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import { useEducationI18n } from '../i18n';
import type { FileVersion, StorageFile } from './storage';
import { formatBytes, formatDate } from './studentDocumentsFormat';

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
          class="edu-subtle"
        >
          {{ t('education.loading') }}
        </p>
        <p
          v-if="error"
          class="edu-error"
          role="alert"
        >
          {{ error }}
        </p>
        <ul class="edu-list">
          <li
            v-for="version in versions"
            :key="version.id"
            class="edu-list__item"
          >
            <div>
              <strong>{{ t('education.versionNumber', { version: version.version }) }}</strong>
              <p class="edu-subtle">
                {{ formatBytes(version.sizeBytes) }} · {{ formatDate(version.createdAt, locale) }}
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
        </ul>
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
