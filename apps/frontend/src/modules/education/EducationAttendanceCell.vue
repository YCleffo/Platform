<script setup lang="ts">
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import { useEducationFeedback } from './resources';
import { computed, nextTick, watch } from 'vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import { attendanceStatuses, attendanceStatusKey, type AttendanceStatus } from './attendance';
import { useEducationI18n } from './i18n';
const { actionFailure } = useEducationFeedback();

const props = defineProps<{
  id: string;
  label: string;
  status?: AttendanceStatus;
  reason: 'cancelled' | 'not-started' | 'read-only' | null;
  state?: { pending?: AttendanceStatus; busy: boolean; uncertain: boolean; error: unknown };
}>();
const emit = defineEmits<{ change: [value: string]; reconcile: [] }>();
const { t } = useEducationI18n();
function statusLabel(status: AttendanceStatus): string {
  return t(attendanceStatusKey(status));
}
const options = computed(() =>
  attendanceStatuses.map((value) => ({
    value,
    label: statusLabel(value),
  })),
);
let returnFocus = false;
watch(
  () => props.state?.busy,
  async (busy, wasBusy) => {
    const trigger = document.getElementById(props.id);
    if (busy)
      returnFocus = document.activeElement === trigger || document.activeElement === document.body;
    else if (wasBusy && returnFocus) {
      await nextTick();
      if (document.activeElement === document.body) document.getElementById(props.id)?.focus();
      returnFocus = false;
    }
  },
);
</script>

<template>
  <div :aria-busy="state?.busy || undefined">
    <span v-if="reason === 'cancelled'">{{ t('education.cancelled') }}</span>
    <span v-else-if="!status">{{ t('education.noParticipation') }}</span>
    <span v-else-if="reason === 'not-started'">{{ t('education.lessonNotStarted') }}</span>
    <span v-else-if="reason === 'read-only'">{{ statusLabel(status) }}</span>
    <AppDropdown
      v-else
      :id="id"
      :label="label"
      :model-value="state?.pending ?? status"
      :options="options"
      :disabled="state?.busy || state?.uncertain"
      size="s"
      @update:model-value="emit('change', String($event))"
    />
    <AppErrorState
      inline
      v-if="state && !state.busy"
      v-bind="actionFailure(state.error, state.uncertain)"
      @retry="emit('reconcile')"
    />
  </div>
</template>
