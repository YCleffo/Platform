<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppAvatar from '@/shared/ui/surfaces/AppAvatar.vue';
import AppNavLink from '@/shared/ui/navigation/AppNavLink.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AccountStatus from './AccountStatus.vue';
import { accountDestination, roleVariant } from './accountPresentation';
import type { CommercialAccountSummary } from '@/shared/types';

defineProps<{
  account: CommercialAccountSummary;
  current: boolean;
  compact?: boolean;
  planPrice?: string;
}>();
const emit = defineEmits<{ activate: [] }>();

const { t } = useI18n();
</script>

<template>
  <AppNavLink
    class="account-link"
    :to="accountDestination(account.id, planPrice)"
    :current="current"
    @activate="emit('activate')"
  >
    <AppCard
      :padding="compact ? 'compact' : 'default'"
      interactive
      class="account"
      :heading="account.display_name"
      heading-as="p"
    >
      <template #leading>
        <AppAvatar :name="account.display_name" />
      </template>
      <template
        v-if="!compact"
        #subtitle
      >
        <p class="account__code">
          {{ account.code }}
        </p>
      </template>
      <template #meta>
        <AppBadge :variant="roleVariant(account.role)">
          {{ t(`cabinet.role_${account.role}`) }}
        </AppBadge>
        <AccountStatus
          :status="account.status"
          :onboarding-state="compact ? undefined : account.onboarding_state"
        />
      </template>
    </AppCard>
  </AppNavLink>
</template>

<style scoped>
.account-link {
  display: block;
  color: inherit;
  border-radius: var(--radius-card-m);
  transition: var(--theme-transition);
}

.account-link:hover {
  text-decoration: none;
}

.account-link[aria-current='page'] {
  outline: var(--control-stroke) solid var(--accent);
  outline-offset: var(--focus-inset);
}

.account-link:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}

.account__code {
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  color: var(--text-3);
  font-family: var(--font-mono);
  transition: var(--theme-transition);
}
</style>
