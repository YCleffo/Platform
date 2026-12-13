<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppAvatar from '@/shared/ui/surfaces/AppAvatar.vue';
import AppNavLink from '@/shared/ui/navigation/AppNavLink.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AccountStatus from './AccountStatus.vue';
import { roleVariant } from './accountPresentation';
import type { CommercialAccountSummary } from '@/shared/types';

defineProps<{ account: CommercialAccountSummary; current: boolean; compact?: boolean }>();
const emit = defineEmits<{ activate: [] }>();

const { t } = useI18n();
</script>

<template>
  <AppNavLink
    class="account-link"
    :to="{ name: 'account-overview', params: { accountId: account.id } }"
    :current="current"
    @activate="emit('activate')"
  >
    <AppCard
      :padding="compact ? 'compact' : 'default'"
      interactive
      class="account"
    >
      <div class="account__head">
        <AppAvatar :name="account.display_name" />
        <div class="account__identity">
          <p class="account__name">{{ account.display_name }}</p>
          <p
            v-if="!compact"
            class="account__code"
          >
            {{ account.code }}
          </p>
        </div>
      </div>
      <div class="account__meta">
        <AppBadge :variant="roleVariant(account.role)">
          {{ t(`cabinet.role_${account.role}`) }}
        </AppBadge>
        <AccountStatus
          :status="account.status"
          :onboarding-state="compact ? undefined : account.onboarding_state"
        />
      </div>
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

.account {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--gap-m);
}

.account__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-12);
}

.account__meta {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-8);
}

.account__identity {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-4);
  flex: 1 1 min(8rem, 100%);
  min-width: 0;
}

.account__name {
  font-size: var(--type-body-large-emphasis-size);
  letter-spacing: var(--type-body-large-emphasis-tracking);
  line-height: var(--type-body-large-emphasis-line);
  font-weight: var(--type-body-large-emphasis-weight);
  color: var(--text-1);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  transition: var(--theme-transition);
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
