<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import type { PrivacyResponse } from '@/shared/api/core/privacy';
import { downloadBlob } from '@/shared/browser/download';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppJsonResponseDialog from '@/shared/ui/overlays/AppJsonResponseDialog.vue';

const props = defineProps<{ title: string; response: PrivacyResponse | null; filename: string }>();
const open = defineModel<boolean>({ required: true });
defineSlots<{ default?: (props: { download: () => void; handedToBrowser: boolean }) => unknown }>();
const { t } = useI18n();
const handedToBrowser = ref(false);
let releaseDownload: (() => void) | undefined;

function clearDownload(): void {
  releaseDownload?.();
  releaseDownload = undefined;
  handedToBrowser.value = false;
}

function download(): void {
  if (!props.response) return;
  releaseDownload?.();
  releaseDownload = downloadBlob(
    new Blob([props.response.raw], { type: 'application/json;charset=utf-8' }),
    props.filename,
  );
  handedToBrowser.value = true;
}

watch([() => props.response, () => props.filename], clearDownload, { flush: 'sync' });
onBeforeUnmount(clearDownload);
</script>

<template>
  <slot
    :download="download"
    :handed-to-browser="handedToBrowser"
  />
  <AppJsonResponseDialog
    v-model="open"
    :title="title"
    :description="t('corePrivacy.receivedHint')"
    :data="response?.document ?? null"
  >
    <template #actions>
      <AppButton
        leading-icon="download"
        :disabled="!response"
        @click="download"
      >
        {{ t('corePrivacy.download') }}
      </AppButton>
      <p
        v-if="handedToBrowser"
        role="status"
      >
        {{ t('corePrivacy.downloadStarted') }}
      </p>
    </template>
  </AppJsonResponseDialog>
</template>
