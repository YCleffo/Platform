<script lang="ts">
export type AppErrorKind =
  | 'error'
  | 'recoverable'
  | 'network'
  | 'offline'
  | 'access-denied'
  | 'not-found'
  | 'validation'
  | 'unexpected';

function isRetryableError(kind: AppErrorKind): boolean {
  return kind === 'error' || kind === 'recoverable' || kind === 'network' || kind === 'offline';
}

export function isTerminalPageError(kind: AppErrorKind | undefined): boolean {
  return kind === 'access-denied' || kind === 'not-found';
}
</script>

<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppStatusIcon from './AppStatusIcon.vue';

interface Props {
  kind?: AppErrorKind;
  title?: string;
  message?: string;
  headingLevel?: 1 | 2 | 3;
  retry?: boolean;
  retryLabel?: string;
  inline?: boolean;
  compact?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
  kind: 'error',
  title: undefined,
  message: undefined,
  headingLevel: undefined,
  retry: false,
});

const emit = defineEmits<{ retry: [] }>();
const { t } = useI18n();
const announcementRole = computed(() =>
  props.kind === 'offline' || props.kind === 'not-found' ? 'status' : 'alert',
);

const effectiveTitle = computed(() => {
  if (props.title) return props.title;
  if (props.kind === 'offline') return t('common.offlineTitle');
  if (props.kind === 'access-denied') return t('common.accessDeniedTitle');
  if (props.kind === 'not-found') return t('common.notFoundTitle');
  return undefined;
});
const effectiveMessage = computed(() => {
  if (props.message) return props.message;
  if (props.kind === 'offline') return t('common.offlineMessage');
  return undefined;
});
</script>

<template>
  <div
    v-if="!inline || effectiveTitle || effectiveMessage"
    class="app-error"
    :class="{ 'app-error--compact': compact, 'app-error--inline': inline }"
    :role="announcementRole"
  >
    <AppStatusIcon
      v-if="!inline"
      state="error"
      :compact="compact"
    />
    <component
      :is="headingLevel ? `h${headingLevel}` : 'p'"
      v-if="effectiveTitle"
      class="app-error__title"
    >
      {{ effectiveTitle }}
    </component>
    <p
      v-if="effectiveMessage"
      class="app-error__message"
    >
      {{ effectiveMessage }}
    </p>
    <slot>
      <AppButton
        v-if="props.retry && isRetryableError(props.kind)"
        type="button"
        variant="secondary"
        :size="compact || inline ? 's' : 'm'"
        @click="emit('retry')"
      >
        {{ retryLabel || t('common.retry') }}
      </AppButton>
    </slot>
  </div>
</template>

<style scoped>
.app-error {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-8);
  padding: var(--space-40) var(--space-16);
  text-align: center;
}

.app-error--compact {
  padding: var(--space-12);
}

.app-error__title {
  font-size: var(--type-body-large-emphasis-size);
  letter-spacing: var(--type-body-large-emphasis-tracking);
  line-height: var(--type-body-large-emphasis-line);
  font-weight: var(--type-body-large-emphasis-weight);
  color: var(--text-1);
  transition: var(--theme-transition);
}

.app-error__message {
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  color: var(--text-2);
  transition: var(--theme-transition);
}

.app-error--inline {
  flex-direction: row;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: var(--space-8) var(--space-12);
  padding: var(--space-10) var(--space-12);
  text-align: start;
  border: var(--control-stroke) solid var(--danger);
  border-radius: var(--radius-control-m);
  background: var(--danger-soft);
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}

.app-error--inline .app-error__message {
  margin: 0;
  color: var(--danger-text);
}
</style>
