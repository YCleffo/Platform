<script setup lang="ts">
import { CircleAlert, CircleCheck, Info, TriangleAlert, X } from '@/shared/ui/icons';
import { useToast } from '@/shared/composables/useToast';
import AppIconButton from '../actions/AppIconButton.vue';
import AppButton from '../actions/AppButton.vue';

const { toasts, dismiss, takeAction } = useToast();
</script>

<template>
  <Teleport to="body">
    <div
      class="app-toast-host"
      role="region"
      aria-live="polite"
      :aria-label="$t('common.notifications')"
    >
      <TransitionGroup name="toast">
        <div
          v-for="toast in toasts"
          :key="toast.id"
          :id="`app-toast-${toast.id}`"
          class="app-toast"
          :class="`app-toast--${toast.kind}`"
          role="status"
        >
          <span
            class="app-toast__icon"
            aria-hidden="true"
          >
            <CircleAlert
              v-if="toast.kind === 'error' || toast.kind === 'accent'"
              size="var(--icon-control)"
            />
            <TriangleAlert
              v-else-if="toast.kind === 'warning'"
              size="var(--icon-control)"
            />
            <CircleCheck
              v-else-if="toast.kind === 'success'"
              size="var(--icon-control)"
            />
            <Info
              v-else
              size="var(--icon-control)"
            />
          </span>
          <span class="app-toast__message">{{ toast.message }}</span>
          <AppButton
            v-if="toast.actionLabel"
            size="s"
            variant="soft"
            @click="takeAction(toast.id)"
          >
            {{ toast.actionLabel }}
          </AppButton>
          <AppIconButton
            v-if="toast.kind !== 'accent'"
            size="s"
            :label="$t('common.dismiss')"
            @click="dismiss(toast.id)"
          >
            <X
              size="var(--icon-s)"
              aria-hidden="true"
            />
          </AppIconButton>
        </div>
      </TransitionGroup>
      <slot />
    </div>
  </Teleport>
</template>

<style scoped>
.app-toast-host {
  position: fixed;
  left: var(--space-12);
  right: var(--space-12);
  bottom: calc(var(--bottom-nav-h) + var(--space-12) + env(safe-area-inset-bottom));
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
  z-index: var(--z-toast);
  pointer-events: none;
}

.app-toast {
  pointer-events: auto;
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-8);
  padding: var(--space-12);
  background: var(--card);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-control-m);
  box-shadow: var(--shadow-popover);
}

.app-toast:not(.toast-enter-active, .toast-leave-active) {
  transition: var(--theme-transition);
}

.app-toast__icon {
  display: inline-flex;
  align-items: center;
  color: var(--text-2);
  transition: var(--theme-transition);
}

.app-toast--success .app-toast__icon {
  color: var(--success);
  transition: var(--theme-transition);
}

.app-toast--warning .app-toast__icon {
  color: var(--warning);
  transition: var(--theme-transition);
}

.app-toast--error .app-toast__icon {
  color: var(--danger);
  transition: var(--theme-transition);
}

.app-toast__message {
  flex: 1;
  min-width: 0;
  overflow-wrap: anywhere;
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  color: var(--text-1);
  transition: var(--theme-transition);
}

.app-toast--accent {
  align-items: flex-start;
  background: var(--accent);
  border-color: var(--accent);
}

.app-toast--accent .app-toast__message,
.app-toast--accent .app-toast__icon {
  color: var(--on-accent);
}

.app-toast--accent .app-toast__message {
  white-space: pre-line;
}

.toast-leave-active {
  pointer-events: none;
}

@media (min-width: 768px) {
  .app-toast-host {
    left: auto;
    right: var(--space-24);
    bottom: var(--space-24);
    width: 360px;
  }
}
</style>
