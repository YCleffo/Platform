<script setup lang="ts">
import { computed, useId } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppRadioGroup from '@/shared/ui/fields/AppRadioGroup.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import { useMediaQuery } from '@/shared/composables/useMediaQuery';
import { actT, typingPracticeModeLabel } from '../activityI18n';
import { isTypingSubmode, typingPracticeModes, type TypingPracticeMode } from '../typingModes';
import type { TypingArenaConfig, TypingLanguage } from './typingEngine';

const props = defineProps<{
  config: TypingArenaConfig;
  assigned: boolean;
  language: TypingLanguage;
  timeLimitSeconds: number;
  zenFocusMode: boolean;
  dimmed: boolean;
  showCustomEditor: boolean;
}>();

const customTextDraft = defineModel<string>('customTextDraft', { required: true });
const toolbarId = useId();
const compact = useMediaQuery('(max-width: 1023px)');
const practiceMode = computed<TypingPracticeMode>(() =>
  ['keys', 'python', 'js', 'code'].includes(props.config.mode)
    ? (props.config.mode as TypingPracticeMode)
    : props.config.submode,
);
const isCode = computed(() => ['python', 'js', 'code'].includes(practiceMode.value));
const wordPractice = computed(() => ['time', 'words'].includes(practiceMode.value));
const modes = computed(() => {
  const options: TypingPracticeMode[] = [...typingPracticeModes];
  if (practiceMode.value === 'code') options.splice(options.indexOf('custom'), 0, 'code');
  return options.map((value) => ({
    value,
    label: typingPracticeModeLabel(value),
  }));
});
const timeLimits = computed(() =>
  [15, 30, 60, 120].map((value) => ({
    value: String(value),
    label: duration(value),
  })),
);
const wordCounts = [10, 25, 30, 50, 100].map((value) => ({
  value: String(value),
  label: String(value),
}));
const languages = ['en', 'ru'].map((value) => ({ value, label: value.toUpperCase() }));
const duration = (value: number) => `${value} ${actT('typingSeconds')}`;

const emit = defineEmits<{
  'update-config': [patch: Partial<TypingArenaConfig>];
  'apply-custom': [];
  'toggle-focus': [];
}>();

function selectMode(value: string): void {
  if (value === 'keys' || value === 'python' || value === 'js' || value === 'code') {
    emit('update-config', {
      mode: value,
      submode: 'words',
      language: value === 'keys' ? props.config.language : 'en',
    });
  } else if (isTypingSubmode(value)) {
    emit('update-config', { submode: value, mode: value === 'time' ? 'words' : value });
  }
}
</script>

<template>
  <div
    v-if="!props.assigned"
    class="uact-arena__toolbar"
    :class="{ 'uact-arena__toolbar--dimmed': props.dimmed }"
  >
    <AppTabs
      v-if="!compact"
      class="uact-arena__modes"
      data-typing-selection="mode"
      :label="actT('typingPracticeMode')"
      :model-value="practiceMode"
      :items="modes"
      size="s"
      scrollable
      @update:model-value="selectMode"
    />
    <div
      v-else
      class="uact-arena__mode-picker"
      data-typing-selection="mode"
    >
      <AppDropdown
        :id="`${toolbarId}-mode`"
        :label="actT('typingPracticeMode')"
        :model-value="practiceMode"
        :options="modes"
        :searchable="false"
        size="s"
        show-label
        @update:model-value="selectMode(String($event))"
      />
    </div>
    <AppRadioGroup
      v-if="practiceMode === 'time'"
      data-typing-selection="time"
      :name="`${toolbarId}-time`"
      :label="actT('typingTime')"
      :model-value="String(props.config.timeLimitSeconds)"
      :options="timeLimits"
      variant="segmented"
      hide-label
      @update:model-value="emit('update-config', { timeLimitSeconds: Number($event) })"
    />
    <AppRadioGroup
      v-else-if="practiceMode === 'words'"
      data-typing-selection="words"
      :name="`${toolbarId}-words`"
      :label="actT('typingWords')"
      :model-value="String(props.config.wordCount)"
      :options="wordCounts"
      variant="segmented"
      hide-label
      @update:model-value="emit('update-config', { wordCount: Number($event) })"
    />

    <div
      v-if="wordPractice || practiceMode === 'keys' || isCode || practiceMode === 'quote'"
      class="app-inline-actions"
    >
      <AppButton
        v-if="wordPractice"
        size="s"
        variant="secondary"
        :aria-pressed="props.config.punctuation"
        @click="emit('update-config', { punctuation: !props.config.punctuation })"
      >
        {{ actT('typingPunctuation') }}
      </AppButton>
      <AppButton
        v-if="wordPractice"
        size="s"
        variant="secondary"
        :aria-pressed="props.config.numbers"
        @click="emit('update-config', { numbers: !props.config.numbers })"
      >
        {{ actT('typingNumbers') }}
      </AppButton>
      <AppButton
        v-for="diff in [1, 2, 3] as const"
        :key="diff"
        size="s"
        variant="secondary"
        :aria-pressed="props.config.difficulty === diff"
        @click="emit('update-config', { difficulty: diff })"
      >
        {{ actT('typingLevelNumber', { level: diff }) }}
      </AppButton>
    </div>

    <AppRadioGroup
      v-if="!isCode"
      data-typing-selection="language"
      :name="`${toolbarId}-language`"
      :label="actT('typingPracticeLanguage')"
      :model-value="props.config.language"
      :options="languages"
      variant="segmented"
      hide-label
      @update:model-value="emit('update-config', { language: $event as TypingLanguage })"
    />
    <AppButton
      size="s"
      variant="secondary"
      :aria-pressed="props.zenFocusMode"
      @click="emit('toggle-focus')"
    >
      {{ actT('typingFocusMode') }}
    </AppButton>
    <slot name="actions" />
  </div>

  <div
    v-else
    class="uact-arena__assigned-banner"
  >
    <AppBadge variant="primary">{{ actT('typingAssignedLocked') }}</AppBadge>
    <span>
      {{ props.language.toUpperCase() }} ·
      {{ typingPracticeModeLabel(props.config.mode, props.config.submode) }} ·
      {{
        props.timeLimitSeconds > 0
          ? duration(props.timeLimitSeconds)
          : practiceMode === 'words'
            ? `${actT('typingWords')} ${props.config.wordCount}`
            : ''
      }}
    </span>
    <slot name="actions" />
  </div>

  <div
    v-if="props.showCustomEditor && !props.assigned"
    class="uact-arena__custom-box"
  >
    <AppInput
      :id="`${toolbarId}-custom-text`"
      v-model="customTextDraft"
      class="uact-arena__custom-input"
      multiline
      :label="actT('typingSubmodeCustom')"
      :placeholder="actT('typingCustomTextPlaceholder')"
    />
    <AppButton
      size="s"
      variant="primary"
      @click="emit('apply-custom')"
    >
      {{ actT('typingApplyCustomText') }}
    </AppButton>
  </div>
</template>

<style scoped>
.uact-arena__toolbar {
  display: flex;
  flex-wrap: wrap;
  min-inline-size: 0;
  gap: var(--space-10);
  padding: var(--space-10) var(--space-12);
  border-radius: var(--radius-control-m);
  background: var(--surface);
  border: var(--control-stroke) solid var(--border);
  align-items: center;
  transition:
    var(--theme-transition),
    filter var(--motion-control-duration) var(--motion-ease);
}

.uact-arena__toolbar--dimmed:not(:hover):not(:focus-within) {
  background: var(--bg);
  border-color: transparent;
  filter: grayscale(1);
}

.uact-arena__modes {
  inline-size: 100%;
}
.uact-arena__mode-picker {
  flex: 1 1 100%;
  min-inline-size: 0;
}

.uact-arena__toolbar > fieldset {
  min-inline-size: 0;
  max-inline-size: 100%;
}

.uact-arena__assigned-banner {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-12);
  padding: var(--space-10) var(--space-12);
  border-radius: var(--radius-control-m);
  background: var(--surface);
  border: var(--control-stroke) solid var(--border);
  color: var(--text-2);
  font-size: var(--type-body-large-size);
  font-weight: var(--type-body-large-weight);
  line-height: var(--type-body-large-line);
}

.uact-arena__custom-box {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
  align-items: flex-start;
}

.uact-arena__custom-input {
  inline-size: 100%;
}
</style>
