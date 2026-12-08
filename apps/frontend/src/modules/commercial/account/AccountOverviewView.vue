<script setup lang="ts">
import { useAccountStore } from '@/core/account/accountStore';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AccountDetailsPanel from './AccountDetailsPanel.vue';
import AccountStatus from './AccountStatus.vue';

const store = useAccountStore();
</script>

<template>
  <div
    v-if="store.accountDetail"
    class="overview"
  >
    <AppPageSection :title="$t('account.details')">
      <AccountDetailsPanel :account="store.accountDetail" />
    </AppPageSection>
    <AppPageSection :title="$t('cabinet.status')">
      <AccountStatus
        :status="store.accountDetail.status"
        :onboarding-state="store.accountDetail.onboarding_state"
      />
    </AppPageSection>
  </div>
</template>

<style scoped>
.overview {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-16);
  min-width: 0;
}

@media (min-width: 768px) {
  .overview {
    grid-template-columns: minmax(0, 3fr) minmax(0, 2fr);
    gap: var(--space-20);
    align-items: start;
  }
}
</style>
