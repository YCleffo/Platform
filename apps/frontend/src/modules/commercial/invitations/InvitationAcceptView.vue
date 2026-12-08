<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { CircleCheck } from '@/shared/ui/icons';
import { ApiError } from '@/shared/api/errors';
import { useAuthStore } from '@/core/auth/authStore';
import { useAccountStore } from '@/core/account/accountStore';
import { useToast } from '@/shared/composables/useToast';
import { formatDateTime } from '@/shared/formatting/date';
import { useInvitationAcceptance } from './useInvitationAcceptance';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';

const { t, locale } = useI18n();
const router = useRouter();
const auth = useAuthStore();
const accounts = useAccountStore();
const toast = useToast();

const {
  preview,
  loading,
  error,
  errorMessage,
  actionError,
  actionErrorMessage,
  acting,
  declined,
  hasToken,
  load,
  accept,
  decline,
} = useInvitationAcceptance();

const declineOpen = ref(false);

const ACTION_KEYS: Record<string, string> = {
  invitation_expired: 'invitations.expired',
  invitation_not_available: 'invitations.alreadyAccepted',
  invitation_email_mismatch: 'invitations.emailMismatch',
  email_verification_required: 'invitations.verificationRequired',
  invitation_account_unavailable: 'invitations.accountUnavailable',
};

const previewErrorText = computed(() => {
  const failure = error.value;
  if (failure instanceof ApiError && (failure.status === 404 || failure.status === 403)) {
    return t('invitations.invalid');
  }
  return errorMessage.value ?? t('invitations.loadFailed');
});

const actionErrorText = computed(() => {
  const failure = actionError.value;
  if (failure instanceof ApiError) {
    const key = ACTION_KEYS[failure.code];
    if (key !== undefined) {
      return t(key);
    }
  }
  return actionErrorMessage.value ?? t('common.unexpectedError');
});

const statusLabel = computed(() =>
  preview.value === null ? '' : t(`invitations.status_${preview.value.status}`),
);

const missingToken = computed(() => !loading.value && !declined.value && !hasToken.value);

onMounted(() => {
  void load();
});

function goToLogin(): void {
  void router.push({ name: 'login', query: { redirect: '/invitation' } });
}

async function onAccept(): Promise<void> {
  if (!auth.isAuthenticated) {
    goToLogin();
    return;
  }
  const result = await accept();
  if (result === null) {
    return;
  }
  toast.show(t('invitations.accepted'), 'success');
  await accounts.loadPage(0);
  await router.push({ name: 'account-overview', params: { accountId: result.account_id } });
}

async function onDecline(): Promise<void> {
  if (!auth.isAuthenticated) {
    goToLogin();
    return;
  }
  const completed = await decline();
  if (completed) {
    declineOpen.value = false;
    toast.show(t('invitations.declined'), 'success');
  }
}

function statusVariant(status: string): 'neutral' | 'primary' | 'success' | 'warning' | 'danger' {
  switch (status) {
    case 'pending':
      return 'primary';
    case 'accepted':
      return 'success';
    case 'revoked':
      return 'danger';
    case 'expired':
      return 'warning';
    default:
      return 'neutral';
  }
}
</script>

<template>
  <AppPage
    class="invitation-accept"
    width="narrow"
    :loading="loading"
    :error="!declined && error ? previewErrorText : null"
    :empty="missingToken ? $t('invitations.missingToken') : null"
    :empty-description="missingToken ? $t('invitations.missingTokenHint') : undefined"
    @retry="load"
  >
    <template
      v-if="declined || preview"
      #header
    >
      <AppPageHeader :title="declined ? $t('invitations.declined') : $t('invitations.acceptTitle')">
        <template
          v-if="declined"
          #icon
        >
          <span class="invitation-accept__icon">
            <CircleCheck
              :size="28"
              aria-hidden="true"
            />
          </span>
        </template>
      </AppPageHeader>
    </template>

    <template #empty-action>
      <AppButton
        variant="secondary"
        :to="{ name: 'catalog' }"
      >
        {{ $t('nav.catalog') }}
      </AppButton>
    </template>

    <template #error>
      <AppButton
        variant="secondary"
        :to="{ name: 'catalog' }"
      >
        {{ $t('nav.catalog') }}
      </AppButton>
    </template>

    <template v-if="declined">
      <AppPageSection>
        <AppButton
          variant="secondary"
          :to="{ name: 'catalog' }"
        >
          {{ $t('nav.catalog') }}
        </AppButton>
      </AppPageSection>
    </template>

    <AppPageSection
      v-else-if="preview"
      class="invitation-accept__content"
    >
      <p class="invitation-accept__intro">
        {{
          $t('invitations.acceptIntro', {
            organization: preview.organization_name,
            role: t(`cabinet.role_${preview.role}`),
          })
        }}
      </p>

      <div class="invitation-accept__details">
        <AppBadge :variant="statusVariant(preview.status)">{{ statusLabel }}</AppBadge>
        <span class="invitation-accept__detail">
          {{ $t('invitations.maskedEmail', { email: preview.email }) }}
        </span>
        <span class="invitation-accept__detail">
          {{ $t('invitations.expiresAt') }} {{ formatDateTime(preview.expires_at, locale) }}
        </span>
      </div>

      <template v-if="preview.status === 'pending'">
        <template v-if="auth.isAuthenticated">
          <p
            v-if="actionError"
            class="invitation-accept__error"
            role="alert"
          >
            {{ actionErrorText }}
          </p>
          <div class="invitation-accept__actions">
            <AppButton
              :loading="acting"
              @click="onAccept"
            >
              {{ $t('invitations.accept') }}
            </AppButton>
            <AppButton
              variant="secondary"
              :disabled="acting"
              @click="declineOpen = true"
            >
              {{ $t('invitations.decline') }}
            </AppButton>
          </div>
        </template>
        <template v-else>
          <p class="invitation-accept__intro">{{ $t('invitations.signInToAccept') }}</p>
          <div class="invitation-accept__actions">
            <AppButton
              leading-icon="login"
              @click="goToLogin"
            >
              {{ $t('nav.login') }}
            </AppButton>
            <RouterLink
              class="invitation-accept__link"
              :to="{ name: 'register', query: { redirect: '/invitation' } }"
            >
              {{ $t('invitations.registerToAccept') }}
            </RouterLink>
          </div>
        </template>
      </template>

      <div
        v-else
        class="invitation-accept__status"
      >
        <p class="invitation-accept__intro">{{ $t(`invitations.state_${preview.status}`) }}</p>
        <RouterLink :to="{ name: 'catalog' }">{{ $t('nav.catalog') }}</RouterLink>
      </div>
    </AppPageSection>

    <AppDialog
      v-model="declineOpen"
      :title="$t('invitations.declineTitle')"
      :description="$t('invitations.declineDescription')"
      :persistent="acting"
      size="s"
    >
      <div class="invitation-accept__decline">
        <p
          v-if="actionError"
          class="invitation-accept__error"
          role="alert"
        >
          {{ actionErrorText }}
        </p>
        <div class="invitation-accept__actions">
          <AppButton
            type="button"
            variant="secondary"
            :disabled="acting"
            @click="declineOpen = false"
          >
            {{ $t('common.cancel') }}
          </AppButton>
          <AppButton
            type="button"
            variant="danger"
            :loading="acting"
            @click="onDecline"
          >
            {{ $t('invitations.decline') }}
          </AppButton>
        </div>
      </div>
    </AppDialog>
  </AppPage>
</template>

<style scoped>
.invitation-accept__intro {
  margin: 0;
  color: var(--text-2);
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  transition: var(--theme-transition);
}

.invitation-accept__details {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  padding: var(--space-12);
  border: 1px solid var(--border);
  border-radius: var(--radius-control-m);
  background: var(--surface-2);
  transition: var(--theme-transition);
}

.invitation-accept__detail {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  transition: var(--theme-transition);
}

.invitation-accept__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-12);
}

.invitation-accept__link {
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
}

.invitation-accept__error {
  margin: 0;
  color: var(--danger-text);
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  transition: var(--theme-transition);
}

.invitation-accept__status {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
}

.invitation-accept__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 56px;
  height: 56px;
  border-radius: var(--radius-badge-module-tile);
  background: var(--success-soft);
  color: var(--success);
  transition: var(--theme-transition);
}

.invitation-accept__decline {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
}
</style>
