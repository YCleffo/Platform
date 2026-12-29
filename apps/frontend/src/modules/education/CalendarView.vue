<script setup lang="ts">
import { resolvePageErrorKind } from '@/shared/errors/humanize';
import { computed, nextTick, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useMediaQuery } from '@/shared/composables/useMediaQuery';
import { zonedDay } from '@/shared/formatting/calendar';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCalendar from '@/shared/ui/calendar/AppCalendar.vue';
import {
  calendarFetchRange,
  type AppCalendarPeriod,
  type AppCalendarItem,
} from '@/shared/ui/calendar/calendarModel';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import { useToast } from '@/shared/composables/useToast';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { formatNumber } from '@/shared/formatting/number';
import CalendarNoteDialog from './CalendarNoteDialog.vue';
import { educationApi } from './api';
import {
  calendarItemCounts,
  calendarPeriod,
  calendarQuery,
  eventLocation,
  droppedNoteStart,
  noteStart,
  filterCalendarItems,
  scheduleItems,
  type CalendarFilter,
} from './educationCalendar';
import { useEducationI18n } from './i18n';
import { useEducationFeedback, useEducationMutation, useEducationResource } from './resources';
import { lessonDisplayStatus } from './status';
import { useEducationWorkspace } from './workspace';

const workspace = useEducationWorkspace();
const route = useRoute();
const router = useRouter();
const { t, locale } = useEducationI18n();
const { issue } = useEducationFeedback();
const initialHeader = workspace.header!;
const header = computed(() => workspace.header ?? initialHeader);
const contained = useMediaQuery('(min-width: 768px) and (min-height: 40rem)');
const period = computed<AppCalendarPeriod>({
  get: () => calendarPeriod(route.query, header.value.date),
  set: (value) => {
    void router.replace({ query: { ...route.query, ...calendarQuery(value) } });
  },
});
const createQuery = computed(() => calendarQuery(period.value));
const filter = ref<CalendarFilter>('all');
const fetched = computed(() => calendarFetchRange(period.value));
const { data, loading, error, refresh } = useEducationResource(
  (org, signal) => educationApi.schedule(org, fetched.value.from, fetched.value.to, signal),
  [() => fetched.value.from, () => fetched.value.to],
  () => period.value.mode !== 'year',
);
const schedule = computed(() =>
  data.value?.from === fetched.value.from && data.value.to === fetched.value.to ? data.value : null,
);
const items = computed(() =>
  scheduleItems(schedule.value, {
    lesson: (lesson) => {
      const status = lessonDisplayStatus(lesson, header.value.now);
      return t(`education.${status === 'now' ? 'inProgress' : status}`);
    },
    event: (event) => t(`education.${event.kind}`),
  }),
);
const counts = computed(() => calendarItemCounts(items.value));
const visibleItems = computed(() => filterCalendarItems(items.value, filter.value));
const options = computed(() => {
  const labels = {
    all: t('common.all'),
    lesson: t('education.filterLessons'),
    event: t('education.filterEvents'),
    note: t('education.filterNotes'),
  };
  return (Object.keys(labels) as CalendarFilter[])
    .filter((value) => value === 'all' || counts.value[value])
    .map((value) => ({
      value,
      label: `${labels[value]} · ${formatNumber(counts.value[value], locale.value)}`,
    }));
});
const toast = useToast();
const { run, busy, error: actionError, uncertain } = useEducationMutation();
const draft = ref<{ item?: AppCalendarItem; start: string } | null>(null);
const canWrite = computed(
  () =>
    Boolean(workspace.organizationId) &&
    !busy.value &&
    !uncertain.value &&
    !loading.value &&
    !error.value,
);
watch(
  [() => workspace.organizationId, () => workspace.revision, coreAdminSessionEpoch],
  () => {
    draft.value = null;
    filter.value = 'all';
  },
  { flush: 'sync' },
);

function createNote(day = period.value.date, minute?: number) {
  if (!canWrite.value) return;
  actionError.value = null;
  draft.value = { start: noteStart(day, minute) };
}
function viewNote(item: AppCalendarItem) {
  if (busy.value) return;
  if (!uncertain.value) actionError.value = null;
  draft.value = { item, start: '' };
}
async function saveNote(values: {
  title: string;
  noteText: string;
  startsAt: string;
  endsAt: string;
}) {
  if (!canWrite.value) return;
  await run(
    () => educationApi.createEvent(workspace.organizationId, { ...values, kind: 'note' }),
    async (created) => {
      draft.value = null;
      filter.value = 'all';
      toast.show(t('education.noteSaved'), 'success');
      const previous = fetched.value;
      const wasYear = period.value.mode === 'year';
      await router.replace(
        eventLocation(period.value, zonedDay(created.startsAt, header.value.timezone), created.id),
      );
      if (!wasYear && previous.from === fetched.value.from && previous.to === fetched.value.to)
        await refresh();
    },
  );
  if (uncertain.value) await refresh();
}
async function moveNote(item: AppCalendarItem, start: string) {
  if (!canWrite.value || !item.movable || Date.parse(item.startsAt) === Date.parse(start)) return;
  await run(
    () => educationApi.moveNote(workspace.organizationId, item.id, item.startsAt, start),
    async () => {
      draft.value = null;
      toast.show(t('education.noteMoved'), 'success');
      await refresh();
    },
  );
  if (actionError.value) {
    if (!draft.value)
      toast.show(uncertain.value ? t('education.uncertain') : issue(actionError.value), 'error');
    await refresh();
  }
}
function dropNote(item: AppCalendarItem, day: string, minute?: number) {
  if (!canWrite.value) return;
  try {
    void moveNote(item, droppedNoteStart(item, header.value.timezone, day, minute));
  } catch {
    toast.show(t('education.invalidTime'), 'error');
  }
}
watch(counts, (value) => {
  if (filter.value !== 'all' && value[filter.value] === 0) filter.value = 'all';
});
watch([schedule, () => route.hash], async ([value, hash]) => {
  if (value && hash.startsWith('#event-')) {
    await nextTick();
    document.getElementById(hash.slice(1))?.scrollIntoView({ block: 'center' });
  }
});
</script>

<template>
  <AppPage
    width="full"
    :contained-body="contained"
  >
    <template #header>
      <AppPageHeader :title="t('calendar.title')">
        <template #actions>
          <AppButton
            leading-icon="plus"
            :label="t('education.createLesson')"
            size="s"
            grow
            :to="{ path: '/lessons/new', query: createQuery }"
            variant="primary"
          >
            {{ t('education.lesson') }}
          </AppButton>
          <AppButton
            variant="secondary"
            :label="t('education.createNote')"
            size="s"
            grow
            :disabled="!canWrite"
            @click="createNote()"
          >
            {{ t('education.note') }}
          </AppButton>
          <AppButton
            :to="{ path: '/calendar/new', query: createQuery }"
            size="s"
            grow
            variant="secondary"
          >
            {{ t('education.createEvent') }}
          </AppButton>
        </template>
      </AppPageHeader>
    </template>
    <AppCalendar
      v-model="period"
      :contained="contained"
      :can-create="canWrite"
      @create="createNote"
      @open="viewNote"
      @move="dropNote"
      :items="visibleItems"
      :timezone="header.timezone"
      :today="header.date"
      :now="header.now"
      :loading="loading && !schedule"
      :refreshing="loading && Boolean(schedule)"
      :error="error ? issue(error) : null"
      :error-kind="resolvePageErrorKind(error)"
      :empty="filter === 'all' ? null : t('education.noCategoryItems')"
      @retry="refresh"
    >
      <template #filters>
        <AppDropdown
          v-if="counts.all"
          id="education-calendar-filter"
          :model-value="filter"
          :options="options"
          :label="t('education.calendarFilters')"
          fit="content"
          @update:model-value="
            (value) => {
              if (!Array.isArray(value)) filter = value;
            }
          "
        />
      </template>
    </AppCalendar>
    <template #overlays>
      <CalendarNoteDialog
        v-if="draft"
        :item="draft.item"
        :start="draft.start"
        :timezone="header.timezone"
        :busy="busy"
        :disabled="!canWrite"
        :error="uncertain ? t('education.uncertain') : actionError ? issue(actionError) : ''"
        @close="draft = null"
        @save="saveNote"
        @move="moveNote"
      />
    </template>
    <p
      v-if="uncertain"
      role="alert"
      class="app-feedback-error"
    >
      {{ t('education.uncertain') }}
    </p>
  </AppPage>
</template>
