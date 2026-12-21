<script setup lang="ts">
import { personLabel } from '@/shared/formatting/person';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import type { AppMetadataItem } from '@/shared/ui/surfaces/AppMetadataList.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppProgress from '@/shared/ui/feedback/AppProgress.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { computed } from 'vue';
import {
  activeDeviceSession,
  canDevice,
  deviceActions,
  type DeviceAction,
  type DeviceDetail,
  type DeviceEnrollment,
} from './api';
import { deviceActionLabelKeys, deviceLabel, deviceTitle } from './deviceActionLabels';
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
const session = computed(() => activeDeviceSession(props.device));
const visibleSession = computed(() =>
  props.device.sessions.find(
    (item) =>
      item.id === session.value?.id &&
      item.deviceId === props.device.id &&
      item.status !== 'CLOSED',
  ),
);
const lastConfirmed = computed(() =>
  props.device.commands.find((command) => command.acknowledgedAt),
);
const date = (value: string | null) => formatDateTime(value, locale.value, props.timezone);
const metadata = computed<AppMetadataItem[]>(() => {
  const { device } = props;
  return [
    { label: t('education.classroom'), value: device.classroomName || t('education.noClassroom') },
    {
      key: 'status',
      label: t('education.deviceState'),
      value: t(`education.device_${device.status.toLowerCase()}`),
    },
    {
      label: t('education.connection'),
      value: t(device.online ? 'education.online' : 'education.device_offline'),
    },
    { label: t('education.lastHeartbeat'), value: date(device.lastSeenAt) },
    {
      label: t('education.enrollment'),
      value: t(`education.enrollment_${device.enrollmentState}`),
    },
    { label: t('education.agentVersion'), value: device.agentVersion || null },
    {
      key: 'session',
      label: t('education.sessionState'),
      value: session.value
        ? t(`education.session_${session.value.status.toLowerCase()}`)
        : t('education.noSessions'),
    },
    ...(session.value?.desiredStatus && session.value.desiredStatus !== session.value.status
      ? [
          {
            label: t('education.requestedSessionState'),
            value: t(`education.session_${session.value.desiredStatus.toLowerCase()}`),
          },
        ]
      : []),
    {
      label: t('education.students'),
      value: visibleSession.value ? personLabel(visibleSession.value.studentName) : null,
    },
    {
      label: t('education.lastConfirmedAction'),
      value: lastConfirmed.value
        ? `${deviceLabel('deviceCommand', lastConfirmed.value.kind, t)} · ${date(lastConfirmed.value.acknowledgedAt)}`
        : null,
    },
  ];
});
</script>

<template>
  <AppEntityPage
    class="device-details"
    :title="deviceTitle(device, t)"
    :heading-level="3"
    header-size="m"
    :metadata="metadata"
  >
    <template #actions>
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
    </template>
    <template #metadata-value="{ item, value }">
      <span
        :data-device-status="item.key === 'status' ? '' : undefined"
        :data-device-session-status="item.key === 'session' ? '' : undefined"
      >
        {{ value ?? '—' }}
      </span>
    </template>
    <p
      v-if="device.testAdapter"
      role="status"
      class="app-secondary-text"
    >
      {{ t('education.testSessionMode') }}
    </p>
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
    <AppPageSection
      :title="t('education.commandHistory')"
      :heading-level="4"
    >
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
    </AppPageSection>
  </AppEntityPage>
</template>
