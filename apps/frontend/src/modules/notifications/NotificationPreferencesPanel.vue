<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppSettingsRow from '@/shared/ui/settings/AppSettingsRow.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppSwitch from '@/shared/ui/fields/AppSwitch.vue';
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
    <div
      v-if="loading"
      role="status"
      :aria-label="t('common.loading')"
    >
      <AppSkeleton :lines="3" />
    </div>
    <AppErrorState
      v-else-if="errorMessage && preferences.length === 0"
      :message="errorMessage"
    >
      <AppButton
        leading-icon="restart"
        variant="secondary"
        size="s"
        @click="emit('retry')"
      >
        {{ t('common.retry') }}
      </AppButton>
    </AppErrorState>
    <form
      v-if="deliveryDraft"
      class="notification-preferences__delivery"
      @submit.prevent="emit('saveDelivery')"
    >
      <AppSettingsRow
        :label="t('workspace.notificationsShowToasts')"
        label-for="notif-show-toasts"
      >
        <AppSwitch
          id="notif-show-toasts"
          :show-label="false"
          :label="t('workspace.notificationsShowToasts')"
          :model-value="deliveryDraft.displayToasts"
          @update:model-value="emit('updateDelivery', { displayToasts: $event })"
        />
      </AppSettingsRow>
      <AppSettingsRow
        :label="t('workspace.notificationsVibrate')"
        label-for="notif-vibrate"
      >
        <AppSwitch
          id="notif-vibrate"
          :show-label="false"
          :label="t('workspace.notificationsVibrate')"
          :model-value="deliveryDraft.vibrate"
          @update:model-value="emit('updateDelivery', { vibrate: $event })"
        />
      </AppSettingsRow>
      <AppSettingsRow
        :label="t('workspace.notificationsQuietStart')"
        label-for="notif-quiet-start"
        control-width="full"
      >
        <AppInput
          id="notif-quiet-start"
          :model-value="deliveryDraft.quietStart ?? ''"
          type="time"
          hide-label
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
          :model-value="deliveryDraft.quietEnd ?? ''"
          type="time"
          hide-label
          :label="t('workspace.notificationsQuietEnd')"
          size="s"
          @update:model-value="emit('updateDelivery', { quietEnd: String($event) })"
        />
      </AppSettingsRow>
      <span>{{ deliveryDraft.timezone }}</span>
      <AppButton
        leading-icon="check"
        type="submit"
        size="s"
        :loading="saving"
      >
        {{ t('common.save') }}
      </AppButton>
    </form>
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
.notification-preferences__delivery {
  display: grid;
}

.notification-preferences__channels {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-12);
  align-items: center;
}
</style>
