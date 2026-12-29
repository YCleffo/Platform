<script setup lang="ts" generic="Value extends string = string">
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { ChevronDown, X } from '@/shared/ui/icons';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import AppMenu from '../menus/AppMenu.vue';
import { MENU_PANEL_WIDTH, type DropdownOption, type MenuItem } from '../menus/types';

defineOptions({ inheritAttrs: false });
const props = withDefaults(
  defineProps<{
    options: readonly DropdownOption<Value>[];
    label: string;
    tooltip?: string;
    triggerIcon?: string;
    id?: string;
    placeholder?: string;
    disabled?: boolean;
    /** `remote` delegates filtering to the owner, including empty queries. */
    searchable?: boolean | 'auto' | 'remote';
    searchMaxLength?: number;
    more?: Pick<MenuItem, 'label' | 'description' | 'disabled'>;
    multiple?: boolean;
    clearable?: boolean;
    invalid?: boolean;
    size?: 's' | 'm' | 'l';
    fit?: 'full' | 'content';
    showLabel?: boolean;
    visibleRows?: number;
    previewAfterScroll?: boolean;
  }>(),
  {
    id: undefined,
    tooltip: undefined,
    placeholder: undefined,
    disabled: false,
    searchable: 'auto',
    multiple: false,
    clearable: false,
    invalid: false,
    size: 'm',
    fit: 'full',
    showLabel: false,
    visibleRows: undefined,
    previewAfterScroll: false,
  },
);
const model = defineModel<Value | Value[]>({ required: true });
const emit = defineEmits<{
  'option-hover': [value: Value | null];
  search: [query: string];
  more: [];
}>();
const uid = useId();
const fieldId = computed(() => props.id ?? `dropdown-${uid}`);
const open = defineModel<boolean>('open', { default: false });
const menu = ref<InstanceType<typeof AppMenu> | null>(null);
const button = ref<HTMLButtonElement | null>(null);
const iconButton = ref<InstanceType<typeof AppButton> | null>(null);
const trigger = computed<HTMLButtonElement | null>(
  () => button.value ?? iconButton.value?.$el ?? null,
);
const control = ref<HTMLElement | null>(null);
const numericMenuMinimumWidth = 112;
const compactDigits = computed(() => {
  if (
    props.fit !== 'content' ||
    props.multiple ||
    !props.options.length ||
    !props.options.every((option) => /^\d+$/.test(option.label))
  )
    return 0;
  return Math.max(...props.options.map((option) => option.label.length));
});
const initialFocus = ref<'first' | 'last' | 'selected'>('selected');
const selected = computed(() => (Array.isArray(model.value) ? model.value : [model.value]));
function convert(options: readonly DropdownOption<Value>[], disabled = false): MenuItem[] {
  return options.map((option) => ({
    id: option.value,
    label: option.label,
    description: option.description,
    icon: option.icon,
    disabled: disabled || option.disabled,
    children: option.children?.length
      ? convert(option.children, disabled || option.disabled === true)
      : undefined,
    checkType: option.children?.length ? undefined : props.multiple ? 'checkbox' : 'radio',
    checked: selected.value.includes(option.value),
  }));
}
const items = computed(() => convert(props.options));
function flatten(options: readonly DropdownOption<Value>[]): DropdownOption<Value>[] {
  return options.flatMap((option) =>
    option.children?.length ? flatten(option.children) : [option],
  );
}
const selectedOptions = computed<DropdownOption<Value>[]>((previous) => {
  const current = flatten(props.options).filter((option) => selected.value.includes(option.value));
  if (props.searchable !== 'remote') return current;
  // Keep only selected labels across result pages, never unrelated search results.
  return selected.value.flatMap((value) => {
    const option =
      current.find((item) => item.value === value) ??
      previous?.find((item) => item.value === value);
    return option ? [option] : [];
  });
});
const text = computed(() => selectedOptions.value.map((option) => option.label).join(', '));
const chips = ref<HTMLElement | null>(null);
const measurements = ref<HTMLElement | null>(null);
const fittedCount = ref(1);
const visibleSelected = computed(() => selectedOptions.value.slice(0, fittedCount.value));
const hiddenSelectedCount = computed(
  () => selectedOptions.value.length - visibleSelected.value.length,
);
const badgeDigits = computed(() =>
  Array.from({ length: String(selectedOptions.value.length).length }, (_, index) => index + 1),
);
let observer: ResizeObserver | undefined;

function fitChips(): void {
  if (!chips.value || !measurements.value) return;
  const available = chips.value.clientWidth;
  const sizes = [...measurements.value.querySelectorAll<HTMLElement>('[data-chip-measure]')];
  const badges = [...measurements.value.querySelectorAll<HTMLElement>('[data-badge-measure]')];
  const gap = Number.parseFloat(getComputedStyle(chips.value).columnGap) || 0;
  let used = 0;
  let fits = 0;
  sizes.forEach((chip, index) => {
    used += chip.getBoundingClientRect().width + (index ? gap : 0);
    const remaining = sizes.length - index - 1;
    const badge = remaining ? badges[String(remaining).length - 1] : undefined;
    if (used + (badge ? gap + badge.getBoundingClientRect().width : 0) <= available) {
      fits = index + 1;
    }
  });
  fittedCount.value = Math.max(1, fits);
}

watch(
  [chips, measurements],
  ([host, measure]) => {
    observer?.disconnect();
    fitChips();
    if (host && measure && typeof ResizeObserver !== 'undefined') {
      observer = new ResizeObserver(fitChips);
      observer.observe(host);
      observer.observe(measure);
    }
  },
  { flush: 'post' },
);
watch(selectedOptions, fitChips, { flush: 'post' });
onBeforeUnmount(() => observer?.disconnect());
const searchEnabled = computed(() =>
  props.searchable === 'auto' ? flatten(props.options).length > 8 : props.searchable,
);
function choose(item: MenuItem): void {
  const value = flatten(props.options).find((option) => option.value === item.id)?.value;
  if (value === undefined) return;
  model.value = props.multiple
    ? selected.value.includes(value)
      ? selected.value.filter((item) => item !== value)
      : [...selected.value, value]
    : value;
}
function hoverOption(item: MenuItem | null): void {
  const value = item
    ? flatten(props.options).find((option) => option.value === item.id)?.value
    : null;
  emit('option-hover', value ?? null);
}
function clearSelection(): void {
  trigger.value?.focus({ preventScroll: true });
  model.value = (props.multiple ? [] : '') as Value | Value[];
}
function toggle(event: MouseEvent): void {
  const button = trigger.value;
  // A label forwards the original pointer position, including its empty area.
  // Only the button or the rendered label text should activate the field.
  if (event.detail > 0 && button) {
    const containsPoint = ({ left, right, top, bottom }: DOMRect) =>
      event.clientX >= left &&
      event.clientX < right &&
      event.clientY >= top &&
      event.clientY < bottom;
    if (!containsPoint(button.getBoundingClientRect())) {
      const range = button.ownerDocument.createRange();
      const onLabelText = Array.from(button.labels ?? []).some((label) => {
        range.selectNodeContents(label);
        return Array.from(range.getClientRects()).some(containsPoint);
      });
      if (!onLabelText) return;
    }
  }
  initialFocus.value = 'selected';
  open.value = !open.value;
}
function keydown(event: KeyboardEvent): void {
  if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault();
    initialFocus.value = event.key === 'ArrowUp' ? 'last' : 'first';
    open.value = true;
  }
}
watch(
  () => props.disabled,
  (value) => {
    if (value) open.value = false;
  },
);
</script>

<template>
  <div
    class="app-dropdown"
    :class="{
      'app-dropdown--invalid': invalid,
      'app-dropdown--s': size === 's',
      'app-dropdown--m': size === 'm',
      'app-dropdown--l': size === 'l',
      'app-dropdown--fit-content': fit === 'content',
      'app-dropdown--compact-digits': compactDigits > 0,
      'app-dropdown--with-label': showLabel,
    }"
    :style="compactDigits ? { '--app-dropdown-digit-width': `${compactDigits}ch` } : undefined"
  >
    <label
      v-if="showLabel"
      :id="`${fieldId}-label`"
      :for="fieldId"
      class="app-dropdown__label"
    >
      {{ label }}
    </label>
    <span
      v-else
      :id="`${fieldId}-label`"
      class="visually-hidden"
    >
      {{ label }}
    </span>
    <div
      ref="control"
      class="app-dropdown__control"
    >
      <AppButton
        v-if="triggerIcon"
        :id="fieldId"
        ref="iconButton"
        v-bind="$attrs"
        data-dropdown-trigger
        :icon="triggerIcon"
        :label="label"
        :size="size"
        variant="secondary"
        :disabled="disabled"
        :aria-description="tooltip || text"
        :aria-haspopup="menu?.isModal ? 'dialog' : 'menu'"
        :aria-expanded="open"
        :aria-controls="open ? fieldId + (menu?.isModal ? '-menu-dialog' : '-menu') : undefined"
        @click="toggle"
        @keydown="keydown"
      />
      <button
        v-else
        :id="fieldId"
        v-tooltip="open ? undefined : tooltip"
        ref="button"
        v-bind="$attrs"
        type="button"
        class="app-dropdown__trigger"
        data-dropdown-trigger
        :disabled="disabled"
        aria-haspopup="menu"
        :aria-expanded="open"
        :aria-controls="open ? `${fieldId}-menu` : undefined"
        :aria-labelledby="`${fieldId}-label ${fieldId}-value`"
        :aria-invalid="invalid || undefined"
        @click="toggle"
        @keydown="keydown"
      >
        <span
          :id="`${fieldId}-value`"
          class="app-dropdown__value"
          :class="{
            'app-dropdown__value--empty': !text,
            'app-dropdown__value--multiple': multiple,
          }"
          :title="!tooltip && !$slots.summary && text ? text : undefined"
        >
          <slot
            v-if="multiple && $slots.summary"
            name="summary"
            :options="selectedOptions"
          />
          <template v-else-if="multiple && selected.length > 0">
            <span
              ref="chips"
              class="app-dropdown__chips"
              aria-hidden="true"
            >
              <span
                v-for="option in visibleSelected"
                :key="option.value"
                class="app-dropdown__chip"
              >
                {{ option.label }}
              </span>
              <span
                v-if="hiddenSelectedCount > 0"
                class="app-dropdown__chip app-dropdown__chip--more"
              >
                +{{ hiddenSelectedCount }}
              </span>
              <span
                ref="measurements"
                class="app-dropdown__measure"
              >
                <span
                  v-for="option in selectedOptions"
                  :key="option.value"
                  class="app-dropdown__chip"
                  data-chip-measure
                >
                  {{ option.label }}
                </span>
                <span
                  v-for="digits in badgeDigits"
                  :key="digits"
                  class="app-dropdown__chip app-dropdown__chip--more"
                  data-badge-measure
                >
                  {{ '+' + '9'.repeat(digits) }}
                </span>
              </span>
            </span>
            <span class="visually-hidden">{{ text }}</span>
          </template>
          <template v-else-if="!multiple && selectedOptions[0] && $slots.value">
            <span class="visually-hidden">{{ text }}</span>
            <span aria-hidden="true">
              <slot
                name="value"
                :option="selectedOptions[0]"
              />
            </span>
          </template>
          <template v-else>
            <span
              v-if="selectedOptions[0] && $slots['option-leading']"
              class="app-dropdown__value-leading"
            >
              <slot
                name="option-leading"
                :value="selectedOptions[0].value"
              />
            </span>
            <span>{{ text || placeholder || $t('menus.choose') }}</span>
          </template>
        </span>
        <ChevronDown
          class="app-dropdown__chevron"
          size="var(--icon-control)"
          aria-hidden="true"
        />
      </button>
      <AppIconButton
        v-if="clearable && selected.some(Boolean)"
        class="app-dropdown__clear"
        variant="secondary"
        :size="size"
        :disabled="disabled"
        :label="$t('menus.clearSelection')"
        @click="clearSelection"
      >
        <X
          size="var(--icon-s)"
          aria-hidden="true"
        />
      </AppIconButton>
    </div>
    <AppMenu
      ref="menu"
      :context-menu="!!triggerIcon"
      :id="`${fieldId}-menu`"
      v-model="open"
      :anchor="trigger"
      :anchor-box="control"
      :minimum-width="compactDigits ? numericMenuMinimumWidth : MENU_PANEL_WIDTH"
      :items="items"
      :label="label"
      :searchable="searchEnabled"
      :search-max-length="searchMaxLength"
      :more="more"
      :close-on-select="!multiple"
      :initial-focus="initialFocus"
      :size="size === 'l' ? 'm' : size"
      :visible-rows="visibleRows"
      :preview-after-scroll="previewAfterScroll"
      @select="choose"
      @hover="hoverOption"
      @search="emit('search', $event)"
      @more="emit('more')"
    >
      <template
        v-if="$slots['option-leading']"
        #item-leading="{ item }"
      >
        <slot
          name="option-leading"
          :value="item.id"
        />
      </template>
      <template #footer><slot name="footer" /></template>
    </AppMenu>
  </div>
</template>

<style scoped>
.app-dropdown__value-leading {
  display: inline-flex;
  margin-inline-end: var(--space-6);
  vertical-align: middle;
}
.app-dropdown {
  --app-dropdown-digit-width: 0px;
  position: relative;
  display: flex;
  flex-direction: column;
  gap: var(--space-6);
  width: 100%;
  min-width: 0;
}
.app-dropdown__label {
  align-self: flex-start;
  max-width: 100%;
  overflow-wrap: anywhere;
  font-size: var(--type-body-medium-emphasis-size);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  color: var(--text-2);
  user-select: none;
  transition: var(--theme-transition);
}
.app-dropdown__control {
  position: relative;
  display: flex;
  align-items: stretch;
  gap: var(--space-4);
  width: 100%;
  min-width: 0;
}
.app-dropdown__trigger {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--gap-s);
  flex: 1 1 0;
  width: auto;
  min-width: 0;
  min-height: var(--control-size-m);
  box-sizing: border-box;
  padding: var(--pad-input-m-vertical) var(--pad-input-m-horizontal);
  border: var(--control-stroke) solid var(--border-strong);
  border-radius: var(--radius-control-m);
  background: var(--surface);
  color: var(--text-1);
  font: inherit;
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  text-align: left;
  cursor: pointer;
  transition: var(--theme-transition);
}
.app-dropdown--fit-content {
  width: max-content;
  max-width: 100%;
}
.app-dropdown--fit-content .app-dropdown__trigger {
  flex-basis: auto;
}
.app-dropdown--compact-digits .app-dropdown__value {
  min-inline-size: var(--app-dropdown-digit-width);
  font-variant-numeric: tabular-nums;
}
.app-dropdown__trigger[aria-expanded='true'] {
  border-color: var(--focus-border);
}
.app-dropdown__chevron {
  rotate: 0deg;
  transition:
    var(--theme-transition),
    rotate var(--motion-control-duration) var(--motion-ease);
}
.app-dropdown__trigger[aria-expanded='true'] .app-dropdown__chevron {
  rotate: 180deg;
}
.app-dropdown__trigger:hover:not(:disabled) {
  background: var(--surface-hover);
}
.app-dropdown__trigger:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}
.app-dropdown--invalid .app-dropdown__trigger {
  border-color: var(--danger);
  transition: var(--theme-transition);
}
.app-dropdown__value {
  flex: 1 1 auto;
  min-width: 0;
  overflow-wrap: break-word;
}
.app-dropdown__value--multiple {
  display: flex;
  align-items: center;
  flex: 1 1 auto;
}
.app-dropdown__value--empty {
  color: var(--text-2);
  transition: var(--theme-transition);
}
.app-dropdown__chips {
  position: relative;
  display: flex;
  align-items: center;
  gap: var(--space-4);
  flex: 1 1 auto;
  min-width: 0;
  overflow: hidden;
}
.app-dropdown__chip {
  display: inline-block;
  flex: 0 1 auto;
  min-width: 0;
  max-width: 100%;
  padding: var(--space-2) var(--space-6);
  border-radius: var(--radius-badge-pill);
  background: var(--accent-soft);
  color: var(--accent-text);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  transition: var(--theme-transition);
}
.app-dropdown__measure {
  position: absolute;
  inset-inline-start: 0;
  display: flex;
  width: max-content;
  visibility: hidden;
  pointer-events: none;
}
.app-dropdown__measure .app-dropdown__chip {
  flex: none;
}
.app-dropdown__chip--more {
  flex: 0 0 auto;
  font-variant-numeric: tabular-nums;
  background: var(--surface-hover);
  color: var(--text-2);
}
.app-dropdown__trigger svg {
  flex: 0 0 auto;
}
.app-dropdown--s .app-dropdown__trigger {
  min-height: var(--control-size-s);
  padding: var(--pad-input-s-vertical) var(--pad-input-s-horizontal);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
}
.app-dropdown--l .app-dropdown__trigger {
  min-height: var(--control-size-l);
  padding: var(--pad-input-l-vertical) var(--pad-input-l-horizontal);
  font-size: var(--type-body-large-size);
  font-weight: var(--type-body-large-weight);
  letter-spacing: var(--type-body-large-tracking);
  line-height: var(--type-body-large-line);
}
.app-dropdown__trigger:disabled {
  cursor: not-allowed;
  background: var(--disabled-surface);
  border-color: var(--disabled-border);
  color: var(--text-2);
}
</style>
