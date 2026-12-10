<script setup lang="ts">
import { computed, useId } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppRadioGroup from '@/shared/ui/fields/AppRadioGroup.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import { actT, typingSubmodeLabel } from '../activityI18n';
import type { TypingArenaConfig, TypingLanguage, TypingSubmode } from './typingEngine';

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
const modes = computed(() =>
  (['time', 'words', 'quote', 'zen', 'custom'] as const).map((value) => ({
    value,
    label: typingSubmodeLabel(value),
  })),
);
const timeLimits = computed(() =>
  [15, 30, 60, 120].map((value) => ({
    value: String(value),
    label: duration(value),
  })),
);
const wordCounts = [10, 25, 50, 100].map((value) => ({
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
</script>

<template>
  <div
    v-if="!props.assigned"
    class="uact-arena__toolbar"
    :class="{ 'uact-arena__toolbar--dimmed': props.dimmed }"
  >
    <AppTabs
      class="uact-arena__modes"
      data-typing-selection="mode"
      :label="actT('typingPracticeMode')"
      :model-value="props.config.submode"
      :items="modes"
      size="s"
      scrollable
      @update:model-value="emit('update-config', { submode: $event as TypingSubmode })"
    />
    <AppRadioGroup
      v-if="props.config.submode === 'time'"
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
      v-else-if="props.config.submode === 'words'"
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
      v-if="props.config.submode === 'time' || props.config.submode === 'words'"
      class="uact-arena__group"
    >
      <AppButton
        size="s"
        variant="secondary"
        :aria-pressed="props.config.punctuation"
        @click="emit('update-config', { punctuation: !props.config.punctuation })"
      >
        {{ actT('typingPunctuation') }}
      </AppButton>
      <AppButton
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
        {{ actT('typingLevelNumber').replace('{level}', String(diff)) }}
      </AppButton>
    </div>

    <AppRadioGroup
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
  </div>

  <div
    v-else
    class="uact-arena__assigned-banner"
  >
    <AppBadge variant="primary">{{ actT('typingAssignedLocked') }}</AppBadge>
    <span>
      {{ props.language.toUpperCase() }} ·
      {{
        props.timeLimitSeconds > 0
          ? duration(props.timeLimitSeconds)
          : `${actT('typingWords')} ${props.config.wordCount}`
      }}
    </span>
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
  border: 1px solid var(--border);
  align-items: center;
}

.uact-arena__toolbar--dimmed {
  opacity: 0.25;
  transition:
    var(--theme-transition),
    opacity var(--motion-control-duration) var(--motion-ease);
}

.uact-arena__group {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-4);
}

.uact-arena__modes {
  inline-size: 100%;
}

.uact-arena__toolbar > fieldset {
  min-inline-size: 0;
  max-inline-size: 100%;
}

.uact-arena__assigned-banner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-12);
  padding: var(--space-10) var(--space-12);
  border-radius: var(--radius-control-m);
  background: var(--surface);
  border: 1px solid var(--border);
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
