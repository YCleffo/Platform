<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import { computed, onScopeDispose, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { ApiError, SupersededOperationError } from '@/shared/api/errors';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppPasswordInput from '@/shared/ui/fields/AppPasswordInput.vue';
import { useEducationI18n } from './i18n';
import { useEducationFeedback } from './resources';
import { educationApi } from './api';
import { parentApi } from './parent/api';

const props = defineProps<{ audience: 'parent' | 'student' }>();
const auth = useAdminAuthStore();
const operations = useOperationsCenter();
const accepted = ref(false);
const router = useRouter();
const { t } = useEducationI18n();
const { issue } = useEducationFeedback();
const parent = computed(() => props.audience === 'parent');
const title = computed(() =>
  t(parent.value ? 'education.activateParentInvitation' : 'education.activateStudentAccount'),
);
const guest = computed(() => parent.value && !auth.isAuthenticated);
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
  registering.value = false;
  accepted.value = false;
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
watch(() => props.audience, reset, { flush: 'sync' });
onScopeDispose(reset);

async function activate(): Promise<void> {
  if (busy.value || (!accepted.value && !code.value.trim())) return;
  error.value = '';
  const registeringGuest = registering.value && guest.value;
  if (!auth.isAuthenticated && !registeringGuest) return;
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
    } else {
      if (!accepted.value) {
        if (parent.value) await parentApi.activate(code.value.trim(), request.signal);
        else await educationApi.activateStudent(code.value.trim(), request.signal);
        if (!current()) return;
        accepted.value = true;
        code.value = '';
      }
      await operations.refreshWorkspaceAccess({ afterChange: true });
    }
    if (current() && auth.isAuthenticated) {
      code.value = '';
      await router.replace(parent.value ? '/parent/home' : '/student/home');
    }
  } catch (failure) {
    if (current() && !(failure instanceof SupersededOperationError)) {
      error.value =
        !accepted.value &&
        !parent.value &&
        failure instanceof ApiError &&
        [404, 409, 410, 422].includes(failure.status)
          ? t('education.invalidInvite')
          : issue(failure);
    }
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
  <AppPage
    v-if="guest && !registering"
    width="narrow"
  >
    <template #header>
      <AppPageHeader :title="title" />
    </template>
    <AppButton
      :to="{ name: 'education-login', query: { redirect: '/parent/activate' } }"
      variant="primary"
    >
      {{ t('education.parentExistingAccount') }}
    </AppButton>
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
  </AppPage>
  <AppFormPage
    v-else
    :title="title"
    :action-error="error"
    :submitting="busy"
    :submit-disabled="!accepted && !code.trim()"
    :submit-label="t(accepted ? 'education.retry' : 'education.activate')"
    :cancel-to="guest ? '/education/login' : parent ? '/parent/home' : '/student'"
    :cancel-label="
      t(guest ? 'education.back' : parent ? 'education.parentCabinet' : 'education.studentCabinet')
    "
    @submit="activate"
  >
    <p v-if="accepted">{{ t('education.invitationAccepted') }}</p>
    <AppInput
      v-else
      autofocus
      :id="parent ? 'parent-invite-code' : 'education-student-invite'"
      :hint="t(parent ? 'education.parentActivationHint' : 'education.studentActivationHint')"
      v-model="code"
      :label="t('education.inviteCode')"
      :maxlength="parent ? 128 : 64"
      autocomplete="off"
      required
      :disabled="busy"
    />
    <template v-if="guest && registering">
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
</template>
