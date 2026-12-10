<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { TEXT_LIMITS } from '@/shared/validation/textLimits';
import { actT } from '../activityI18n';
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
    <div class="uact-arena__group">
      <button
        v-for="sub in ['time', 'words', 'quote', 'zen', 'custom'] as const"
        :key="sub"
        type="button"
        class="uact-arena__pill"
        :class="{ 'uact-arena__pill--active': props.config.submode === sub }"
        @click="emit('update-config', { submode: sub })"
      >
        {{
          actT(
            sub === 'time'
              ? 'typingSubmodeTime'
              : sub === 'words'
                ? 'typingSubmodeWords'
                : sub === 'quote'
                  ? 'typingSubmodeQuote'
                  : sub === 'zen'
                    ? 'typingSubmodeZen'
                    : 'typingSubmodeCustom',
          )
        }}
      </button>
    </div>

    <div
      v-if="props.config.submode === 'time'"
      class="uact-arena__group"
    >
      <button
        v-for="sec in [15, 30, 60, 120]"
        :key="sec"
        type="button"
        class="uact-arena__pill"
        :class="{ 'uact-arena__pill--active': props.config.timeLimitSeconds === sec }"
        @click="emit('update-config', { timeLimitSeconds: sec })"
      >
        {{ sec }}s
      </button>
    </div>

    <div
      v-else-if="props.config.submode === 'words'"
      class="uact-arena__group"
    >
      <button
        v-for="wc in [10, 25, 50, 100]"
        :key="wc"
        type="button"
        class="uact-arena__pill"
        :class="{ 'uact-arena__pill--active': props.config.wordCount === wc }"
        @click="emit('update-config', { wordCount: wc })"
      >
        {{ wc }}
      </button>
    </div>

    <div
      v-if="props.config.submode === 'time' || props.config.submode === 'words'"
      class="uact-arena__group"
    >
      <button
        type="button"
        class="uact-arena__pill"
        :class="{ 'uact-arena__pill--active': props.config.punctuation }"
        @click="emit('update-config', { punctuation: !props.config.punctuation })"
      >
        {{ actT('typingPunctuation') }}
      </button>
      <button
        type="button"
        class="uact-arena__pill"
        :class="{ 'uact-arena__pill--active': props.config.numbers }"
        @click="emit('update-config', { numbers: !props.config.numbers })"
      >
        {{ actT('typingNumbers') }}
      </button>
      <button
        v-for="diff in [1, 2, 3] as const"
        :key="diff"
        type="button"
        class="uact-arena__pill"
        :class="{ 'uact-arena__pill--active': props.config.difficulty === diff }"
        @click="emit('update-config', { difficulty: diff })"
      >
        L{{ diff }}
      </button>
    </div>

    <div class="uact-arena__group">
      <button
        v-for="lang in ['en', 'ru'] as const"
        :key="lang"
        type="button"
        class="uact-arena__pill"
        :class="{ 'uact-arena__pill--active': props.config.language === lang }"
        @click="emit('update-config', { language: lang })"
      >
        {{ lang.toUpperCase() }}
      </button>
      <button
        type="button"
        class="uact-arena__pill"
        :class="{ 'uact-arena__pill--active': props.zenFocusMode }"
        @click="emit('toggle-focus')"
      >
        {{ actT('typingFocusMode') }}
      </button>
    </div>
  </div>

  <div
    v-else
    class="uact-arena__assigned-banner"
  >
    <AppBadge variant="primary">{{ actT('typingAssignedLocked') }}</AppBadge>
    <span>
      {{ props.language.toUpperCase() }} ·
      {{ props.timeLimitSeconds > 0 ? `${props.timeLimitSeconds}s` : `${props.config.wordCount}w` }}
    </span>
  </div>

  <div
    v-if="props.showCustomEditor && !props.assigned"
    class="uact-arena__custom-box"
  >
    <textarea
      v-model="customTextDraft"
      class="uact-arena__custom-input"
      rows="3"
      :maxlength="TEXT_LIMITS.multiline"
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
  padding-right: var(--space-10);
  border-right: 1px solid var(--border);
}

.uact-arena__group:last-child {
  border-right: none;
  padding-right: 0;
}

.uact-arena__pill {
  border: 1px solid transparent;
  background: transparent;
  color: var(--text-2);
  padding: var(--space-4) var(--space-10);
  border-radius: var(--radius-control-s);
  font-size: var(--type-body-medium-emphasis-size);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  cursor: pointer;
  transition: var(--theme-transition);
}

.uact-arena__pill:hover {
  color: var(--text-1);
  background: var(--bg);
}

.uact-arena__pill--active {
  color: var(--accent);
  background: var(--bg);
  border-color: var(--accent-text);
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
  width: 100%;
  padding: var(--space-10) var(--space-12);
  border-radius: var(--radius-control-m);
  border: 1px solid var(--border);
  background: var(--bg);
  color: var(--text-1);
  font-family: var(--font-mono);
}
</style>
