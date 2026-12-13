<script setup lang="ts">
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppProgress from '@/shared/ui/feedback/AppProgress.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { computed } from 'vue';
import {
  canDevice,
  deviceActions,
  type DeviceAction,
  type DeviceDetail,
  type DeviceEnrollment,
} from './api';
import { deviceActionLabelKeys, deviceLabel } from './deviceActionLabels';
import { useEducationFeedback } from '../resources';
import { isDiagnosticCode } from '@/shared/i18n/codeLabel';
import { useEducationI18n } from '../i18n';
const props = defineProps<{
  device: DeviceDetail;
  busy: boolean;
  enrollment?: DeviceEnrollment;
  timezone?: string;
}>();
const emit = defineEmits<{ action: [action: DeviceAction] }>();
const { t, locale } = useEducationI18n();
const { issueForCode } = useEducationFeedback();
const errorCode = computed(() => {
  const code = props.device.lastError?.code;
  return isDiagnosticCode(code) ? code : undefined;
});
const session = computed(() => props.device.sessions.find((item) => item.status !== 'CLOSED'));
const lastSession = computed(() => session.value ?? props.device.sessions[0]);
const lastConfirmed = computed(() =>
  props.device.commands.find((command) => command.acknowledgedAt),
);
const date = (value: string | null) => formatDateTime(value, locale.value, props.timezone);
</script>

<template>
  <section class="device-details">
    <h3>{{ t('education.computerNumber', { number: device.number }) }} · {{ device.name }}</h3>
    <p
      v-if="device.testAdapter"
      role="status"
      class="app-secondary-text"
    >
      {{ t('education.testSessionMode') }}
    </p>
    <dl>
      <dt>{{ t('education.classroom') }}</dt>
      <dd>{{ device.classroomName || t('education.noClassroom') }}</dd>
      <dt>{{ t('education.deviceState') }}</dt>
      <dd data-device-status>{{ t(`education.device_${device.status.toLowerCase()}`) }}</dd>
      <dt>{{ t('education.connection') }}</dt>
      <dd>{{ t(device.online ? 'education.online' : 'education.device_offline') }}</dd>
      <dt>{{ t('education.lastHeartbeat') }}</dt>
      <dd>{{ date(device.lastSeenAt) }}</dd>
      <dt>{{ t('education.enrollment') }}</dt>
      <dd>{{ t(`education.enrollment_${device.enrollmentState}`) }}</dd>
      <dt>{{ t('education.agentVersion') }}</dt>
      <dd>{{ device.agentVersion || '—' }}</dd>
      <dt>{{ t('education.sessionState') }}</dt>
      <dd data-device-session-status>
        {{
          lastSession
            ? t(`education.session_${lastSession.status.toLowerCase()}`)
            : t('education.noSessions')
        }}
      </dd>
      <template v-if="session?.desiredStatus && session.desiredStatus !== session.status">
        <dt>{{ t('education.requestedSessionState') }}</dt>
        <dd>{{ t(`education.session_${session.desiredStatus.toLowerCase()}`) }}</dd>
      </template>
      <dt>{{ t('education.students') }}</dt>
      <dd>{{ session?.studentName || '—' }}</dd>
      <dt>{{ t('education.lastConfirmedAction') }}</dt>
      <dd>
        {{
          lastConfirmed
            ? `${deviceLabel('deviceCommand', lastConfirmed.kind, t)} · ${date(lastConfirmed.acknowledgedAt)}`
            : '—'
        }}
      </dd>
    </dl>
    <div v-if="device.progress">
      <p>
        {{ deviceLabel('stage', device.progress.stage, t) }}
        <template v-if="device.progress.total > 0">
          · {{ device.progress.completed }} / {{ device.progress.total }}
        </template>
      </p>
      <AppProgress
        v-if="device.progress.total > 0"
        :value="device.progress.completed"
        :max="device.progress.total"
        :label="t('education.syncProgress')"
      />
    </div>
    <p
      v-if="device.lastError"
      class="app-feedback-error"
      role="alert"
    >
      {{ issueForCode(errorCode) ?? t('education.deviceOperationFailed') }}
      <code v-if="errorCode">{{ errorCode }}</code>
      · {{ date(device.lastError.at) }}
    </p>
    <p
      v-if="device.recovery?.required"
      class="app-feedback-error"
    >
      {{ t('education.syncProblem') }}
      <span v-if="device.recovery.reason">
        {{ deviceLabel('session', device.recovery.reason, t) }}
      </span>
    </p>
    <p
      v-if="enrollment"
      class="edu-invite-pill"
    >
      {{ t('education.generateEnrollment') }}:
      <code>{{ enrollment.code }}</code>
      · {{ date(enrollment.expiresAt) }}
    </p>
    <div class="app-inline-actions">
      <template
        v-for="action in deviceActions"
        :key="action"
      >
        <AppButton
          v-if="canDevice(device, action)"
          type="button"
          :disabled="busy"
          :data-action="action"
          @click="emit('action', action)"
          variant="soft"
          size="s"
        >
          {{ t(`education.${deviceActionLabelKeys[action]}`) }}
        </AppButton>
      </template>
    </div>
    <h4>{{ t('education.commandHistory') }}</h4>
    <AppItemList
      v-if="device.commands.length"
      ordered
    >
      <li
        v-for="command in device.commands"
        :key="command.id"
        class="app-item-list__row"
      >
        <div>
          <strong>{{ deviceLabel('deviceCommand', command.kind, t) }}</strong>
          <p class="app-secondary-text">
            {{ deviceLabel('command', command.status, t) }} ·
            {{ date(command.createdAt) }}
          </p>
        </div>
      </li>
    </AppItemList>
    <p
      v-else
      class="app-secondary-text"
    >
      {{ t('education.noCommands') }}
    </p>
  </section>
</template>

<style scoped>
.device-details {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
}
dl {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
  gap: var(--space-8) var(--space-16);
  margin: 0;
}
dt {
  color: var(--text-2);
}
dd {
  margin: 0;
  overflow-wrap: anywhere;
}
@media (max-width: 420px) {
  dl {
    grid-template-columns: 1fr;
  }
  dd {
    margin-bottom: var(--space-8);
  }
}
</style>
