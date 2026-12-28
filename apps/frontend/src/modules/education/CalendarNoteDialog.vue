<script setup lang="ts">
import { useScheduleInterval } from './useScheduleInterval';
import { computed, ref, useId } from 'vue';
import {
  formatCalendarDate,
  formatZonedTimeRange,
  isoToZonedDateTime,
  zonedDay,
} from '@/shared/formatting/calendar';
import type { AppCalendarItem } from '@/shared/ui/calendar/calendarModel';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppFormDialog from '@/shared/ui/overlays/AppFormDialog.vue';
import { useEducationI18n } from './i18n';

const props = defineProps<{
  item?: AppCalendarItem;
  start: string;
  timezone: string;
  busy: boolean;
  disabled: boolean;
  error: string;
}>();
const emit = defineEmits<{
  close: [];
  save: [values: { title: string; noteText: string; startsAt: string; endsAt: string }];
  move: [item: AppCalendarItem, start: string];
}>();
const { t, locale } = useEducationI18n();
const id = useId();
const title = ref('');
const noteText = ref('');
const initialStart = props.item
  ? isoToZonedDateTime(props.item.startsAt, props.timezone)
  : props.start;
const startsAt = ref(initialStart);
const initialEnd = props.item
  ? ''
  : new Date(Date.parse(initialStart + 'Z') + 3600000).toISOString().slice(0, 16);
const endsAt = ref(initialEnd);
const { interval, startField, endField, startError, endError } = useScheduleInterval(
  startsAt,
  endsAt,
  () => props.timezone,
);
const dirty = computed(() =>
  Boolean(
    title.value || noteText.value || startsAt.value !== initialStart || endsAt.value !== initialEnd,
  ),
);

function submit() {
  if (props.disabled || (props.item ? !dirty.value : !title.value.trim())) return;
  const time = interval(Boolean(props.item));
  if (!time) return;
  if (props.item) emit('move', props.item, time.start);
  else
    emit('save', {
      title: title.value.trim(),
      noteText: noteText.value,
      startsAt: time.start,
      endsAt: time.end,
    });
}
</script>

<template>
  <AppFormDialog
    :model-value="true"
    :title="item?.title ?? t('education.createNote')"
    :submitting="busy"
    :submit-label="t(item ? 'education.moveNote' : 'common.save')"
    :submit-disabled="disabled || (item ? !dirty : !title.trim())"
    :action-error="error"
    @submit="submit"
    :confirm-close="dirty"
    @update:model-value="emit('close')"
  >
    <template v-if="item">
      <time :datetime="item.startsAt">
        {{ formatCalendarDate(zonedDay(item.startsAt, timezone), locale, { dateStyle: 'long' }) }}
        · {{ formatZonedTimeRange(item, locale, timezone) }}
      </time>
      <p
        class="calendar-note__text"
        v-if="item.detail"
      >
        {{ item.detail }}
      </p>
      <p
        class="calendar-note__text"
        v-if="item.location"
      >
        {{ item.location }}
      </p>
    </template>
    <template v-else>
      <AppInput
        :id="`${id}-title`"
        v-model="title"
        :label="t('education.title')"
        :maxlength="160"
        :disabled="disabled"
        required
        autofocus
      />
      <AppInput
        :id="`${id}-text`"
        v-model="noteText"
        :label="t('education.noteText')"
        :maxlength="4000"
        :disabled="disabled"
        multiline
      />
    </template>
    <AppInput
      :id="`${id}-start`"
      v-model="startsAt"
      ref="startField"
      :error="startError"
      type="datetime-local"
      :label="t('education.startsAt')"
      :disabled="disabled"
      required
    />
    <AppInput
      v-if="!item"
      :id="`${id}-end`"
      v-model="endsAt"
      ref="endField"
      :error="endError"
      type="datetime-local"
      :label="t('education.endsAt')"
      :disabled="disabled"
      required
    />
  </AppFormDialog>
</template>

<style scoped>
.calendar-note__text {
  margin: 0;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
</style>
