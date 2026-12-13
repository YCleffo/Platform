<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { Trash2 } from '@/shared/ui/icons';
import FileAttachment from '@/shared/ui/media/FileAttachment.vue';
import { computed, ref } from 'vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import type { Material, Page } from './educationTypes';
import { educationApi } from './api';
import { useEducationWorkspace } from './workspace';
import { educationMaterialFile } from './downloads';
import { useEducationMutation, useEducationFeedback } from './resources';
import { useEducationI18n } from './i18n';
const props = withDefaults(
  defineProps<{ page: Page<Material>; deletable?: boolean; hidePagination?: boolean }>(),
  {
    deletable: true,
    hidePagination: false,
  },
);
const emit = defineEmits<{ more: [offset: number]; refresh: [] }>();
const workspace = useEducationWorkspace();
const { t } = useEducationI18n();
const entries = computed(() =>
  props.page.items.map((material) => ({
    material,
    file: educationMaterialFile(workspace.organizationId, material),
  })),
);
const collection = computed(() => entries.value.map((entry) => entry.file));
const { issue } = useEducationFeedback();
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
  <AppContentState
    v-if="!page.items.length"
    :empty="t('education.noMaterials')"
  />
  <p
    v-if="mutation.error.value && !confirmOpen"
    class="app-feedback-error"
    role="alert"
  >
    {{ mutation.uncertain.value ? t('education.uncertain') : issue(mutation.error.value) }}
  </p>
  <AppItemList>
    <li
      v-for="{ material, file } in entries"
      :key="`${workspace.revision}:${file.id}`"
      :data-file-id="material.id"
    >
      <FileAttachment
        :file="file"
        :collection="collection"
        full-width
      >
        <template
          v-if="deletable && material.lessonStatus !== 'completed'"
          #actions
        >
          <AppIconButton
            size="s"
            :label="t('education.delete')"
            :disabled="unable"
            @click="askToDelete(material)"
          >
            <Trash2 size="var(--icon-s)" />
          </AppIconButton>
        </template>
      </FileAttachment>
    </li>
  </AppItemList>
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
      class="app-multiline"
    >
      {{ pending.name }}
    </p>
    <p
      v-if="mutation.error.value"
      class="app-feedback-error"
      role="alert"
    >
      {{ mutation.uncertain.value ? t('education.uncertain') : issue(mutation.error.value) }}
    </p>
  </AppConfirmDialog>
</template>
