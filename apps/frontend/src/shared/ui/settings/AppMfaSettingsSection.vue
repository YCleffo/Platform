<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { formatDateTime } from '@/shared/formatting/date';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppSettingsRow from './AppSettingsRow.vue';

defineProps<{
  enabled: boolean | null;
  recoveryRemaining?: number;
  verifiedAt?: string | null;
  loading?: boolean;
  error?: string | null;
  busy?: boolean;
  titleVisuallyHidden?: boolean;
}>();
const emit = defineEmits<{ setup: []; regenerate: []; disable: []; retry: [] }>();
const { t, locale } = useI18n();
</script>

<template>
  <AppSettingsSection
    :title="t('security.mfaTitle')"
    :title-visually-hidden="titleVisuallyHidden"
    :loading="loading"
    :error="error"
    retry
    @retry="emit('retry')"
  >
    <template
      v-if="$slots.actions"
      #actions
    >
      <slot name="actions" />
    </template>
    <template
      v-if="$slots.feedback"
      #feedback
    >
      <slot name="feedback" />
    </template>
    <template v-if="enabled !== null">
      <AppSettingsRow
        :label="t('workbench.fields.status')"
        :description="t('security.mfaDescription')"
      >
        <AppBadge
          :variant="enabled ? 'success' : 'warning'"
          dot
        >
          {{ t(enabled ? 'security.mfaEnabled' : 'security.mfaDisabled') }}
        </AppBadge>
      </AppSettingsRow>
      <p
        v-if="enabled && recoveryRemaining !== undefined"
        class="app-secondary-text"
      >
        {{ t('security.recoveryRemaining', { count: recoveryRemaining }) }}
      </p>
      <p
        v-if="verifiedAt"
        class="app-secondary-text"
      >
        {{ t('security.mfaAt') }}: {{ formatDateTime(verifiedAt, locale) }}
      </p>
    </template>
    <template
      v-if="enabled !== null && !loading && !error"
      #footer
    >
      <AppButton
        v-if="!enabled"
        :loading="busy"
        @click="emit('setup')"
      >
        {{ t('security.connectMfa') }}
      </AppButton>
      <template v-else>
        <AppButton
          variant="secondary"
          :loading="busy"
          :disabled="busy"
          @click="emit('regenerate')"
        >
          {{ t('security.regenerateCodes') }}
        </AppButton>
        <AppButton
          variant="danger"
          :loading="busy"
          :disabled="busy"
          @click="emit('disable')"
        >
          {{ t('security.disableMfa') }}
        </AppButton>
      </template>
    </template>
  </AppSettingsSection>
</template>
