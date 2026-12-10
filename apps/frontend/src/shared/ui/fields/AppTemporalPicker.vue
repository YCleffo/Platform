<script setup lang="ts">
import {
  ANCHORED_PANEL_GAP,
  ANCHORED_PANEL_MARGIN,
  anchoredPanelWidth,
  isOverlayAnchorVisible,
  readOverlayViewport,
} from '@/shared/ui/overlays/overlayViewport';
import { registerOverlay } from '@/shared/ui/overlays/overlayStack';
import { useFocusTrap } from '@/shared/composables/useFocusTrap';
import { lockScroll, unlockScroll } from '@/shared/composables/useScrollLock';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Calendar, Clock, ChevronLeft, ChevronRight, X } from '@/shared/ui/icons';
import {
  normalizeTemporal,
  maskTemporalDigits,
  displayTemporal,
  withinTemporal,
  temporalStep,
  validDate,
  isoDay,
  type TemporalMode,
} from '@/shared/formatting/temporal';
import { addCalendarMonths, firstWeekday as localeWeekStart } from '@/shared/formatting/calendar';
import AppCalendarGrid from './AppCalendarGrid.vue';
import AppTimeWheel from './AppTimeWheel.vue';
import AppButton from '../actions/AppButton.vue';
import AppIconButton from '../actions/AppIconButton.vue';

// The advanced month/year jump loads on demand. Common date fields and menu
// search share AppInput, so the picker must not pull the menu back in eagerly.
const AppDropdown = defineAsyncComponent(() => import('./AppDropdown.vue'));
const props = defineProps<{
  mode: TemporalMode;
  input: HTMLInputElement | null;
  disabled?: boolean;
  readonly?: boolean;
  min?: string;
  max?: string;
  step?: number;
}>();
const model = defineModel<string | number>({ default: '' });
const { t, locale } = useI18n();
const uid = `temporal-${useId()}`;
const open = ref(false);
const selectingMonth = ref(false);
const draftErrorId = `${uid}-draft-error`;
const trigger = ref<HTMLButtonElement | null>(null);
const panel = ref<HTMLElement | null>(null);
const content = ref<HTMLElement | null>(null);
const centered = ref(false);
const split = ref(false);
const editingTime = ref(false);
const showDate = computed(() => props.mode !== 'time' && (!split.value || !editingTime.value));
const showTime = computed(() => props.mode !== 'date' && (!split.value || editingTime.value));
const { activate, deactivate } = useFocusTrap(panel);
const panelLabel = computed(() =>
  t(
    props.mode === 'time'
      ? 'picker.chooseTime'
      : props.mode === 'date'
        ? 'picker.chooseDate'
        : 'picker.chooseDateTime',
  ),
);
const grid = ref<InstanceType<typeof AppCalendarGrid> | null>(null);
const point = ref({ left: 0, top: 0, width: 296, maxHeight: 600 });
const today = () => isoDay(new Date());
const selected = ref(today());
const year = ref(new Date().getFullYear());
const month = ref(new Date().getMonth() + 1);
const monthKey = computed(
  () => `${String(year.value).padStart(4, '0')}-${String(month.value).padStart(2, '0')}`,
);
const monthHeading = computed(() =>
  new Intl.DateTimeFormat(locale.value, {
    month: 'long',
    year: 'numeric',
    timeZone: 'UTC',
  }).format(new Date(`${monthKey.value}-01T12:00:00Z`)),
);
const firstMonth = computed(() => monthBound(props.min, '0001-01'));
const lastMonth = computed(() => monthBound(props.max, '9999-12'));
const hour = ref('12');
const minute = ref('00');
const second = ref('00');
const seconds = computed(
  () => (props.step ?? 60) < 60 || /:\d{2}:\d{2}$/.test(String(model.value)),
);
const normalized = computed(() => normalizeTemporal(String(model.value), props.mode, locale.value));
const formatted = computed(() => displayTemporal(String(model.value), props.mode, locale.value));
const placeholder = computed(() =>
  props.mode === 'time'
    ? seconds.value
      ? 'HH:mm:ss'
      : 'HH:mm'
    : t(locale.value.startsWith('ru') ? 'picker.dateFormatRu' : 'picker.dateFormatEn') +
      (props.mode === 'datetime-local' ? ' HH:mm' : ''),
);
const invalid = computed(() => validationMessage(String(model.value)));
const target = computed(() => trigger.value?.closest('[role="dialog"]') ?? 'body');
const clock = computed(
  () => `${hour.value}:${minute.value}${seconds.value ? ':' + second.value : ''}`,
);
const draft = computed(() =>
  props.mode === 'date'
    ? selected.value
    : props.mode === 'time'
      ? clock.value
      : `${selected.value}T${clock.value}`,
);
const draftError = computed(() => validationMessage(draft.value));
const weekStart = computed(() => localeWeekStart(locale.value));
const months = computed(() =>
  Array.from({ length: 12 }, (_, index) => ({
    value: String(index + 1),
    label: new Intl.DateTimeFormat(locale.value, { month: 'short', timeZone: 'UTC' }).format(
      new Date(Date.UTC(2026, index, 1)),
    ),
  })).filter(({ value }) => {
    const key = `${String(year.value).padStart(4, '0')}-${value.padStart(2, '0')}`;
    return key >= firstMonth.value && key <= lastMonth.value;
  }),
);
const years = computed(() => {
  const first = Math.max(Number(firstMonth.value.slice(0, 4)), Math.min(1900, year.value - 10));
  const last = Math.min(Number(lastMonth.value.slice(0, 4)), Math.max(2126, year.value + 10));
  return Array.from({ length: last - first + 1 }, (_, index) => ({
    value: String(first + index),
    label: String(first + index),
  }));
});
const monthValue = computed({
  get: () => String(month.value),
  set: (value: string) => {
    setMonth(`${monthKey.value.slice(0, 4)}-${value.padStart(2, '0')}`);
  },
});
const yearValue = computed({
  get: () => String(year.value),
  set: (value: string) => {
    setMonth(`${value.padStart(4, '0')}-${monthKey.value.slice(5)}`);
  },
});
const hours = Array.from({ length: 24 }, (_, index) => String(index).padStart(2, '0'));
const minutes = Array.from({ length: 60 }, (_, index) => String(index).padStart(2, '0'));
let observer: ResizeObserver | undefined;
let unregisterOverlay: (() => void) | undefined;
let scrollLocked = false;
let layoutFrame = 0;
function parse(value: string): string {
  return normalizeTemporal(value, props.mode, locale.value) ?? value;
}
function monthBound(value: string | undefined, fallback: string): string {
  const date = value?.slice(0, 10);
  return date && validDate(date) ? date.slice(0, 7) : fallback;
}

function validationMessage(value: string): string {
  if (!value) return '';
  const next = normalizeTemporal(value, props.mode, locale.value);
  if (next === null) return t('picker.invalid');
  if (!withinTemporal(next, props.mode, props.min, props.max)) return t('picker.range');
  if (!temporalStep(next, props.mode, props.step, props.min)) return t('common.timeStep');
  return '';
}
function mask(digits: string): string {
  return maskTemporalDigits(digits, props.mode, locale.value, seconds.value);
}
function allowedDay(day: string): boolean {
  return (
    validDate(day) &&
    withinTemporal(day, 'date', props.min?.slice(0, 10), props.max?.slice(0, 10)) &&
    (props.mode !== 'date' || temporalStep(day, 'date', props.step, props.min))
  );
}
function disabledDay(day: string): boolean {
  return !allowedDay(day);
}
function view(day: string): void {
  year.value = Number(day.slice(0, 4));
  month.value = Number(day.slice(5, 7));
}
function layout(): void {
  if (!open.value || !trigger.value || !panel.value || !content.value) return;
  const box =
    trigger.value.closest('.app-input__control')?.getBoundingClientRect() ??
    trigger.value.getBoundingClientRect();
  const { left, top, width, height, bottom } = readOverlayViewport();
  if (!centered.value && (box.bottom < top || box.top > bottom)) {
    close(false);
    return;
  }
  const margin = ANCHORED_PANEL_MARGIN;
  const gap = ANCHORED_PANEL_GAP;
  const panelWidth = anchoredPanelWidth(box.width, 220, width);
  const desiredHeight =
    panel.value.offsetHeight - content.value.clientHeight + content.value.scrollHeight;
  const below = bottom - box.bottom - margin - gap;
  const above = box.top - top - margin - gap;
  const available = Math.max(0, height - 2 * margin);
  // Use the complete viewport when the trigger has no side tall enough. Keep that
  // presentation for this open session so opening month/year can't move the picker back.
  centered.value ||= Math.max(above, below) < desiredHeight;
  split.value ||= props.mode === 'datetime-local' && desiredHeight > available + 1;
  const panelHeight = Math.min(desiredHeight, available);
  point.value = {
    left: Math.max(left + margin, Math.min(box.left, left + width - panelWidth - margin)),
    top: centered.value
      ? top + Math.max(margin, (height - panelHeight) / 2)
      : below >= desiredHeight
        ? box.bottom + gap
        : box.top - panelHeight - gap,
    width: panelWidth,
    maxHeight: available,
  };
}
function close(restore = true): void {
  open.value = false;
  selectingMonth.value = false;
  if (restore) trigger.value?.focus({ preventScroll: true });
}
async function show(): Promise<void> {
  if (props.disabled || props.readonly) return;
  const initial = normalized.value || (props.mode === 'time' ? '' : today());
  const date = initial.split('T')[0];
  selected.value = props.mode === 'time' ? today() : date || today();
  if (props.mode !== 'time') {
    const lower = props.min?.slice(0, 10);
    const upper = props.max?.slice(0, 10);
    if (lower && validDate(lower) && selected.value < lower) selected.value = lower;
    if (upper && validDate(upper) && selected.value > upper) selected.value = upper;
  }
  view(selected.value);
  const current = props.mode === 'time' ? initial : initial.split('T')[1];
  [hour.value, minute.value, second.value] = (
    current ||
    `${String(new Date().getHours()).padStart(2, '0')}:${String(new Date().getMinutes()).padStart(2, '0')}:00`
  ).split(':') as [string, string, string];
  second.value ||= '00';
  centered.value = false;
  split.value = false;
  editingTime.value = false;
  open.value = true;
  await nextTick();
  layout();
  // Re-measure at the actual width before moving focus into the panel.
  await nextTick();
  layout();
  if (!open.value) return;
  activate();
  if (props.mode !== 'time') grid.value?.focus(selected.value);
  else panel.value?.querySelector<HTMLElement>('[role="listbox"]')?.focus({ preventScroll: true });
}
async function changeStep(time: boolean): Promise<void> {
  editingTime.value = time;
  await nextTick();
  if (content.value) content.value.scrollTop = 0;
  layout();
  if (time)
    panel.value?.querySelector<HTMLElement>('[role="listbox"]')?.focus({ preventScroll: true });
  else grid.value?.focus(selected.value);
}
function apply(value = draft.value): void {
  if (validationMessage(value)) return;
  model.value = value;
  close();
}
function selectDay(day: string): void {
  if (!allowedDay(day)) return;
  selected.value = day;
  view(day);
  if (props.mode === 'date') apply(day);
}
function setMonth(value: string): void {
  if (!/^\d{4}-\d{2}$/.test(value)) return;
  const bounded =
    value < firstMonth.value ? firstMonth.value : value > lastMonth.value ? lastMonth.value : value;
  year.value = Number(bounded.slice(0, 4));
  month.value = Number(bounded.slice(5, 7));
}
function changeMonth(delta: number): void {
  if (
    (delta < 0 && monthKey.value <= firstMonth.value) ||
    (delta > 0 && monthKey.value >= lastMonth.value)
  )
    return;
  const next = addCalendarMonths(`${monthKey.value}-01`, delta);
  setMonth(next.slice(0, 7));
}
function scheduleLayout(): void {
  // The owning dialog applies the new visual viewport before we measure its field.
  cancelAnimationFrame(layoutFrame);
  layoutFrame = requestAnimationFrame(layout);
}
function onScroll(event: Event): void {
  if (!open.value || !trigger.value) return;
  if (event.target instanceof Node && panel.value?.contains(event.target)) return;
  const anchor = trigger.value.closest<HTMLElement>('.app-input__control') ?? trigger.value;
  // A centered picker is an independent dialog, not attached to the scrolling field.
  if (!centered.value && !isOverlayAnchorVisible(anchor)) {
    close(Boolean(panel.value?.contains(document.activeElement)));
    return;
  }
  scheduleLayout();
}
watch(
  open,
  (value) => {
    if (value) {
      unregisterOverlay = registerOverlay({
        kind: 'picker',
        content: () => panel.value,
        inside: (target) => Boolean(trigger.value?.contains(target)),
        outside: (blocked) => close(blocked || centered.value),
        escape: () => close(),
      });
      window.addEventListener('resize', scheduleLayout);
      window.addEventListener('scroll', onScroll, true);
      window.visualViewport?.addEventListener('resize', scheduleLayout);
      window.visualViewport?.addEventListener('scroll', scheduleLayout);
      if (typeof ResizeObserver !== 'undefined') {
        observer = new ResizeObserver(layout);
        if (panel.value) observer.observe(panel.value);
        const anchor = trigger.value?.closest('.app-input__control');
        if (anchor) observer.observe(anchor);
      }
    } else cleanup();
  },
  { flush: 'post' },
);
function cleanup(): void {
  cancelAnimationFrame(layoutFrame);
  unregisterOverlay?.();
  unregisterOverlay = undefined;
  deactivate(false);
  if (scrollLocked) {
    unlockScroll();
    scrollLocked = false;
  }
  window.removeEventListener('resize', scheduleLayout);
  window.removeEventListener('scroll', onScroll, true);
  window.visualViewport?.removeEventListener('resize', scheduleLayout);
  window.visualViewport?.removeEventListener('scroll', scheduleLayout);
  observer?.disconnect();
}
watch(centered, (value) => {
  if (value && open.value && !scrollLocked) {
    lockScroll();
    scrollLocked = true;
    scheduleLayout();
  }
});
function inactive(element: Element): void {
  element.setAttribute('inert', '');
  element.setAttribute('aria-hidden', 'true');
}
function active(element: Element): void {
  element.removeAttribute('inert');
  element.removeAttribute('aria-hidden');
}
watch(
  () => [props.disabled, props.readonly],
  () => {
    if (props.disabled || props.readonly) close(false);
  },
);
onBeforeUnmount(cleanup);
defineExpose({ show, formatted, placeholder, invalid, parse, mask, open });
</script>

<template>
  <AppIconButton
    class="temporal-clear"
    v-if="String(model) && !disabled && !readonly"
    size="s"
    :label="t('picker.clear')"
    @click.stop="apply('')"
  >
    <X
      :size="16"
      aria-hidden="true"
    />
  </AppIconButton>
  <button
    v-tooltip="true"
    ref="trigger"
    type="button"
    class="temporal-trigger"
    :aria-label="panelLabel"
    aria-haspopup="dialog"
    :aria-expanded="open"
    :aria-controls="open ? uid : undefined"
    :disabled="disabled || readonly"
    @click.stop="open ? close() : show()"
  >
    <Clock
      v-if="mode === 'time'"
      :size="20"
      aria-hidden="true"
    />
    <Calendar
      v-else
      :size="20"
      aria-hidden="true"
    />
  </button>
  <Teleport :to="target">
    <Transition name="temporal-scrim">
      <div
        v-if="open && centered"
        class="app-temporal__scrim"
        aria-hidden="true"
      />
    </Transition>
    <Transition
      name="temporal"
      @before-enter="active"
      @before-leave="inactive"
    >
      <section
        v-if="open"
        :id="uid"
        ref="panel"
        class="app-temporal"
        role="dialog"
        :aria-label="panelLabel"
        :aria-modal="centered || undefined"
        tabindex="-1"
        :style="{
          left: `${point.left}px`,
          top: `${point.top}px`,
          width: `${point.width}px`,
          maxHeight: `${point.maxHeight}px`,
        }"
      >
        <div
          v-if="mode !== 'time'"
          v-show="showDate"
          class="app-temporal__date-heading"
        >
          <div class="app-temporal__navigation">
            <button
              v-tooltip="true"
              type="button"
              class="app-temporal__arrow"
              :aria-label="t('picker.previousMonth')"
              :disabled="monthKey <= firstMonth"
              @click="changeMonth(-1)"
            >
              <ChevronLeft
                :size="18"
                aria-hidden="true"
              />
            </button>
            <AppButton
              size="s"
              variant="ghost"
              block
              :aria-expanded="selectingMonth"
              @click="selectingMonth = !selectingMonth"
            >
              <span aria-live="polite">{{ monthHeading }}</span>
            </AppButton>
            <button
              v-tooltip="true"
              type="button"
              class="app-temporal__arrow"
              :aria-label="t('picker.nextMonth')"
              :disabled="monthKey >= lastMonth"
              @click="changeMonth(1)"
            >
              <ChevronRight
                :size="18"
                aria-hidden="true"
              />
            </button>
          </div>
          <div
            v-if="selectingMonth"
            class="app-temporal__jump"
          >
            <AppDropdown
              v-model="monthValue"
              :options="months"
              :label="t('picker.month')"
              size="s"
            />
            <AppDropdown
              v-model="yearValue"
              :options="years"
              :label="t('picker.year')"
              searchable
              size="s"
            />
          </div>
        </div>
        <div
          ref="content"
          class="app-temporal__content app-scroll-surface--compact"
        >
          <div
            v-if="mode !== 'time'"
            v-show="showDate"
            class="app-temporal__step"
          >
            <AppCalendarGrid
              ref="grid"
              compact
              :month="monthKey"
              :selected="selected"
              :min="min?.slice(0, 10)"
              :max="max?.slice(0, 10)"
              :first-day="weekStart"
              :today="today()"
              :locale="locale"
              :label="monthHeading"
              :is-disabled="disabledDay"
              @select="selectDay"
              @update:month="setMonth"
            />
            <AppButton
              size="s"
              variant="secondary"
              block
              :disabled="!allowedDay(today())"
              @click="selectDay(today())"
            >
              {{ t('picker.today') }}
            </AppButton>
          </div>
          <div
            v-if="mode !== 'date'"
            v-show="showTime"
            class="app-temporal__step"
          >
            <output class="app-temporal__clock">{{ clock }}</output>
            <div
              class="app-temporal__time"
              :class="{ 'app-temporal__time--seconds': seconds }"
            >
              <AppTimeWheel
                v-model="hour"
                :values="hours"
                :label="t('picker.hours')"
              />
              <AppTimeWheel
                v-model="minute"
                :values="minutes"
                :label="t('picker.minutes')"
              />
              <AppTimeWheel
                v-if="seconds"
                v-model="second"
                :values="minutes"
                :label="t('picker.seconds')"
              />
            </div>
            <p
              v-if="draftError"
              :id="draftErrorId"
              class="app-temporal__error"
              role="status"
            >
              {{ draftError }}
            </p>
          </div>
        </div>
        <div
          v-if="mode !== 'date'"
          class="app-temporal__actions"
          :class="{ 'app-temporal__actions--split': split && editingTime }"
        >
          <AppButton
            v-if="split && editingTime"
            variant="secondary"
            size="s"
            block
            leading-icon="chevron-left"
            @click="changeStep(false)"
          >
            {{ t('picker.date') }}
          </AppButton>
          <AppButton
            v-if="split && !editingTime"
            size="s"
            block
            leading-icon="clock"
            @click="changeStep(true)"
          >
            {{ t('picker.chooseTime') }}
          </AppButton>
          <AppButton
            v-else
            size="s"
            block
            leading-icon="check"
            :disabled="Boolean(draftError)"
            :aria-describedby="draftError ? draftErrorId : undefined"
            @click="apply()"
          >
            {{ t('picker.apply') }}
          </AppButton>
        </div>
      </section>
    </Transition>
  </Teleport>
</template>
<style scoped>
.temporal-trigger {
  transition: var(--theme-transition);
  flex: none;
  display: grid;
  place-items: center;
  min-width: var(--control-size-s);
  min-height: var(--control-size-s);
  padding: 0;
  border: 0;
  border-radius: var(--radius-control-s);
  background: transparent;
  color: var(--text-2);
  cursor: pointer;
}
.temporal-trigger,
.temporal-clear {
  /* Keep the complete touch area without adding the surrounding field stroke to row height. */
  margin-block: calc(-1 * var(--control-stroke));
}
.temporal-trigger:hover:not(:disabled) {
  background: var(--surface-hover);
  color: var(--text-1);
}
.temporal-trigger:focus-visible {
  outline-offset: var(--focus-inset);
}
.temporal-trigger:disabled {
  opacity: 0.5;
  cursor: default;
}
.app-temporal {
  transition: var(--theme-transition);
  position: fixed;
  margin-block-start: 0;
  z-index: var(--z-menu);
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
  padding: var(--space-12);
  padding-bottom: calc(var(--space-12) + env(safe-area-inset-bottom, 0px));
  border: 1px solid var(--border-strong);
  border-radius: var(--radius-control-l);
  background: var(--overlay-surface);
  color: var(--text-1);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
}
.app-temporal__scrim {
  position: fixed;
  inset: 0;
  z-index: var(--z-menu);
  background: var(--backdrop);
}
.app-temporal__content {
  display: grid;
  align-content: start;
  gap: var(--space-8);
  min-height: 0;
  overflow-y: auto;
  overscroll-behavior: contain;
  padding-inline: var(--space-2);
}
.app-temporal__date-heading,
.app-temporal__step {
  display: grid;
  gap: var(--space-8);
  min-width: 0;
}
.app-temporal__actions {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-8);
  padding-inline: var(--space-2);
}
.app-temporal__actions--split {
  grid-template-columns: repeat(2, minmax(0, 1fr));
}
.app-temporal > :not(.app-temporal__content) {
  flex-shrink: 0;
}
.app-temporal__arrow {
  display: grid;
  place-items: center;
  min-width: var(--control-size-s);
  min-height: var(--control-size-s);
  border: 0;
  padding: 0;
  border-radius: var(--radius-control-s);
  background: transparent;
  color: inherit;
  cursor: pointer;
}
.app-temporal__arrow:disabled {
  color: var(--text-disabled);
  cursor: default;
}
.app-temporal__navigation {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: var(--space-4);
}
.app-temporal__jump {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-8);
}
.app-temporal button:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}
.app-temporal__time {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-8);
}
.app-temporal__time--seconds {
  grid-template-columns: repeat(3, minmax(0, 1fr));
}
.app-temporal__clock {
  text-align: center;
  font-size: var(--type-h3-size);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  font-variant-numeric: tabular-nums;
}
.app-temporal__error {
  margin: 0;
  color: var(--danger-text);
}
.temporal-enter-active,
.temporal-leave-active {
  transition:
    var(--theme-transition),
    opacity var(--motion-enter-duration) var(--motion-ease),
    margin-block-start var(--motion-enter-duration) var(--motion-ease);
}
.temporal-enter-from,
.temporal-leave-to {
  opacity: 0;
  /* Keep fixed descendants in viewport coordinates during the entrance. */
  margin-block-start: var(--space-4);
}
.temporal-leave-active,
.temporal-scrim-leave-active {
  pointer-events: none;
}
.temporal-scrim-enter-active,
.temporal-scrim-leave-active {
  transition:
    var(--theme-transition),
    opacity var(--motion-enter-duration) var(--motion-ease);
}
.temporal-scrim-enter-from,
.temporal-scrim-leave-to {
  opacity: 0;
}
</style>
