<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { writeClipboardText } from '@/shared/browser/clipboard';
import AppButton from '@/shared/ui/actions/AppButton.vue';

const props = defineProps<{ codes: readonly string[]; disabled?: boolean }>();
const emit = defineEmits<{ done: [] }>();
const copyState = ref<'idle' | 'pending' | 'copied' | 'failed'>('idle');
let revision = 0;

function reset(): void {
  revision++;
  copyState.value = 'idle';
}
watch(() => props.codes, reset, { deep: true, flush: 'sync' });
onBeforeUnmount(reset);

async function copy(): Promise<void> {
  if (props.disabled || copyState.value === 'pending' || !props.codes.length) return;
  const request = ++revision;
  copyState.value = 'pending';
  const copied = await writeClipboardText(props.codes.join('\n'));
  if (revision === request) copyState.value = copied ? 'copied' : 'failed';
}
</script>

<template>
  <div class="recovery">
    <p class="recovery__intro">{{ $t('security.recoveryIntro') }}</p>
    <ul
      class="recovery__codes"
      data-testid="recovery-codes"
    >
      <li
        v-for="code in codes"
        :key="code"
        class="recovery__code"
      >
        <code>{{ code }}</code>
      </li>
    </ul>
    <AppButton
      type="button"
      variant="secondary"
      :leading-icon="copyState === 'copied' ? 'check' : 'copy'"
      :disabled="disabled || !codes.length"
      :loading="copyState === 'pending'"
      @click="copy"
    >
      {{ $t(copyState === 'copied' ? 'security.copied' : 'security.copyCodes') }}
    </AppButton>
    <p
      v-if="copyState === 'failed'"
      role="alert"
    >
      {{ $t('security.copyRecoveryCodesFailed') }}
    </p>
    <AppButton
      :disabled="disabled"
      @click="emit('done')"
    >
      {{ $t('security.recoveryDone') }}
    </AppButton>
  </div>
</template>

<style scoped>
.recovery {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
}

.recovery__intro {
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  color: var(--warning-text);
  background: var(--warning-soft);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-control-m);
  padding: var(--space-12);
  transition: var(--theme-transition);
}

.recovery__codes {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-8);
  padding: var(--space-12);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-control-m);
  background: var(--surface-2);
  transition: var(--theme-transition);
}

.recovery__code code {
  font-family: var(--font-mono);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  color: var(--text-1);
  overflow-wrap: anywhere;
  user-select: all;
  transition: var(--theme-transition);
}

@media (max-width: 360px) {
  .recovery__codes {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
