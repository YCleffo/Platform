<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { AppIcon } from '@/shared/ui/icons';
import { computed, ref } from 'vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import type { Material, Page } from './api';
import { educationApi } from './api';
import { useEducationWorkspace } from './workspace';
import { useEducationDownload } from './downloads';
import { useEducationMutation, useEducationError } from './resources';
import { useEducationI18n } from './i18n';
import EducationState from './EducationState.vue';
withDefaults(
  defineProps<{ page: Page<Material>; deletable?: boolean; hidePagination?: boolean }>(),
  {
    deletable: true,
    hidePagination: false,
  },
);
const emit = defineEmits<{ more: [offset: number]; refresh: [] }>();
const workspace = useEducationWorkspace();
const { t, locale } = useEducationI18n();
const { busy, error, download, preview } = useEducationDownload(
  () => workspace.organizationId,
  () => workspace.revision,
);
const issue = useEducationError();
const mutation = useEducationMutation();
const confirmOpen = ref(false);
const pending = ref<Material | null>(null);
const unable = computed(() => mutation.busy.value || mutation.uncertain.value);
function askToDelete(file: Material): void {
  pending.value = file;
  confirmOpen.value = true;
}
async function remove(): Promise<void> {
  const file = pending.value;
  if (!file) return;
  await mutation.run(
    () => educationApi.deleteFile(workspace.organizationId, file.id),
    () => {
      confirmOpen.value = false;
      pending.value = null;
      mutation.error.value = null;
      emit('refresh');
    },
  );
}
function close(): void {
  if (mutation.busy.value) return;
  confirmOpen.value = false;
  pending.value = null;
  mutation.error.value = null;
}
</script>
<template>
  <EducationState
    v-if="!page.items.length"
    :empty="t('education.noMaterials')"
  />
  <p
    v-if="error"
    class="edu-error"
    role="alert"
  >
    {{ issue(error) }}
  </p>
  <p
    v-if="mutation.error.value && !confirmOpen"
    class="edu-error"
    role="alert"
  >
    {{ mutation.uncertain.value ? t('education.uncertain') : issue(mutation.error.value) }}
  </p>
  <ul class="edu-list">
    <li
      v-for="file in page.items"
      :key="file.id"
      class="edu-list__item"
      :data-file-id="file.id"
    >
      <div>
        <strong>{{ file.name }}</strong>
        <p class="edu-subtle">
          {{ new Intl.NumberFormat(locale).format(file.sizeBytes) }} B · {{ file.mime }}
        </p>
      </div>
      <div class="edu-form-actions">
        <AppButton
          :label="t('media.preview')"
          type="button"
          @click="preview(file, page.items)"
          variant="soft"
          tooltip
        >
          <AppIcon
            name="eye"
            :size="18"
          />
        </AppButton>
        <AppButton
          :label="t(busy === file.id ? 'education.loading' : 'education.download')"
          type="button"
          :disabled="!!busy"
          @click="download(file)"
          variant="soft"
          tooltip
        >
          <AppIcon
            :name="busy === file.id ? 'spinner' : 'download'"
            :size="18"
          />
        </AppButton>
        <AppButton
          :label="t('education.delete')"
          v-if="deletable && file.lessonStatus !== 'completed'"
          type="button"
          :disabled="unable"
          @click="askToDelete(file)"
          variant="soft"
          tooltip
        >
          <AppIcon
            name="trash"
            :size="18"
          />
        </AppButton>
      </div>
    </li>
  </ul>
  <AppButton
    v-if="!hidePagination && page.nextOffset !== null"
    type="button"
    @click="$emit('more', page.nextOffset!)"
    variant="soft"
  >
    {{ t('education.loadMore') }}
  </AppButton>
  <AppConfirmDialog
    v-model="confirmOpen"
    :title="t('education.deleteMaterial')"
    :description="t('education.deleteMaterialConfirm')"
    :confirm-label="t('education.delete')"
    :cancel-label="t('education.cancel')"
    :busy="mutation.busy.value"
    danger
    @confirm="remove"
    @update:model-value="
      (value) => {
        if (!value) close();
      }
    "
  >
    <p
      v-if="pending"
      class="edu-message"
    >
      {{ pending.name }}
    </p>
    <p
      v-if="mutation.error.value"
      class="edu-error"
      role="alert"
    >
      {{ mutation.uncertain.value ? t('education.uncertain') : issue(mutation.error.value) }}
    </p>
  </AppConfirmDialog>
</template>
