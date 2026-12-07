<script setup lang="ts">
import { Clock, Command, Moon, Sun } from '@/shared/ui/icons';

defineProps<{
  isDark: boolean;
  localeLabel: string;
  showWorkspaceActions: boolean;
}>();

const emit = defineEmits<{
  'toggle-theme': [];
  'toggle-locale': [];
  'command-palette': [];
  operations: [];
}>();
</script>

<template>
  <div class="mobile-menu__section">
    <p class="mobile-menu__section-title">{{ $t('nav.preferences') }}</p>
    <div class="mobile-menu__quick">
      <button
        type="button"
        class="mobile-menu__quick-button"
        @click="emit('toggle-theme')"
      >
        <span
          class="mobile-menu__quick-icon"
          aria-hidden="true"
        >
          <Sun
            v-if="isDark"
            :size="18"
          />
          <Moon
            v-else
            :size="18"
          />
        </span>
        <span class="mobile-menu__quick-text">
          {{ isDark ? $t('theme.light') : $t('theme.dark') }}
        </span>
      </button>

      <button
        type="button"
        class="mobile-menu__quick-button"
        @click="emit('toggle-locale')"
      >
        <span class="mobile-menu__locale-tag">{{ localeLabel }}</span>
        <span class="mobile-menu__quick-text">{{ $t('theme.shortLocale') }}</span>
      </button>

      <button
        v-if="showWorkspaceActions"
        type="button"
        class="mobile-menu__quick-button"
        :aria-label="$t('nav.commandPalette')"
        @click="emit('command-palette')"
      >
        <span
          class="mobile-menu__quick-icon"
          aria-hidden="true"
        >
          <Command :size="18" />
        </span>
        <span class="mobile-menu__quick-text">{{ $t('nav.commandPalette') }}</span>
      </button>

      <button
        v-if="showWorkspaceActions"
        type="button"
        class="mobile-menu__quick-button"
        :aria-label="$t('nav.operations')"
        @click="emit('operations')"
      >
        <span
          class="mobile-menu__quick-icon"
          aria-hidden="true"
        >
          <Clock :size="18" />
        </span>
        <span class="mobile-menu__quick-text">{{ $t('nav.operations') }}</span>
      </button>
    </div>
  </div>
</template>

<style scoped>
.mobile-menu__section {
  display: flex;
  flex-direction: column;
  gap: var(--space-6);
}

.mobile-menu__section-title {
  padding: 0 var(--space-4);
  margin: 0;
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: var(--text-3);
}

.mobile-menu__quick {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-10);
}

.mobile-menu__quick-button {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: var(--space-8);
  min-height: 48px;
  padding: var(--space-8) var(--space-12);
  border: 1px solid var(--border);
  border-radius: var(--radius-card-s);
  background: var(--surface);
  color: var(--text-1);
  font-size: var(--type-body-small-emphasis-size);
  font-weight: var(--type-body-small-emphasis-weight);
  line-height: var(--type-body-small-emphasis-line);
  letter-spacing: var(--type-body-small-emphasis-tracking);
  cursor: pointer;
  box-shadow: var(--shadow-soft);
  transition:
    var(--theme-transition),
    background-color var(--motion-fast-duration) var(--motion-ease),
    border-color var(--motion-fast-duration) var(--motion-ease);
}

.mobile-menu__quick-button:hover {
  background: var(--surface-hover);
  border-color: var(--border-strong);
}

.mobile-menu__quick-button:active {
  opacity: 0.85;
}

.mobile-menu__quick-text {
  min-width: 0;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.mobile-menu__quick-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  color: var(--accent);
}

.mobile-menu__locale-tag {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  padding: var(--space-2) var(--space-6);
  border-radius: var(--radius-control-s);
  background: var(--accent-soft);
  color: var(--accent-text);
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
  letter-spacing: 0.04em;
}
</style>
