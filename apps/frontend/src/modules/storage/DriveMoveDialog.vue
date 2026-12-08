<script setup lang="ts">
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';

const open = defineModel<boolean>('open', { default: false });
const folder = defineModel<string>({ default: '' });
defineProps<{ busy?: boolean }>();
const emit = defineEmits<{ submit: [] }>();
</script>

<template>
  <AppDialog
    v-model="open"
    :title="$t('drive.moveFile')"
    size="s"
  >
    <form @submit.prevent="emit('submit')">
      <AppInput
        id="drive-move-folder-input"
        v-model="folder"
        :label="$t('drive.folderPath')"
        placeholder="docs/archive"
        autofocus
      />
      <div class="cloud-drive__modal-actions">
        <AppButton
          variant="ghost"
          type="button"
          @click="open = false"
        >
          {{ $t('common.cancel') }}
        </AppButton>
        <AppButton
          leading-icon="check"
          variant="primary"
          type="submit"
          :disabled="busy"
        >
          {{ $t('common.save') }}
        </AppButton>
      </div>
    </form>
  </AppDialog>
</template>

<style scoped>
.cloud-drive__modal-actions {
  display: flex;
  justify-content: flex-end;
  gap: var(--space-8);
  margin-top: var(--space-16);
}
</style>
