<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { platformRedirect } from '@/app/router/redirect';
import { useAuthStore } from '@/core/auth/authStore';
import { useAsyncAction } from '@/shared/composables/useAsyncAction';
import AppSignInForm from '@/shared/ui/surfaces/AppSignInForm.vue';
import AppMfaFields from '@/shared/ui/fields/AppMfaFields.vue';

const auth = useAuthStore();
const router = useRouter();
const route = useRoute();
const redirectTarget = computed(() => platformRedirect(route.query.redirect, router));
const { t } = useI18n();
const controller = new AbortController();
const fields = ref<InstanceType<typeof AppMfaFields> | null>(null);
const mode = ref<'totp' | 'recovery'>('totp');
const code = ref('');
const recovery = ref('');
const validationError = ref<string | null>(null);

const { submitting, message, run, clearError } = useAsyncAction(async () => {
  await auth.verifyMfa(
    mode.value === 'totp' ? code.value : undefined,
    mode.value === 'recovery' ? recovery.value.trim() : undefined,
    controller.signal,
  );
  if (!controller.signal.aborted && auth.isAuthenticated) {
    await fields.value?.showSuccess();
    if (controller.signal.aborted || !auth.isAuthenticated) return;
    await router.push(redirectTarget.value ?? { name: 'cabinet' });
  }
});
function edit(): void {
  validationError.value = null;
  clearError();
}
async function onSubmit(): Promise<void> {
  if (submitting.value) return;
  if (auth.mfaChallenge === null) {
    await router.push({ name: 'login' });
    return;
  }

  edit();
  const valid = mode.value === 'totp' ? /^\d{6}$/.test(code.value) : !!recovery.value.trim();
  if (!valid) {
    validationError.value = t(
      mode.value === 'totp' ? 'coreAuth.totpInvalid' : 'validation.required',
    );
  } else if (await run()) {
    return;
  } else {
    code.value = '';
    recovery.value = '';
  }
  if (!controller.signal.aborted) {
    await nextTick();
    fields.value?.focus();
  }
}

onMounted(() => {
  if (auth.mfaChallenge === null) void router.push({ name: 'login' });
});
onBeforeUnmount(() => {
  controller.abort();
  code.value = '';
  recovery.value = '';
});
</script>

<template>
  <AppSignInForm
    :title="$t('auth.mfaTitle')"
    :error="message ?? validationError"
    :submit-label="$t('auth.mfaSubmit')"
    :submitting="submitting"
    @submit="onSubmit"
  >
    <template #challenge>
      <AppMfaFields
        ref="fields"
        v-model:mode="mode"
        v-model:code="code"
        v-model:recovery="recovery"
        totp-id="mfa-code"
        recovery-id="mfa-recovery"
        toggle-recovery-id="mfa-toggle-recovery"
        toggle-code-id="mfa-toggle-code"
        :disabled="submitting"
        :invalid="Boolean(message ?? validationError)"
        @edit="edit"
        @completed="onSubmit"
      />
    </template>
  </AppSignInForm>
</template>
