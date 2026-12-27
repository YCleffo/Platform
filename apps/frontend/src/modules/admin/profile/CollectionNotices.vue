<script setup lang="ts">
import { ref, watch, onMounted } from 'vue';
import { useI18n } from 'vue-i18n';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { collectionNotices, type CollectionNotice } from '@/shared/api/core/collectionNotices';
import { formatDateTime } from '@/shared/formatting/date';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { useAdminOperation } from '../useAdminOperation';

const { locale } = useI18n();
const operation = useAdminOperation();
const pending = ref<CollectionNotice[]>([]);
const error = ref('');
const busy = ref(false);

async function refresh(notice?: CollectionNotice) {
  if (busy.value) return;
  const request = operation.begin();
  busy.value = true;
  error.value = '';
  try {
    if (notice) await collectionNotices.acknowledge(notice);
    if (!operation.current(request)) return;
    if (notice) pending.value = pending.value.filter((item) => item.id !== notice.id);
    const { items } = await collectionNotices.pending();
    if (operation.current(request)) pending.value = items;
  } catch (caught) {
    if (operation.current(request)) error.value = resolveErrorMessage(caught);
  } finally {
    if (operation.current(request)) busy.value = false;
  }
}

onMounted(() => refresh());
watch(
  coreAdminSessionEpoch,
  () => {
    operation.begin();
    pending.value = [];
    busy.value = false;
    error.value = '';
  },
  { flush: 'sync' },
);
</script>
<template>
  <AppSettingsSection
    v-if="pending.length || error"
    :title="$t('coreProfile.collectionNotices')"
    :error="error"
    retry
    @retry="refresh()"
  >
    <AppCard
      v-for="notice in pending"
      :key="notice.id"
      :heading="$t('coreProfile.noticeVersion', { version: notice.version })"
    >
      <p>{{ formatDateTime(notice.collectedAt, locale) }}</p>
      <p class="app-multiline">{{ notice.text }}</p>
      <template #actions>
        <AppButton
          :disabled="busy"
          @click="refresh(notice)"
        >
          {{ $t('coreProfile.acknowledgeNotice') }}
        </AppButton>
      </template>
    </AppCard>
  </AppSettingsSection>
</template>
