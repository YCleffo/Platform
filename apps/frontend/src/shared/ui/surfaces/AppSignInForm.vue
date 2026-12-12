<script setup lang="ts">
import AppButton from '../actions/AppButton.vue';
import AppInput from '../fields/AppInput.vue';
import AppPasswordInput from '../fields/AppPasswordInput.vue';
import AppDisclosure from './AppDisclosure.vue';
import AppFormShell from './AppFormShell.vue';

defineProps<{
  title: string;
  context?: string;
  error?: string | null;
  emailId?: string;
  passwordId?: string;
  emailError?: string;
  passwordError?: string;
  submitLabel?: string;
  submitting?: boolean;
  disabled?: boolean;
  nativeValidation?: boolean;
}>();
const emit = defineEmits<{ submit: [] }>();
const email = defineModel<string>('email', { default: '' });
const password = defineModel<string>('password', { default: '' });
</script>

<template>
  <AppFormShell
    class="app-sign-in"
    :title="title"
    :error="error"
    :native-validation="nativeValidation"
    centered
    @submit="emit('submit')"
  >
    <template
      v-if="$slots.icon"
      #icon
    >
      <slot name="icon" />
    </template>
    <template #form>
      <p
        v-if="context"
        class="app-sign-in__context"
      >
        {{ context }}
      </p>
      <slot name="notice" />
      <template v-if="emailId && passwordId">
        <AppInput
          :id="emailId"
          v-model="email"
          :label="$t('auth.email')"
          :error="emailError"
          type="email"
          inputmode="email"
          autocomplete="username"
          :disabled="submitting || disabled"
          required
        />
        <AppPasswordInput
          :id="passwordId"
          v-model="password"
          :label="$t('auth.password')"
          :error="passwordError"
          placeholder="********"
          autocomplete="current-password"
          :disabled="submitting || disabled"
          required
        />
      </template>
      <slot
        v-else
        name="challenge"
      />
      <AppButton
        :leading-icon="emailId ? 'login' : 'check'"
        type="submit"
        block
        :loading="submitting"
        :disabled="disabled"
      >
        {{ submitLabel ?? $t('auth.signIn') }}
      </AppButton>
      <AppDisclosure
        v-if="$slots.alternatives"
        :label="$t('auth.otherSignInMethods')"
      >
        <div class="app-sign-in__alternatives"><slot name="alternatives" /></div>
      </AppDisclosure>
    </template>
    <template
      v-if="$slots.footer"
      #form-footer
    >
      <slot name="footer" />
    </template>
  </AppFormShell>
</template>

<style scoped>
.app-sign-in__context {
  color: var(--text-2);
  text-align: center;
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  transition: var(--theme-transition);
}
.app-sign-in__alternatives {
  display: grid;
  gap: var(--space-8);
  padding-block-start: var(--space-8);
}
</style>
