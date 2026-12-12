<script setup lang="ts">
import AppCenteredPage from '@/shared/ui/pages/AppCenteredPage.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import { onScopeDispose, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { SupersededOperationError } from '@/shared/api/errors';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppPasswordInput from '@/shared/ui/fields/AppPasswordInput.vue';
import { useEducationI18n } from '../i18n';
import { useEducationError } from '../resources';
import { parentApi } from './api';
const auth = useAdminAuthStore();
const router = useRouter();
const { t } = useEducationI18n();
const issue = useEducationError();
const code = ref(''),
  email = ref(''),
  password = ref(''),
  repeated = ref('');
const registering = ref(false),
  busy = ref(false),
  error = ref('');
let signingIn = false;
let controller: AbortController | null = null;
function reset(): void {
  controller?.abort();
  controller = null;
  code.value = '';
  email.value = '';
  password.value = '';
  repeated.value = '';
  busy.value = false;
  error.value = '';
}
watch(
  coreAdminSessionEpoch,
  () => {
    if (!signingIn) reset();
  },
  { flush: 'sync' },
);
onScopeDispose(reset);

async function activate(): Promise<void> {
  if (busy.value || !code.value.trim()) return;
  error.value = '';
  const registeringGuest = registering.value && !auth.isAuthenticated;
  if (registeringGuest && (password.value.length < 12 || password.value !== repeated.value)) {
    error.value = t('education.passwordMismatch');
    return;
  }
  busy.value = true;
  const request = new AbortController();
  controller = request;
  const current = () => controller === request && !request.signal.aborted;
  try {
    if (registeringGuest) {
      await parentApi.register(
        { code: code.value.trim(), email: email.value.trim(), password: password.value },
        request.signal,
      );
      if (!current()) return;
      // The login below intentionally establishes a new session for the newly registered parent.
      signingIn = true;
      try {
        await auth.login(email.value, password.value);
      } finally {
        signingIn = false;
      }
    } else await parentApi.activate(code.value.trim(), request.signal);
    if (current() && auth.isAuthenticated) {
      code.value = '';
      await router.replace('/parent/home');
    }
  } catch (failure) {
    if (current() && !(failure instanceof SupersededOperationError)) error.value = issue(failure);
  } finally {
    if (current()) {
      controller = null;
      password.value = '';
      repeated.value = '';
      busy.value = false;
    }
  }
}
</script>
<template>
  <AppCenteredPage>
    <AppPage width="narrow">
      <template #header>
        <p class="app-brand-title">{{ $t('moduleNames.education') }}</p>
        <AppPageHeader
          class="edu-page-title"
          :title="t('education.activateParentInvitation')"
        />
      </template>
      <AppPageSection padding="large">
        <template v-if="!auth.isAuthenticated && !registering">
          <p>
            <AppButton
              :to="{ name: 'education-login', query: { redirect: '/parent/activate' } }"
              variant="primary"
            >
              {{ t('education.parentExistingAccount') }}
            </AppButton>
          </p>
          <AppButton
            type="button"
            variant="secondary"
            @click="registering = true"
          >
            {{ t('education.parentNewAccount') }}
          </AppButton>
          <p>
            <RouterLink
              to="/education/login"
              class="app-compact-link"
            >
              {{ t('education.back') }}
            </RouterLink>
          </p>
        </template>
        <AppFormPage
          v-else
          width="full"
          :action-error="error"
          :submitting="busy"
          :submit-disabled="!code.trim()"
          :submit-label="t('education.activate')"
          :cancel-to="auth.isAuthenticated ? '/parent/home' : '/education/login'"
          :cancel-label="t(auth.isAuthenticated ? 'education.parentCabinet' : 'education.back')"
          @submit="activate"
        >
          <AppInput
            id="parent-invite-code"
            :hint="t('education.parentActivationHint')"
            v-model="code"
            :label="t('education.inviteCode')"
            maxlength="128"
            autocomplete="off"
            required
            :disabled="busy"
          />
          <template v-if="registering && !auth.isAuthenticated">
            <AppInput
              id="parent-invite-email"
              v-model="email"
              type="email"
              :label="t('education.email')"
              autocomplete="username"
              required
              :disabled="busy"
            />
            <AppPasswordInput
              id="parent-invite-password"
              v-model="password"
              :label="t('education.newPassword')"
              autocomplete="new-password"
              required
              :disabled="busy"
            />
            <AppPasswordInput
              id="parent-invite-repeat"
              v-model="repeated"
              :label="t('education.repeatPassword')"
              autocomplete="new-password"
              required
              :disabled="busy"
            />
            <p class="app-secondary-text">{{ t('education.parentNewAccountHint') }}</p>
          </template>
        </AppFormPage>
      </AppPageSection>
    </AppPage>
  </AppCenteredPage>
</template>
