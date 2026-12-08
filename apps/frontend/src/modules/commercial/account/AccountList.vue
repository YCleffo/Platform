<script setup lang="ts">
import AccountCard from './AccountCard.vue';
import type { CommercialAccountSummary } from '@/shared/types';

defineProps<{ accounts: CommercialAccountSummary[] }>();
</script>

<template>
  <div class="account-list__grid">
    <RouterLink
      v-for="account in accounts"
      :key="account.id"
      class="account-list__link"
      :to="{ name: 'account-overview', params: { accountId: account.id } }"
    >
      <AccountCard :account="account" />
    </RouterLink>
  </div>
</template>

<style scoped>
.account-list__grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-16);
  min-width: 0;
}

.account-list__link {
  display: block;
  color: inherit;
  border-radius: var(--radius-card-m);
  transition: var(--theme-transition);
}

.account-list__link:hover {
  text-decoration: none;
}

.account-list__link:focus-visible {
  outline: 1px solid var(--focus-border);
  outline-offset: 2px;
  box-shadow: none;
  transition: var(--theme-transition);
}

@media (min-width: 768px) {
  .account-list__grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: var(--space-20);
  }
}
</style>
