<script setup lang="ts">
import { useI18n } from 'vue-i18n';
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
  <div class="unotif__prefs">
    <p
      v-if="loading"
      class="unotif__muted"
      role="status"
    >
      {{ t('common.loading') }}
    </p>
    <div
      v-else-if="errorMessage && preferences.length === 0"
      class="unotif__pref-row"
      role="alert"
    >
      <span>{{ errorMessage }}</span>
      <AppButton
        variant="secondary"
        size="s"
        @click="emit('retry')"
      >
        {{ t('common.retry') }}
      </AppButton>
    </div>
    <form
      v-if="deliveryDraft"
      class="unotif__pref-row"
      @submit.prevent="emit('saveDelivery')"
    >
      <AppSwitch
        id="notif-show-toasts"
        :label="t('workspace.notificationsShowToasts')"
        :model-value="deliveryDraft.displayToasts"
        @update:model-value="emit('updateDelivery', { displayToasts: $event })"
      />
      <AppSwitch
        id="notif-vibrate"
        :label="t('workspace.notificationsVibrate')"
        :model-value="deliveryDraft.vibrate"
        @update:model-value="emit('updateDelivery', { vibrate: $event })"
      />
      <AppInput
        id="notif-quiet-start"
        :model-value="deliveryDraft.quietStart ?? ''"
        type="time"
        :label="t('workspace.notificationsQuietStart')"
        size="s"
        @update:model-value="emit('updateDelivery', { quietStart: String($event) })"
      />
      <AppInput
        id="notif-quiet-end"
        :model-value="deliveryDraft.quietEnd ?? ''"
        type="time"
        :label="t('workspace.notificationsQuietEnd')"
        size="s"
        @update:model-value="emit('updateDelivery', { quietEnd: String($event) })"
      />
      <span>{{ deliveryDraft.timezone }}</span>
      <AppButton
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
    <div
      v-for="pref in preferences"
      :key="pref.category"
      class="unotif__pref-row"
    >
      <strong>{{ chatT(notificationCategoryLabelKey(pref.category)) }}</strong>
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
  </div>
</template>

<style scoped>
.unotif__prefs {
  border: 1px solid var(--border);
  border-radius: var(--radius-control-m);
  padding: var(--space-10);
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
  background: var(--surface);
}

.unotif__pref-row {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-12);
  align-items: center;
}
</style>
