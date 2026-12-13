<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AppInput from './AppInput.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { Search, X } from '@/shared/ui/icons';
import { useHeaderSearch, type HeaderSearchField } from '@/shared/navigation/headerSearch';

defineOptions({ inheritAttrs: false });

const props = withDefaults(
  defineProps<{
    id: string;
    label: string;
    modelValue: string;
    placeholder?: string;
    showLabel?: boolean;
    size?: 's' | 'm' | 'l';
    /** Keep more room for text by using the browser's clear affordance. */
    compact?: boolean;
    disabled?: boolean;
    loading?: boolean;
    submitLabel?: string;
    headerSearch?: 'local' | 'global';
  }>(),
  {
    placeholder: undefined,
    showLabel: false,
    compact: false,
    disabled: false,
    loading: false,
  },
);

const emit = defineEmits<{
  'update:modelValue': [value: string];
  clear: [];
  submit: [];
}>();

const { t } = useI18n();
const field = ref<InstanceType<typeof AppInput> | null>(null);
const shellSearch = useHeaderSearch();
const entry: HeaderSearchField = {
  get mode() {
    return props.headerSearch ?? 'local';
  },
  query: () => props.modelValue,
  focus: (preventScroll = true) => field.value?.focus({ preventScroll }),
  clear: () => {
    emit('update:modelValue', '');
    emit('clear');
  },
};
const inHeader = computed(() =>
  Boolean(props.headerSearch && shellSearch?.usesPanel(props.headerSearch)),
);
const target = computed(() => shellSearch?.target.value ?? 'body');
const visible = computed(() => !inHeader.value || shellSearch?.field.value === entry);
watch(
  () => props.headerSearch,
  (mode, _previous, onCleanup) => {
    if (mode && shellSearch) onCleanup(shellSearch.register(entry));
  },
  { immediate: true },
);
defineExpose({
  focus: () => (props.headerSearch && shellSearch ? shellSearch.open() : entry.focus()),
});

function onInput(value: string | number): void {
  emit('update:modelValue', value === undefined || value === null ? '' : String(value));
}

function clear(): void {
  entry.focus();
  entry.clear();
}
</script>

<template>
  <Teleport
    v-if="visible && (!inHeader || shellSearch?.target.value)"
    :to="target"
    :disabled="!inHeader"
  >
    <AppInput
      v-bind="$attrs"
      ref="field"
      :id="id"
      :model-value="modelValue"
      :label="label"
      :placeholder="placeholder ?? label"
      type="search"
      data-app-search-context
      :size="compact && !inHeader ? 's' : size"
      :disabled="disabled"
      :hide-label="!showLabel"
      @update:model-value="onInput"
      @keydown.enter="!$event.defaultPrevented && !$event.isComposing && emit('submit')"
    >
      <template
        v-if="inHeader || !compact || !modelValue"
        #leading
      >
        <AppIconButton
          v-if="submitLabel"
          :label="submitLabel"
          size="s"
          :disabled="disabled || loading"
          @click="emit('submit')"
        >
          <Search
            size="var(--icon-s)"
            aria-hidden="true"
          />
        </AppIconButton>
        <Search
          v-else
          size="var(--icon-s)"
          aria-hidden="true"
        />
      </template>
      <template
        v-if="inHeader ? headerSearch === 'global' : !compact"
        #trailing
      >
        <AppIconButton
          v-if="modelValue && !disabled && !loading"
          :label="t('common.clear')"
          size="s"
          @click.stop="clear"
        >
          <X
            size="var(--icon-s)"
            aria-hidden="true"
          />
        </AppIconButton>
      </template>
    </AppInput>
  </Teleport>
</template>
