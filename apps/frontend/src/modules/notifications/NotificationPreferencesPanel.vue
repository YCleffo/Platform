<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppSettingsRow from '@/shared/ui/settings/AppSettingsRow.vue';
import AppSettingsSwitchRow from '@/shared/ui/settings/AppSettingsSwitchRow.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import { chatT } from '@/modules/chat/chatI18n';
import { notificationCategoryLabelKey } from './notificationCategories';
import type {
  NotificationDeliverySettings,
  NotificationPreference,
} from '@/shared/api/notificationsApi';
import type { PreferenceChannel } from './useNotificationPreferences';

defineProps<{
  preferences: NotificationPreference[];
  deliveryDraft: NotificationDeliverySettings | null;
  issue: string | null;
  dirty: boolean;
  loading: boolean;
  saving: boolean;
  errorMessage: string;
}>();

const emit = defineEmits<{
  retry: [];
  saveDelivery: [];
  updateDelivery: [patch: Partial<NotificationDeliverySettings>];
  updatePreference: [pref: NotificationPreference, channel: PreferenceChannel, value: boolean];
}>();

const { t } = useI18n();
</script>

<template>
  <AppSettingsSection :title="t('nav.settings')">
    <AppContentState
      :loading="loading"
      :loading-lines="3"
      :error="preferences.length ? null : errorMessage"
      retry
      compact
      @retry="emit('retry')"
    />
    <AppFormPage
      v-if="deliveryDraft"
      width="full"
      :show-cancel="false"
      :submitting="saving"
      :unsaved="dirty"
      :submit-disabled="!!issue || !dirty"
      :action-error="issue === 'invalidDelivery' ? t('workspace.invalidDelivery') : null"
      @submit="emit('saveDelivery')"
    >
      <AppSettingsSwitchRow
        id="notif-show-toasts"
        :label="t('workspace.notificationsShowToasts')"
        :model-value="deliveryDraft.displayToasts"
        :disabled="saving"
        @update:model-value="emit('updateDelivery', { displayToasts: $event })"
      />
      <AppSettingsSwitchRow
        id="notif-vibrate"
        :label="t('workspace.notificationsVibrate')"
        :model-value="deliveryDraft.vibrate"
        :disabled="saving"
        @update:model-value="emit('updateDelivery', { vibrate: $event })"
      />
      <AppSettingsRow
        :label="t('workspace.notificationsQuietStart')"
        label-for="notif-quiet-start"
        control-width="full"
      >
        <AppInput
          id="notif-quiet-start"
          :error="issue?.startsWith('quietStart') ? t('workspace.' + issue) : undefined"
          :model-value="deliveryDraft.quietStart ?? ''"
          type="time"
          hide-label
          :disabled="saving"
          :label="t('workspace.notificationsQuietStart')"
          size="s"
          @update:model-value="emit('updateDelivery', { quietStart: String($event) })"
        />
      </AppSettingsRow>
      <AppSettingsRow
        :label="t('workspace.notificationsQuietEnd')"
        label-for="notif-quiet-end"
        control-width="full"
      >
        <AppInput
          id="notif-quiet-end"
          :error="
            issue?.startsWith('quietEnd') || issue === 'quietEqual'
              ? t('workspace.' + issue)
              : undefined
          "
          :model-value="deliveryDraft.quietEnd ?? ''"
          type="time"
          hide-label
          :disabled="saving"
          :label="t('workspace.notificationsQuietEnd')"
          size="s"
          @update:model-value="emit('updateDelivery', { quietEnd: String($event) })"
        />
      </AppSettingsRow>
      <AppSettingsRow :label="t('coreProfile.timezone')">
        {{ deliveryDraft.timezone }}
      </AppSettingsRow>
    </AppFormPage>
    <p
      v-if="deliveryDraft?.emailAvailable === false"
      class="unotif__muted"
    >
      {{ t('workspace.notificationsEmailUnavailable') }}
    </p>
    <AppSettingsRow
      v-for="pref in preferences"
      :key="pref.category"
      :label="chatT(notificationCategoryLabelKey(pref.category))"
      control-width="full"
    >
      <template #default="{ labelId }">
        <div
          role="group"
          :aria-labelledby="labelId"
          class="notification-preferences__channels"
        >
          <AppCheckbox
            :id="`notif-${pref.category}-inapp`"
            :label="chatT('prefInApp')"
            :model-value="pref.inApp"
            :disabled="saving || pref.category === 'security'"
            @update:model-value="emit('updatePreference', pref, 'inApp', $event)"
          />
          <AppCheckbox
            :id="`notif-${pref.category}-realtime`"
            :label="chatT('prefRealtime')"
            :model-value="pref.realtime"
            :disabled="saving || pref.category === 'security'"
            @update:model-value="emit('updatePreference', pref, 'realtime', $event)"
          />
          <AppCheckbox
            :id="`notif-${pref.category}-push`"
            :label="chatT('prefWebPush')"
            :model-value="pref.webPush"
            :disabled="saving || pref.category === 'security'"
            @update:model-value="emit('updatePreference', pref, 'webPush', $event)"
          />
          <AppCheckbox
            :id="`notif-${pref.category}-email`"
            :label="chatT('prefEmail')"
            :model-value="pref.email"
            :disabled="
              saving ||
              pref.category === 'security' ||
              pref.category === 'message' ||
              deliveryDraft?.emailAvailable === false
            "
            @update:model-value="emit('updatePreference', pref, 'email', $event)"
          />
          <AppCheckbox
            :id="`notif-${pref.category}-sound`"
            :label="chatT('prefSound')"
            :model-value="pref.sound"
            :disabled="saving || pref.category === 'security'"
            @update:model-value="emit('updatePreference', pref, 'sound', $event)"
          />
        </div>
      </template>
    </AppSettingsRow>
  </AppSettingsSection>
</template>

<style scoped>
.notification-preferences__channels {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-12);
  align-items: center;
}
</style>
