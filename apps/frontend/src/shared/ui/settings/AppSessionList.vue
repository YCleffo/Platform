<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { formatDateTime } from '@/shared/formatting/date';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppMetadataList, { type AppMetadataItem } from '@/shared/ui/surfaces/AppMetadataList.vue';
import AppSettingsRow from './AppSettingsRow.vue';

export interface AppSessionItem {
  id: string;
  device: string;
  current: boolean;
  canRevoke: boolean;
  issuedAt?: string | null;
  lastUsedAt?: string | null;
  expiresAt?: string | null;
  details?: readonly AppMetadataItem[];
}

defineProps<{ sessions: readonly AppSessionItem[]; busy?: boolean }>();
const emit = defineEmits<{ revoke: [id: string] }>();
const { t, locale } = useI18n();

function metadata(item: AppSessionItem): AppMetadataItem[] {
  return [
    ...(item.details ?? []),
    {
      key: 'issuedAt',
      label: t('security.issuedAt'),
      value: formatDateTime(item.issuedAt, locale.value),
    },
    {
      key: 'lastUsedAt',
      label: t('security.lastUsedAt'),
      value: formatDateTime(item.lastUsedAt, locale.value),
    },
    {
      key: 'expiresAt',
      label: t('security.expiresAt'),
      value: formatDateTime(item.expiresAt, locale.value),
    },
  ];
}
</script>

<template>
  <ul
    class="app-session-list"
    data-testid="security-session-list"
  >
    <li
      v-for="item in sessions"
      :key="item.id"
      :data-session-id="item.id"
      class="app-session-list__item"
    >
      <AppSettingsRow :label="item.device">
        <AppBadge
          v-if="item.current"
          variant="success"
        >
          {{ t('security.currentSession') }}
        </AppBadge>
        <AppButton
          v-else-if="item.canRevoke"
          size="s"
          variant="danger"
          :disabled="busy"
          @click="emit('revoke', item.id)"
        >
          {{ t('security.revokeSession') }}
        </AppButton>
      </AppSettingsRow>
      <AppMetadataList :items="metadata(item)" />
    </li>
  </ul>
</template>

<style scoped>
.app-session-list {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  min-width: 0;
  margin: 0;
  padding: 0;
  list-style: none;
}

.app-session-list__item {
  display: grid;
  gap: var(--space-8);
  min-width: 0;
  padding-block: var(--space-12);
  border-bottom: var(--control-stroke) solid var(--border);
  transition: var(--theme-transition);
}

.app-session-list__item:first-child {
  padding-block-start: 0;
}

.app-session-list__item:last-child {
  padding-block-end: 0;
  border-bottom: 0;
}
</style>
