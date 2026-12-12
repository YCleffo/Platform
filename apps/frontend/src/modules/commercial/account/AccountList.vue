<script setup lang="ts">
import AccountCard from './AccountCard.vue';
import type { CommercialAccountSummary } from '@/shared/types';
import AppNavLink from '@/shared/ui/navigation/AppNavLink.vue';

defineProps<{
  accounts: readonly CommercialAccountSummary[];
  currentId?: string;
  singleColumn?: boolean;
}>();

const emit = defineEmits<{ activate: [] }>();
</script>

<template>
  <ul
    class="account-list__grid"
    :class="{ 'account-list__grid--single': singleColumn }"
    role="list"
  >
    <li
      v-for="account in accounts"
      :key="account.id"
    >
      <AppNavLink
        class="account-list__link"
        :to="{ name: 'account-overview', params: { accountId: account.id } }"
        :current="currentId === account.id"
        @activate="emit('activate')"
      >
        <AccountCard :account="account" />
      </AppNavLink>
    </li>
  </ul>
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

.account-list__link[aria-current='page'] {
  outline: var(--control-stroke) solid var(--accent);
  outline-offset: var(--focus-inset);
}

.account-list__link:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}

@media (min-width: 768px) {
  .account-list__grid:not(.account-list__grid--single) {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: var(--space-20);
  }
}
</style>
