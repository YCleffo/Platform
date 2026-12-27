<script setup lang="ts">
import { ref, watch, onBeforeUnmount } from 'vue';
import { useI18n } from 'vue-i18n';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { collectionNotices, type CollectionNotice } from '@/shared/api/core/collectionNotices';
import { formatDateTime } from '@/shared/formatting/date';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { useAdminOperation } from '../useAdminOperation';

const props = defineProps<{ offlineSubject?: string }>();
const { locale } = useI18n();
const operation = useAdminOperation();
const pending = ref<CollectionNotice[]>([]);
const error = ref('');
const busy = ref(false);

const references = ref<Record<string, string>>({});
const delivered = ref(false);
let controller: AbortController | undefined;
function validProof(id: string) {
  const proof = references.value[id] ?? '';
  return (
    /^(?:vault|document|case|paper|email|signed):\/\/\S+$/u.test(proof) &&
    new TextEncoder().encode(proof).length <= 454
  );
}

async function refresh(notice?: CollectionNotice) {
  const subject = props.offlineSubject;
  if (busy.value || subject === '' || (subject && notice && !validProof(notice.id))) return;
  controller?.abort();
  controller = new AbortController();
  const { signal } = controller;
  delivered.value = false;
  const request = operation.begin();
  busy.value = true;
  error.value = '';
  try {
    if (notice) {
      if (subject)
        await collectionNotices.issue(subject, notice, references.value[notice.id] ?? '', signal);
      else await collectionNotices.acknowledge(notice);
      if (!operation.current(request)) return;
      delivered.value = !!subject;
      delete references.value[notice.id];
      pending.value = pending.value.filter((item) => item.id !== notice.id);
    }
    const { items } = subject
      ? await collectionNotices.pendingOffline(subject, signal)
      : await collectionNotices.pending();
    if (operation.current(request)) pending.value = items;
  } catch (caught) {
    if (operation.current(request)) error.value = resolveErrorMessage(caught);
  } finally {
    if (operation.current(request)) busy.value = false;
  }
}

function reset() {
  controller?.abort();
  operation.begin();
  pending.value = [];
  references.value = {};
  delivered.value = false;
  busy.value = false;
  error.value = '';
}
watch(
  () => props.offlineSubject,
  () => {
    reset();
    void refresh();
  },
  { immediate: true, flush: 'sync' },
);
watch(coreAdminSessionEpoch, reset, { flush: 'sync' });
onBeforeUnmount(() => controller?.abort());
</script>
<template>
  <AppSettingsSection
    v-if="pending.length || error || delivered || (offlineSubject && busy)"
    :title="$t('coreProfile.collectionNotices')"
    :loading="busy && !pending.length && !delivered"
    :error="pending.length ? null : error"
    retry
    @retry="refresh()"
  >
    <template #feedback>
      <AppErrorState
        v-if="error && pending.length"
        :message="error"
        inline
        retry
        @retry="refresh()"
      />
      <p
        v-if="delivered"
        role="status"
      >
        {{ $t('coreProfile.noticeDeliveryRecorded') }}
      </p>
    </template>
    <AppCard
      v-for="notice in pending"
      :key="notice.id"
      :heading="$t('coreProfile.noticeVersion', { version: notice.version })"
    >
      <p>{{ formatDateTime(notice.collectedAt, locale) }}</p>
      <p class="app-multiline">{{ notice.text }}</p>
      <AppInput
        v-if="offlineSubject"
        :id="'notice-proof-' + notice.id"
        v-model="references[notice.id]"
        :label="$t('coreProfile.noticeEvidence')"
        :hint="$t('privacyOperator.evidenceHint')"
        :disabled="busy"
        maxlength="454"
        autocomplete="off"
        required
        @keydown.enter.prevent="refresh(notice)"
      />
      <template #actions>
        <AppButton
          v-if="offlineSubject"
          :disabled="busy || !validProof(notice.id)"
          @click="refresh(notice)"
        >
          {{ $t('coreProfile.recordNoticeDelivery') }}
        </AppButton>
        <AppButton
          v-else
          :disabled="busy"
          @click="refresh(notice)"
        >
          {{ $t('coreProfile.acknowledgeNotice') }}
        </AppButton>
      </template>
    </AppCard>
  </AppSettingsSection>
</template>
