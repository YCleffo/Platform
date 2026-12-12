<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue';
import AppButton from '../actions/AppButton.vue';
import AppInput from './AppInput.vue';

const props = withDefaults(
  defineProps<{
    totpId: string;
    recoveryId: string;
    toggleRecoveryId?: string;
    toggleCodeId?: string;
    autofocus?: boolean;
    disabled?: boolean;
    invalid?: boolean;
  }>(),
  { autofocus: true, disabled: false, invalid: false },
);
const emit = defineEmits<{ completed: []; edit: [] }>();
const code = defineModel<string>('code', { required: true });
const recovery = defineModel<string>('recovery', { required: true });
const mode = defineModel<'totp' | 'recovery'>('mode', { required: true });
const helpId = useId();
const codeInput = ref<HTMLInputElement | null>(null);
const recoveryField = ref<InstanceType<typeof AppInput> | null>(null);
const cells = ref<HTMLElement | null>(null);
const successMessage = ref<HTMLElement | null>(null);
const verified = ref(false);
const digits = computed(() => Array.from({ length: 6 }, (_, index) => code.value[index] ?? ''));
const activeDigit = computed(() => Math.min(code.value.length, 5));

function focus(): void {
  if (props.disabled || verified.value) return;
  if (mode.value === 'totp') codeInput.value?.focus();
  else recoveryField.value?.focus();
}

// The challenge can render before the sign-in request has released the field.
watch(
  () =>
    props.autofocus &&
    !props.disabled &&
    !verified.value &&
    Boolean(mode.value === 'totp' ? codeInput.value : recoveryField.value),
  focus,
  { flush: 'post', once: true },
);

function onCodeInput(event: Event): void {
  if (props.disabled || verified.value) return;
  const field = event.target as HTMLInputElement;
  const next = field.value.replace(/\D/g, '').slice(0, 6);
  if (field.value !== next) field.value = next;
  if (next === code.value) return;
  code.value = next;
  emit('edit');
  if (next.length === 6) emit('completed');
}

async function switchMode(): Promise<void> {
  if (props.disabled || verified.value) return;
  code.value = '';
  recovery.value = '';
  mode.value = mode.value === 'totp' ? 'recovery' : 'totp';
  emit('edit');
  await nextTick();
  focus();
}

async function showSuccess(): Promise<void> {
  verified.value = true;
  await nextTick();
  const target = mode.value === 'totp' ? cells.value : successMessage.value;
  const animations = target?.getAnimations?.() ?? [];
  await Promise.allSettled(animations.map((animation) => animation.finished));
}

defineExpose({ focus, showSuccess });
</script>

<template>
  <div
    class="app-mfa-fields"
    data-route-focus-preserve
  >
    <template v-if="mode === 'totp'">
      <label
        class="app-mfa-fields__label"
        :for="totpId"
      >
        {{ $t('auth.mfaCode') }}
      </label>
      <div
        class="mfa-pin"
        :class="{ 'mfa-pin--error': invalid && !verified, 'mfa-pin--success': verified }"
      >
        <input
          :id="totpId"
          ref="codeInput"
          :value="code"
          type="text"
          inputmode="numeric"
          autocomplete="one-time-code"
          class="mfa-pin__input"
          :aria-describedby="helpId"
          :aria-invalid="(invalid && !verified) || undefined"
          :disabled="disabled || verified"
          @input="onCodeInput"
        />
        <div
          ref="cells"
          class="mfa-pin__cells"
          aria-hidden="true"
        >
          <div
            v-for="(digit, index) in digits"
            :key="index"
            class="mfa-pin__cell"
            :class="{
              'mfa-pin__cell--active': activeDigit === index,
              'mfa-pin__cell--filled': digit,
            }"
          >
            <span class="mfa-pin__digit">{{ digit }}</span>
          </div>
        </div>
      </div>
      <p
        :id="helpId"
        class="app-mfa-fields__hint"
        v-if="!verified"
      >
        {{ $t('auth.mfaCodeIntro') }}
      </p>
    </template>
    <AppInput
      v-else
      :id="recoveryId"
      ref="recoveryField"
      v-model="recovery"
      :label="$t('auth.mfaRecoveryCode')"
      :hint="$t('auth.mfaRecoveryIntro')"
      autocomplete="off"
      :maxlength="128"
      :disabled="disabled || verified"
      @update:model-value="emit('edit')"
    />
    <p
      v-if="verified"
      :id="mode === 'totp' ? helpId : undefined"
      ref="successMessage"
      class="app-mfa-fields__hint app-mfa-fields__success"
      role="status"
    >
      {{ $t('auth.mfaVerified') }}
    </p>
    <AppButton
      :id="mode === 'totp' ? toggleRecoveryId : toggleCodeId"
      class="app-mfa-fields__mode"
      type="button"
      size="s"
      variant="ghost"
      :disabled="disabled || verified"
      @click="switchMode"
    >
      {{ $t(mode === 'totp' ? 'auth.mfaUseRecovery' : 'auth.mfaUseCode') }}
    </AppButton>
  </div>
</template>

<style scoped>
.app-mfa-fields {
  display: grid;
  gap: var(--gap-s);
  min-inline-size: 0;
}
.app-mfa-fields__label {
  font-size: var(--type-body-small-emphasis-size);
  font-weight: var(--type-body-small-emphasis-weight);
  line-height: var(--type-body-small-emphasis-line);
  letter-spacing: var(--type-body-small-emphasis-tracking);
  color: var(--text-2);
}
.app-mfa-fields__hint {
  margin: 0;
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
}
.app-mfa-fields__success {
  color: var(--success-text);
}
.app-mfa-fields__mode {
  justify-self: center;
  max-inline-size: 100%;
}
.mfa-pin {
  position: relative;
}
.mfa-pin__input {
  position: absolute;
  inset: 0;
  inline-size: 100%;
  block-size: 100%;
  z-index: 1;
  opacity: 0;
  cursor: text;
}
.mfa-pin__cells {
  display: grid;
  grid-template-columns: repeat(6, minmax(0, 1fr));
  gap: var(--gap-xs);
}
.mfa-pin__cell {
  display: grid;
  place-items: center;
  aspect-ratio: 1;
  min-block-size: 0;
  min-inline-size: 0;
  background: var(--surface);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-control-s);
  color: var(--text-1);
  transition: var(--theme-transition);
}
.mfa-pin__cell--filled {
  border-color: var(--border-strong);
  background: var(--surface-2);
}
.mfa-pin__input:focus + .mfa-pin__cells .mfa-pin__cell--active {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}
.mfa-pin--error .mfa-pin__cell {
  border-color: var(--danger);
  background: var(--danger-soft);
  color: var(--danger-text);
}
.mfa-pin--success .mfa-pin__cell {
  border-color: var(--success);
  background: var(--success-soft);
  color: var(--success-text);
}
.mfa-pin--error .mfa-pin__cells {
  animation: mfa-rejected var(--motion-control-duration) var(--motion-ease);
}
.mfa-pin--success .mfa-pin__cells,
.app-mfa-fields__success {
  animation: mfa-verified var(--motion-control-duration) var(--motion-ease);
}
.mfa-pin__digit {
  font-size: var(--type-h2-size);
  font-weight: var(--type-h2-weight);
  line-height: var(--type-h2-line);
  font-variant-numeric: tabular-nums;
}
@keyframes mfa-rejected {
  25% {
    transform: translateX(calc(-1 * var(--space-4)));
  }
  50% {
    transform: translateX(var(--space-4));
  }
  75% {
    transform: translateX(calc(-1 * var(--space-2)));
  }
}
@keyframes mfa-verified {
  40% {
    transform: scale(0.98);
  }
}
@media (prefers-reduced-motion: reduce) {
  .mfa-pin--error .mfa-pin__cells,
  .mfa-pin--success .mfa-pin__cells,
  .app-mfa-fields__success {
    animation: none;
  }
}
</style>
