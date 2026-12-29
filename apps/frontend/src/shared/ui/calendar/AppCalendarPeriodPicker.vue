<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppCalendarGrid from '@/shared/ui/fields/AppCalendarGrid.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import { AppIcon, ChevronLeft, ChevronRight } from '@/shared/ui/icons';
import { addCalendarMonths, formatCalendarDate, monthKey } from '@/shared/formatting/calendar';
import { calendarMaxEnd } from './calendarModel';

const props = defineProps<{
  date: string;
  end?: string;
  today: string;
  showToday: boolean;
  label: string;
  compactLabel: string;
  maxRangeDays?: number;
}>();
const emit = defineEmits<{ apply: [from: string, to: string] }>();
const { t, locale } = useI18n();
const open = ref(false);
const month = ref('');
const first = ref<string | null>(null);
const second = ref<string | null>(null);
const trigger = ref<HTMLElement | null>(null);
const anchor = computed(() => (first.value && !second.value ? first.value : null));
const min = computed(() => anchor.value ?? undefined);
const max = computed(() =>
  anchor.value ? calendarMaxEnd(anchor.value, props.maxRangeDays) : undefined,
);
const monthLabel = computed(() =>
  formatCalendarDate(`${month.value}-01`, locale.value, {
    year: 'numeric',
    month: 'long',
  }),
);
const from = computed(() =>
  first.value && second.value && second.value < first.value ? second.value : first.value,
);
const to = computed(() =>
  first.value && second.value && second.value < first.value ? first.value : second.value,
);

function show(event: MouseEvent): void {
  if (!(event.currentTarget instanceof HTMLElement)) return;
  trigger.value = event.currentTarget;
  first.value = props.end ? props.date : null;
  second.value = props.end ?? null;
  month.value = monthKey(props.date);
  open.value = true;
}

function targetMonth(step: number): string {
  return monthKey(addCalendarMonths(`${month.value}-01`, step));
}

function allowedMonth(key: string): boolean {
  return (!min.value || key >= monthKey(min.value)) && (!max.value || key <= monthKey(max.value));
}

function setMonth(key: string): void {
  if (allowedMonth(key)) month.value = key;
}

function select(date: string): void {
  if (!first.value || second.value) {
    first.value = date;
    second.value = null;
  } else if ((!min.value || date >= min.value) && (!max.value || date <= max.value)) {
    second.value = date;
  }
}

function applyToday(): void {
  emit('apply', props.today, props.today);
  open.value = false;
}

function apply(): void {
  if (!from.value) return;
  emit('apply', from.value, to.value ?? from.value);
  open.value = false;
}
</script>

<template>
  <AppButton
    type="button"
    variant="secondary"
    leading-icon="calendar"
    block
    aria-haspopup="dialog"
    :aria-expanded="open"
    :label="`${t('calendar.pickPeriod')}. ${label}`"
    @click="show"
  >
    <span class="period-picker__label">{{ label }}</span>
    <span class="period-picker__compact">{{ compactLabel }}</span>
  </AppButton>
  <AppDialog
    v-model="open"
    :title="t('calendar.pickPeriod')"
    :anchor="trigger"
    anchor-on-mobile
    centered
    size="s"
  >
    <div
      v-if="open"
      class="app-calendar-period"
    >
      <div class="app-calendar-period__month">
        <AppIconButton
          :label="t('picker.previousMonth')"
          size="s"
          :disabled="!allowedMonth(targetMonth(-1))"
          @click="setMonth(targetMonth(-1))"
        >
          <ChevronLeft
            size="var(--icon-control)"
            aria-hidden="true"
          />
        </AppIconButton>
        <span aria-live="polite">{{ monthLabel }}</span>
        <AppIconButton
          :label="t('picker.nextMonth')"
          size="s"
          :disabled="!allowedMonth(targetMonth(1))"
          @click="setMonth(targetMonth(1))"
        >
          <ChevronRight
            size="var(--icon-control)"
            aria-hidden="true"
          />
        </AppIconButton>
      </div>
      <AppCalendarGrid
        :month="month"
        :selected="first ?? date"
        :range-start="from"
        :range-end="to"
        :today="today"
        :locale="locale"
        :min="min"
        :max="max"
        @select="select"
        @update:month="setMonth"
      />
      <p
        class="app-calendar-period__hint"
        aria-live="polite"
      >
        <template v-if="from && to">
          {{ formatCalendarDate(from, locale, { dateStyle: 'medium' }) }}
          –
          {{ formatCalendarDate(to, locale, { dateStyle: 'medium' }) }}
        </template>
        <template v-else>
          {{ t(first ? 'calendar.pickEnd' : 'calendar.pickStart') }}
        </template>
      </p>
      <div class="app-calendar-period__actions">
        <AppButton
          v-if="showToday"
          variant="secondary"
          @click="applyToday"
        >
          {{ t('picker.today') }}
        </AppButton>
        <AppButton
          type="button"
          block
          :disabled="!first"
          @click="apply"
        >
          <AppIcon
            name="check"
            size="var(--icon-s)"
            aria-hidden="true"
          />
          {{ t('picker.apply') }}
        </AppButton>
      </div>
    </div>
  </AppDialog>
</template>

<style scoped>
.period-picker__compact {
  display: none;
}
@container (max-width: 22em) {
  .period-picker__label {
    display: none;
  }
  .period-picker__compact {
    display: inline;
  }
}
.app-calendar-period {
  display: grid;
  gap: var(--gap-s);
  min-inline-size: 0;
}

.app-calendar-period__actions {
  display: flex;
  gap: var(--gap-s);
  flex-wrap: wrap;
}
.app-calendar-period__actions > * {
  flex: 1 1 7rem;
}
.app-calendar-period__month {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: var(--gap-s);
  text-align: center;
}

.app-calendar-period__hint {
  margin: 0;
  color: var(--text-2);
  overflow-wrap: anywhere;
}
</style>
