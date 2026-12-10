<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAppearance } from '@/app/appearance';
import { useToast } from '@/shared/composables/useToast';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppSettingsRow from '@/shared/ui/settings/AppSettingsRow.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import {
  resetShortcut,
  setShortcut,
  shortcutActions,
  shortcutAria,
  shortcutConflict,
  shortcutFromEvent,
  shortcutLabel,
  shortcutOverrides,
  type ShortcutAction,
} from '@/shared/navigation/shortcuts';

const { t } = useI18n();
const { appearance } = useAppearance();
const toast = useToast();
const capturing = ref<ShortcutAction | null>(null);
const recordingToast = ref<number>();
const error = ref('');
const errorAction = ref<ShortcutAction | null>(null);
const feedback = ref('');
const hasOverrides = computed(() => Object.keys(shortcutOverrides).length > 0);
const recordingMessage = computed(() =>
  [t('shortcuts.recording'), t('shortcuts.recordingCancel'), t('shortcuts.recordingLayout')].join(
    '\n',
  ),
);

watch(
  [capturing, () => appearance.shortcutRecordingHint, recordingMessage],
  ([action, enabled, message], _, cleanup) => {
    if (!action || !enabled) return;
    const id = toast.show(message, 'accent', 0);
    recordingToast.value = id;
    cleanup(() => {
      toast.dismiss(id);
      recordingToast.value = undefined;
    });
  },
  { flush: 'sync' },
);

watch(
  capturing,
  (action, _, cleanup) => {
    if (!action) return;
    const controller = new AbortController();
    const { signal } = controller;
    document.addEventListener(
      'pointerdown',
      (event) => {
        if (
          !(event.target instanceof Element) ||
          !event.target.closest('[data-shortcut-capture]')
        ) {
          stop();
        }
      },
      { capture: true, signal },
    );
    window.addEventListener('blur', stop, { signal });
    cleanup(() => controller.abort());
  },
  { flush: 'sync' },
);

function arm(action: ShortcutAction, event: MouseEvent): void {
  if (capturing.value === action) {
    stop();
    return;
  }
  if (event.currentTarget instanceof HTMLElement)
    event.currentTarget.focus({ preventScroll: true });
  capturing.value = action;
  errorAction.value = action;
  error.value = '';
  feedback.value = '';
}

function stop(): void {
  capturing.value = null;
  errorAction.value = null;
  error.value = '';
}

function record(action: ShortcutAction, event: KeyboardEvent): void {
  if (capturing.value !== action) return;
  if (event.key === 'Tab') return;
  event.preventDefault();
  event.stopPropagation();
  if (event.key === 'Escape') {
    stop();
    return;
  }
  if (
    event.repeat ||
    event.isComposing ||
    ['Control', 'Alt', 'AltGraph', 'Shift', 'Meta'].includes(event.key)
  )
    return;
  const binding = shortcutFromEvent(event);
  if (!binding) {
    error.value = t('shortcuts.invalid');
    return;
  }
  const conflict = shortcutConflict(action, binding);
  if (conflict) {
    error.value = t('shortcuts.conflict', { action: t(`shortcuts.${conflict}`) });
    return;
  }
  if (setShortcut(action, binding)) {
    stop();
    feedback.value = t('shortcuts.saved', {
      action: t(`shortcuts.${action}`),
      shortcut: shortcutLabel(action),
    });
  }
}

function restore(action?: ShortcutAction): void {
  stop();
  const conflict = resetShortcut(action);
  if (conflict) {
    errorAction.value = action ?? null;
    error.value = t('shortcuts.conflict', { action: t(`shortcuts.${conflict}`) });
    return;
  }
  feedback.value = t('shortcuts.restored');
  if (action) document.getElementById(`shortcut-${action}`)?.focus({ preventScroll: true });
  else document.getElementById('shortcut-spotlight')?.focus({ preventScroll: true });
}
</script>

<template>
  <AppSettingsSection
    :title="t('shortcuts.title')"
    :help="t('shortcuts.help')"
  >
    <AppSettingsRow
      v-for="action in shortcutActions"
      :key="action"
      :label="t(`shortcuts.${action}`)"
      :error="errorAction === action ? error : undefined"
    >
      <AppButton
        :id="`shortcut-${action}`"
        :data-shortcut-capture="capturing === action ? '' : undefined"
        :aria-pressed="capturing === action"
        :aria-describedby="
          capturing === action && recordingToast ? `app-toast-${recordingToast}` : undefined
        "
        :aria-keyshortcuts="shortcutAria(action)"
        :aria-label="
          t('shortcuts.edit', { action: t(`shortcuts.${action}`), shortcut: shortcutLabel(action) })
        "
        :variant="capturing === action ? 'soft' : 'secondary'"
        size="s"
        @click="arm(action, $event)"
        @blur="stop"
        @keydown="record(action, $event)"
      >
        <kbd class="shortcut-binding">{{ shortcutLabel(action) }}</kbd>
      </AppButton>
      <AppButton
        v-if="shortcutOverrides[action]"
        :label="t('shortcuts.resetOne', { action: t(`shortcuts.${action}`) })"
        icon="restart"
        variant="ghost"
        size="s"
        @click="restore(action)"
      />
    </AppSettingsRow>
    <p
      role="status"
      class="visually-hidden"
    >
      {{ feedback }}
    </p>
    <template
      v-if="hasOverrides"
      #footer
    >
      <AppButton
        variant="secondary"
        size="s"
        @click="restore()"
      >
        {{ t('shortcuts.resetAll') }}
      </AppButton>
    </template>
  </AppSettingsSection>
</template>

<style scoped>
.shortcut-binding {
  font-family: var(--font-mono);
  white-space: nowrap;
}
</style>
