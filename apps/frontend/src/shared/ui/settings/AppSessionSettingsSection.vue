<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppSessionList, { type AppSessionItem } from './AppSessionList.vue';

defineProps<{
  title: string;
  sessions: readonly AppSessionItem[];
  loading?: boolean;
  error?: string | null;
  busy?: boolean;
  canRevokeOthers: boolean;
  titleVisuallyHidden?: boolean;
}>();
const emit = defineEmits<{ refresh: []; revoke: [id: string]; revokeOthers: [] }>();
const { t } = useI18n();
</script>

<template>
  <AppCollectionPage
    data-testid="security-sessions-section"
    :title="title"
    :heading-level="2"
    :title-visually-hidden="titleVisuallyHidden"
    header-size="m"
    :loading="loading"
    loading-variant="list"
    :error="error"
    :empty="sessions.length === 0 ? t('security.noSession') : null"
    :show-pagination="false"
    @retry="emit('refresh')"
  >
    <template #header-actions>
      <AppButton
        icon="restart"
        :label="t('coreSecurity.refreshSessions')"
        variant="secondary"
        :loading="loading"
        :disabled="busy"
        @click="emit('refresh')"
      />
      <AppButton
        variant="danger"
        :loading="busy"
        :disabled="loading || busy || !canRevokeOthers"
        @click="emit('revokeOthers')"
      >
        {{ t('security.revokeOthers') }}
      </AppButton>
    </template>
    <template
      v-if="$slots.status"
      #toolbar
    >
      <slot name="status" />
    </template>
    <AppSessionList
      :sessions="sessions"
      :busy="busy"
      @revoke="emit('revoke', $event)"
    />
    <template
      v-if="$slots.overlays"
      #overlays
    >
      <slot name="overlays" />
    </template>
  </AppCollectionPage>
</template>
