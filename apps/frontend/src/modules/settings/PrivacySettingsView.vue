<script setup lang="ts">
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { commercialPrivacy } from '@/core/api';
import { getSessionEpoch, sessionEpoch } from '@/core/auth/session';
import { SupersededOperationError } from '@/shared/api/errors';
import { useAsyncAction } from '@/shared/composables/useAsyncAction';
import { useToast } from '@/shared/composables/useToast';
import { downloadBlob } from '@/shared/browser/download';
import type { PersonalDataExport } from '@/shared/types';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppMetadataList from '@/shared/ui/surfaces/AppMetadataList.vue';
import type { AppMetadataItem } from '@/shared/ui/surfaces/AppMetadataList.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppSettingsRow from '@/shared/ui/settings/AppSettingsRow.vue';

const { t } = useI18n();
const toast = useToast();
const exported = ref<PersonalDataExport | null>(null);
let disposed = false;
let releaseDownload: (() => void) | undefined;
function clearExport(): void {
  exported.value = null;
  releaseDownload?.();
  releaseDownload = undefined;
}
watch(sessionEpoch, clearExport, { flush: 'sync' });
onBeforeUnmount(() => {
  disposed = true;
  clearExport();
});
const summaryItems = computed<AppMetadataItem[]>(() => {
  if (exported.value === null) {
    return [];
  }
  return Object.entries(exported.value.data).map(([key, value]) => ({
    key,
    label: key,
    value: t('privacy.items', {
      count: Array.isArray(value)
        ? value.length
        : value !== null && typeof value === 'object'
          ? Object.keys(value).length
          : 1,
    }),
  }));
});

function download(result: PersonalDataExport): void {
  const blob = new Blob([JSON.stringify(result, null, 2)], { type: 'application/json' });
  releaseDownload?.();
  releaseDownload = downloadBlob(
    blob,
    `platform-personal-data-${new Date().toISOString().slice(0, 10)}.json`,
  );
}

const { submitting, message, run } = useAsyncAction(async () => {
  const epoch = getSessionEpoch();
  const result = await commercialPrivacy.exportMyData();
  if (disposed || epoch !== getSessionEpoch()) throw new SupersededOperationError();
  exported.value = result;
  download(result);
  toast.show(t('privacy.downloaded'), 'success');
});
</script>

<template>
  <div class="privacy">
    <AppSettingsSection :title="$t('privacy.exportTitle')">
      <AppSettingsRow
        :label="$t('privacy.download')"
        :description="$t('privacy.exportDescription')"
      >
        <AppButton
          leading-icon="download"
          :loading="submitting"
          @click="run"
        >
          {{ $t('privacy.download') }}
        </AppButton>
      </AppSettingsRow>
      <p
        v-if="message"
        class="privacy__error"
        role="alert"
      >
        {{ message }}
      </p>
    </AppSettingsSection>

    <AppSettingsSection
      v-if="exported"
      :title="$t('privacy.exportedTitle')"
    >
      <template #actions>
        <AppBadge>{{ $t('privacy.exportedMeta', { version: exported.schema_version }) }}</AppBadge>
      </template>
      <AppMetadataList :items="summaryItems" />
    </AppSettingsSection>
  </div>
</template>

<style scoped>
.privacy {
  display: grid;
  gap: var(--space-16);
  min-width: 0;
}

.privacy__error {
  margin: 0;
  color: var(--danger-text);
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
}
</style>
