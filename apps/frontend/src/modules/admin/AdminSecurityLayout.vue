<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, provide, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { coreSecurity, type CoreSecurityConfirmation } from '@/shared/api/core/security';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPasswordInput from '@/shared/ui/fields/AppPasswordInput.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppSettingsPage from '@/shared/ui/settings/AppSettingsPage.vue';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSession } from '@/core/admin/session';
import { useAdminOperation } from './useAdminOperation';
import { requestSecurityConfirmation } from './securityConfirmation';

const route = useRoute();
const router = useRouter();
const auth = useAdminAuthStore();
const { t } = useI18n();
const operation = useAdminOperation();
const status = ref<CoreSecurityConfirmation | null>(null);
const error = ref('');
const password = ref('');
const loading = ref(true);
const confirming = ref(false);
const passwordField = ref<InstanceType<typeof AppPasswordInput> | null>(null);
const unlocked = computed(() => Boolean(status.value?.confirmedUntil));
let expiry: ReturnType<typeof setTimeout> | undefined;

function accept(result: CoreSecurityConfirmation): void {
  clearTimeout(expiry);
  const remaining = result.confirmedUntil ? Date.parse(result.confirmedUntil) - Date.now() : 0;
  status.value = remaining > 0 ? result : { ...result, confirmedUntil: null };
  if (remaining > 0) {
    expiry = setTimeout(() => {
      status.value = { ...result, confirmedUntil: null };
      void nextTick(() => passwordField.value?.focus());
    }, remaining);
  }
}

async function load(): Promise<void> {
  if (confirming.value) return;
  const version = operation.begin();
  loading.value = !unlocked.value;
  error.value = '';
  try {
    const result = await coreSecurity.confirmation();
    if (operation.current(version)) accept(result);
  } catch (caught) {
    if (!operation.current(version)) return;
    status.value = null;
    error.value = resolveErrorMessage(caught);
  } finally {
    if (operation.current(version)) {
      loading.value = false;
      if (!unlocked.value) await nextTick(() => passwordField.value?.focus());
    }
  }
}

async function confirm(): Promise<void> {
  if (confirming.value || !password.value) return;
  const version = operation.begin();
  const credential = password.value;
  password.value = '';
  confirming.value = true;
  error.value = '';
  try {
    const result = await coreSecurity.confirmPassword(credential);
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
      if (!unlocked.value) await nextTick(() => passwordField.value?.focus());
      else {
        await nextTick();
        document
          .querySelector<HTMLElement>('.core-security .app-tabs a[aria-current="page"]')
          ?.focus();
      }
    }
  }
}

async function signInAgain(): Promise<void> {
  const redirect = route.fullPath;
  const done = auth.logout();
  const epoch = coreAdminSession.epoch();
  await done;
  if (coreAdminSession.epoch() === epoch)
    await router.replace({ name: 'admin-login', query: { redirect } });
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
    :title="$t(unlocked ? 'admin.security' : 'coreSecurity.confirmIdentityTitle')"
    :title-visually-hidden="unlocked"
    :active="active"
    :items="unlocked ? items : []"
    :label="$t('admin.security')"
    :loading="loading"
    :error="status ? null : error"
    @retry="load"
  >
    <RouterView v-if="unlocked" />
    <AppCard
      v-else-if="status"
      class="core-security__challenge"
    >
      <form
        v-if="status.passwordRequired"
        class="core-security__form"
        @submit.prevent="confirm"
      >
        <AppPasswordInput
          id="core-security-confirm-password"
          ref="passwordField"
          v-model="password"
          :label="$t('security.currentPassword')"
          :error="error || undefined"
          autocomplete="current-password"
          :disabled="confirming"
          required
        />
        <AppButton
          leading-icon="check"
          type="submit"
          :loading="confirming"
          block
        >
          {{ $t('coreSecurity.confirmIdentitySubmit') }}
        </AppButton>
      </form>
      <template v-else>
        <p>{{ $t('coreSecurity.passwordlessConfirmation') }}</p>
        <AppButton
          leading-icon="login"
          block
          @click="signInAgain"
        >
          {{ $t('coreSecurity.signInAgain') }}
        </AppButton>
      </template>
    </AppCard>
  </AppSettingsPage>
</template>

<style scoped>
.core-security__challenge {
  inline-size: min(100%, 28rem);
  margin-inline: auto;
}
.core-security__form {
  display: grid;
  gap: var(--gap-m);
}
</style>
