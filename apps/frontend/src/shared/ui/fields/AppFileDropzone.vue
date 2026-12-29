<script setup lang="ts">
import { computed, ref, useId } from 'vue';
import { Upload, X } from '@/shared/ui/icons';
import { i18n } from '@/shared/i18n';
import { formatPercent } from '@/shared/formatting/number';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppProgress from '@/shared/ui/feedback/AppProgress.vue';
import AppFilePreview from '@/shared/ui/media/AppFilePreview.vue';

const { locale } = i18n.global;

const props = withDefaults(
  defineProps<{
    modelValue?: File | File[] | null;
    accept?: string;
    multiple?: boolean;
    disabled?: boolean;
    busy?: boolean;
    progress?: number | null;
    statusText?: string;
    cancellable?: boolean;
    cancelLabel?: string;
    compact?: boolean;
    label?: string;
    hint?: string;
    error?: string;
    retryable?: boolean;
    retryLabel?: string;
    removable?: boolean;
  }>(),
  {
    modelValue: null,
    accept: '',
    multiple: false,
    disabled: false,
    busy: false,
    progress: null,
    statusText: '',
    cancellable: false,
    cancelLabel: '',
    compact: false,
    label: '',
    hint: '',
    error: '',
    retryable: false,
    retryLabel: '',
    removable: true,
  },
);

const emit = defineEmits<{
  'update:modelValue': [value: File | File[] | null];
  select: [files: File[]];
  clear: [];
  cancel: [];
  retry: [];
}>();

function t(key: string, params?: Record<string, unknown>): string {
  return params ? String(i18n.global.t(key, params)) : String(i18n.global.t(key));
}
const inputId = useId();
const inputEl = ref<HTMLInputElement | null>(null);
const zone = ref<HTMLButtonElement | null>(null);
const dragging = ref(false);
let dragDepth = 0;

const selectedFiles = computed<File[]>(() => {
  if (!props.modelValue) return [];
  return Array.isArray(props.modelValue) ? props.modelValue : [props.modelValue];
});

const normalizedProgress = computed<number | null>(() => {
  if (props.progress == null || !Number.isFinite(props.progress)) return null;
  return Math.max(0, Math.min(100, Math.round(props.progress)));
});

const showProgress = computed(() => props.busy || normalizedProgress.value !== null);

const helperText = computed(() => {
  if (props.hint) return props.hint;
  if (props.accept) {
    const shortAccept = props.accept
      .split(',')
      .map((item) =>
        item
          .trim()
          .replace(/^[a-z]+\//i, '')
          .replace(/^\./, '')
          .toUpperCase(),
      )
      .filter(Boolean)
      .slice(0, 5)
      .join(', ');
    if (shortAccept) return t('fileDropzone.hint', { accept: shortAccept });
  }
  return '';
});

defineExpose({ openPicker });

function openPicker(): void {
  if (props.disabled || props.busy) return;
  inputEl.value?.click();
}

function handleFiles(fileList: FileList | null): void {
  if (!fileList || fileList.length === 0 || props.disabled || props.busy) return;
  const first = fileList[0];
  const files: File[] = props.multiple ? Array.from(fileList) : first ? [first] : [];
  if (files.length === 0) return;
  const nextValue: File | File[] | null = props.multiple ? files : (files[0] ?? null);
  emit('update:modelValue', nextValue);
  emit('select', files);
  if (inputEl.value) {
    inputEl.value.value = '';
  }
}

function onInputChange(event: Event): void {
  handleFiles((event.target as HTMLInputElement).files);
}

function onDragEnter(event: DragEvent): void {
  if (props.disabled || props.busy) return;
  event.preventDefault();
  dragDepth += 1;
  dragging.value = true;
}

function onDragOver(event: DragEvent): void {
  event.preventDefault();
  if (event.dataTransfer) {
    event.dataTransfer.dropEffect = props.disabled || props.busy ? 'none' : 'copy';
  }
}

function onDragLeave(): void {
  dragDepth = Math.max(0, dragDepth - 1);
  if (dragDepth === 0) dragging.value = false;
}

function onDrop(event: DragEvent): void {
  event.preventDefault();
  dragDepth = 0;
  dragging.value = false;
  if (props.disabled || props.busy) return;
  handleFiles(event.dataTransfer?.files ?? null);
}

function removeFile(index: number): void {
  zone.value?.focus({ preventScroll: true });
  if (inputEl.value) inputEl.value.value = '';
  const remaining = selectedFiles.value.filter((_, position) => position !== index);
  emit('update:modelValue', props.multiple ? remaining : null);
  if (!remaining.length) emit('clear');
}
</script>

<template>
  <div
    class="app-dropzone"
    :class="{
      'app-dropzone--dragging': dragging,
      'app-dropzone--compact': compact,
      'app-dropzone--busy': busy,
      'app-dropzone--disabled': disabled,
      'app-dropzone--error': Boolean(error),
    }"
  >
    <label
      v-if="label"
      :for="inputId"
      class="app-dropzone__label"
    >
      {{ label }}
    </label>

    <input
      :id="inputId"
      ref="inputEl"
      type="file"
      class="app-dropzone__input"
      tabindex="-1"
      :accept="accept || undefined"
      :multiple="multiple"
      :disabled="disabled || busy"
      :aria-label="label || (multiple ? t('fileDropzone.titleMultiple') : t('fileDropzone.title'))"
      @change="onInputChange"
    />

    <button
      ref="zone"
      type="button"
      class="app-dropzone__zone"
      :aria-disabled="disabled || busy || undefined"
      @click="openPicker"
      @dragenter="onDragEnter"
      @dragover="onDragOver"
      @dragleave="onDragLeave"
      @drop="onDrop"
    >
      <span
        class="app-dropzone__icon"
        aria-hidden="true"
      >
        <Upload :size="compact ? 'var(--icon-control)' : 'var(--icon-brand)'" />
      </span>

      <span class="app-dropzone__copy">
        <span class="app-dropzone__title">
          {{ multiple ? t('fileDropzone.titleMultiple') : t('fileDropzone.title') }}
        </span>
        <span
          v-if="helperText"
          class="app-dropzone__hint"
        >
          {{ helperText }}
        </span>
      </span>

      <span
        v-if="removable && selectedFiles.length > 0 && !busy"
        class="app-dropzone__replace"
      >
        {{ t('fileDropzone.replace') }}
      </span>
    </button>

    <ul
      v-if="selectedFiles.length > 0"
      class="app-dropzone__files"
    >
      <li
        v-for="(file, idx) in selectedFiles"
        :key="`${file.name}-${file.size}-${idx}`"
        class="app-dropzone__file"
      >
        <AppFilePreview
          :name="file.name"
          :file="file"
        >
          <template
            v-if="removable && !busy && !disabled"
            #actions
          >
            <AppIconButton
              class="app-dropzone__clear"
              :label="t('fileDropzone.clearFile', { name: file.name })"
              size="s"
              variant="secondary"
              @click="removeFile(idx)"
            >
              <X size="var(--icon-s)" />
            </AppIconButton>
          </template>
        </AppFilePreview>
      </li>
    </ul>

    <div
      v-if="showProgress"
      class="app-dropzone__progress-wrap"
      aria-live="polite"
    >
      <div class="app-dropzone__progress-head">
        <span
          :id="`${inputId}-progress-label`"
          class="app-dropzone__progress-text"
        >
          {{ statusText || t('fileDropzone.uploading') }}
        </span>
        <span
          v-if="normalizedProgress !== null"
          class="app-dropzone__progress-pct"
        >
          {{ formatPercent(normalizedProgress, locale) }}
        </span>
        <button
          v-if="cancellable && busy"
          type="button"
          class="app-dropzone__cancel"
          @click.stop="emit('cancel')"
        >
          {{ cancelLabel || t('fileDropzone.cancelUpload') }}
        </button>
      </div>
      <AppProgress
        :label="statusText || t('fileDropzone.uploading')"
        :labelled-by="`${inputId}-progress-label`"
        :value="normalizedProgress"
        :indeterminate="normalizedProgress === null"
        size="s"
      />
    </div>

    <div
      v-if="error"
      class="app-dropzone__error-row"
    >
      <p
        class="app-dropzone__error"
        role="alert"
      >
        {{ error }}
      </p>
      <button
        v-if="retryable && !busy"
        type="button"
        class="app-dropzone__retry"
        @click="emit('retry')"
      >
        {{ retryLabel || t('common.retry') }}
      </button>
    </div>
  </div>
</template>

<style scoped>
.app-dropzone {
  display: grid;
  gap: var(--space-8);
  min-width: 0;
  width: 100%;
}

.app-dropzone__label {
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  color: var(--text-1);
}

.app-dropzone__input {
  position: absolute;
  width: var(--control-stroke);
  height: var(--control-stroke);
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
  border: 0;
}

.app-dropzone__zone {
  position: relative;
  display: flex;
  align-items: center;
  gap: var(--space-12);
  min-height: calc(var(--control-size-m) + var(--space-32));
  padding: var(--space-12) var(--space-16);
  border: calc(1.5 * var(--control-stroke)) dashed var(--border-strong);
  border-radius: var(--radius-control-m);
  background: var(--surface-2);
  color: var(--text-1);
  cursor: pointer;
  text-align: start;
  outline: none;
  transition: var(--theme-transition);
}

.app-dropzone--compact .app-dropzone__zone {
  min-height: calc(var(--control-size-s) + var(--space-20) + 2 * var(--control-stroke));
  padding: var(--space-10) var(--space-12);
  gap: var(--space-10);
}

.app-dropzone__zone:hover:not([aria-disabled='true']),
.app-dropzone--dragging .app-dropzone__zone {
  border-color: var(--accent);
  background: color-mix(in srgb, var(--accent) 8%, var(--surface-2));
}

.app-dropzone__zone:focus-visible {
  border-style: solid;
  border-color: var(--focus-border);
}

.app-dropzone--error .app-dropzone__zone {
  border-color: var(--danger);
}

.app-dropzone--disabled .app-dropzone__zone,
.app-dropzone--busy .app-dropzone__zone {
  cursor: default;
  opacity: 0.72;
}

.app-dropzone__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  width: var(--control-size-m);
  height: var(--control-size-m);
  border-radius: var(--radius-control-s);
  background: color-mix(in srgb, var(--accent) 12%, transparent);
  color: var(--accent-text);
  transition: var(--theme-transition);
}

.app-dropzone--compact .app-dropzone__icon {
  width: var(--control-size-s);
  height: var(--control-size-s);
}

.app-dropzone--dragging .app-dropzone__icon {
  background: var(--accent);
  color: var(--on-accent);
}

.app-dropzone__copy {
  display: grid;
  gap: var(--space-2);
  min-width: 0;
  flex: 1;
}

.app-dropzone__title {
  font-size: var(--type-body-medium-emphasis-size);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  color: var(--text-1);
  overflow-wrap: anywhere;
}

.app-dropzone__hint {
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  color: var(--text-2);
  overflow-wrap: anywhere;
}

.app-dropzone__replace {
  flex-shrink: 0;
  padding: var(--space-4) var(--space-10);
  border-radius: var(--radius-badge-pill);
  background: var(--surface);
  border: var(--control-stroke) solid var(--border);
  font-size: var(--type-link-small-size);
  line-height: var(--type-link-small-line);
  font-weight: var(--type-link-small-weight);
  color: var(--accent-text);
  white-space: nowrap;
}

.app-dropzone__files {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(100%, 7rem), 1fr));
  gap: var(--space-8);
  list-style: none;
  margin: 0;
  padding: 0;
}

.app-dropzone__file {
  min-width: 0;
}

.app-dropzone__progress-wrap {
  display: grid;
  gap: var(--space-6);
  padding: var(--space-8) var(--space-12);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-control-s);
  background: var(--surface);
}

.app-dropzone__progress-head {
  display: flex;
  align-items: center;
  gap: var(--space-8);
}

.app-dropzone__progress-text {
  flex: 1;
  min-width: 0;
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  color: var(--text-2);
}

.app-dropzone__progress-pct {
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  color: var(--accent-text);
  font-variant-numeric: tabular-nums;
}

.app-dropzone__cancel {
  border: var(--control-stroke) solid var(--border);
  background: transparent;
  color: var(--danger-text);
  border-radius: var(--radius-control-s);
  padding: var(--space-2) var(--space-8);
  font-size: var(--type-button-s-size);
  line-height: var(--type-button-s-line);
  font-weight: var(--type-button-s-weight);
  cursor: pointer;
  transition: var(--theme-transition);
}

.app-dropzone__error-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-8);
}

.app-dropzone__error {
  margin: 0;
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  color: var(--danger-text);
  overflow-wrap: anywhere;
}

.app-dropzone__retry {
  border: var(--control-stroke) solid var(--border);
  background: var(--surface);
  color: var(--text-1);
  border-radius: var(--radius-control-s);
  padding: var(--space-2) var(--space-8);
  font-size: var(--type-button-s-size);
  line-height: var(--type-button-s-line);
  font-weight: var(--type-button-s-weight);
  cursor: pointer;
  transition: var(--theme-transition);
}

.app-dropzone__retry:hover {
  background: var(--surface-hover);
}

@media (pointer: coarse) {
  .app-dropzone__cancel,
  .app-dropzone__retry {
    min-height: var(--control-size-m);
  }
}
</style>
