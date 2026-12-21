<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, provide, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { coreSecurity, type CoreSecurityConfirmation } from '@/shared/api/core/security';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppIdentityConfirmationDialog from '@/shared/ui/overlays/AppIdentityConfirmationDialog.vue';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppSettingsPage from '@/shared/ui/settings/AppSettingsPage.vue';
import { usePlatformSession } from '@/core/auth/platformSession';
import { normalizeAdminRouteName } from './adminNavigation';
import { useAdminOperation } from './useAdminOperation';
import { requestSecurityConfirmation } from './securityConfirmation';

const route = useRoute();
const router = useRouter();
const session = usePlatformSession();
const { t } = useI18n();
const operation = useAdminOperation();
const status = ref<CoreSecurityConfirmation | null>(null);
const error = ref('');
const password = ref('');
const loading = ref(true);
const confirming = ref(false);
const unlocked = computed(() => Boolean(status.value?.confirmedUntil));
// Nested security tabs have their own history entries. Keep the original workspace as the exit.
const entry = router.options.history.state.back;
const previous =
  typeof entry === 'string' && /^\/(?![\\/])/.test(entry) ? router.resolve(entry) : null;
const exitPath =
  previous &&
  (previous.meta.requiresAdminAuth || previous.meta.requiresEducationAuth) &&
  normalizeAdminRouteName(previous.name) !== 'admin-security'
    ? previous.fullPath
    : null;
let expiry: ReturnType<typeof setTimeout> | undefined;
let request: AbortController | undefined;

function beginRequest() {
  request?.abort();
  request = new AbortController();
  return { version: operation.begin(), signal: request.signal };
}

function dismiss(open: boolean): void {
  if (open || !status.value || unlocked.value) return;
  operation.begin();
  request?.abort();
  clearTimeout(expiry);
  password.value = '';
  status.value = null;
  error.value = '';
  if (exitPath && router.options.history.state.back === exitPath) {
    router.back();
  } else {
    void router.replace(exitPath ?? { name: 'admin-dashboard' });
  }
}

function accept(result: CoreSecurityConfirmation): void {
  clearTimeout(expiry);
  const remaining = result.confirmedUntil ? Date.parse(result.confirmedUntil) - Date.now() : 0;
  status.value = remaining > 0 ? result : { ...result, confirmedUntil: null };
  if (remaining > 0) {
    expiry = setTimeout(() => {
      status.value = { ...result, confirmedUntil: null };
    }, remaining);
  }
}

async function load(): Promise<void> {
  if (confirming.value) return;
  const { version, signal } = beginRequest();
  loading.value = !unlocked.value;
  error.value = '';
  try {
    const result = await coreSecurity.confirmation(signal);
    if (operation.current(version)) accept(result);
  } catch (caught) {
    if (!operation.current(version)) return;
    clearTimeout(expiry);
    status.value = null;
    error.value = resolveErrorMessage(caught);
  } finally {
    if (operation.current(version)) loading.value = false;
  }
}

async function confirm(): Promise<void> {
  if (confirming.value || !status.value || unlocked.value) return;
  if (!status.value.passwordRequired) {
    confirming.value = true;
    try {
      await session.logout();
      await router.replace({ name: 'admin-login', query: { redirect: route.fullPath } });
    } catch (caught) {
      error.value = resolveErrorMessage(caught);
      confirming.value = false;
    }
    return;
  }
  if (!password.value) return;
  const { version, signal } = beginRequest();
  const credential = password.value;
  password.value = '';
  confirming.value = true;
  error.value = '';
  try {
    const result = await coreSecurity.confirmPassword(credential, signal);
    if (operation.current(version)) accept(result);
  } catch (caught) {
    if (operation.current(version)) {
      error.value =
        caught instanceof ApiError && caught.code === 'auth.invalid_credentials'
          ? t('coreSecurity.confirmationRejected')
          : resolveErrorMessage(caught);
    }
  } finally {
    if (operation.current(version)) {
      confirming.value = false;
      if (unlocked.value) {
        await nextTick();
        if (!operation.current(version)) return;
        document
          .querySelector<HTMLElement>('.core-security .app-tabs a[aria-current="page"]')
          ?.focus();
      }
    }
  }
}

provide(requestSecurityConfirmation, async () => {
  if (status.value) accept({ ...status.value, confirmedUntil: null });
  await load();
});
onMounted(load);
watch(
  () => route.name,
  () => {
    if (unlocked.value) void load();
  },
);
onBeforeUnmount(() => {
  request?.abort();
  clearTimeout(expiry);
  password.value = '';
});

const items = computed<AppTabItem[]>(() => [
  {
    value: 'admin-security',
    label: t('security.passwordTitle'),
    to: { name: 'admin-security' },
  },
  {
    value: 'admin-security-mfa',
    label: t('security.mfaTitle'),
    to: { name: 'admin-security-mfa' },
  },
  {
    value: 'admin-security-sessions',
    label: t('coreSecurity.sessionsTitle'),
    to: { name: 'admin-security-sessions' },
  },
  {
    value: 'admin-security-passkeys',
    label: t('coreCredentials.passkeysTitle'),
    to: { name: 'admin-security-passkeys' },
  },
  {
    value: 'admin-security-identities',
    label: t('coreCredentials.identitiesTitle'),
    to: { name: 'admin-security-identities' },
  },
]);

const active = computed(() => String(route.name ?? 'admin-security'));
</script>

<template>
  <AppSettingsPage
    class="core-security"
    :title="$t('admin.security')"
    :active="active"
    :items="unlocked ? items : []"
    :label="$t('admin.security')"
    :loading="loading"
    :error="status ? null : error"
    @retry="load"
  >
    <RouterView v-if="unlocked" />
    <AppIdentityConfirmationDialog
      v-if="status"
      :model-value="!unlocked"
      v-model:password="password"
      password-id="core-security-confirm-password"
      :recovery-to="{ name: 'core-password-reset-request' }"
      :description="
        $t(
          status.passwordRequired
            ? 'coreSecurity.confirmIdentityDescription'
            : 'coreSecurity.passwordlessConfirmation',
        )
      "
      :passwordless="!status.passwordRequired"
      :password-error="error"
      :submitting="confirming"
      :persistent="confirming && !status.passwordRequired"
      :submit-label="
        $t(
          status.passwordRequired
            ? 'coreSecurity.confirmIdentitySubmit'
            : 'coreSecurity.signInAgain',
        )
      "
      @update:model-value="dismiss"
      @submit="confirm"
    />
  </AppSettingsPage>
</template>
