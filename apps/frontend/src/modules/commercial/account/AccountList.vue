<script setup lang="ts">
import AccountCard from './AccountCard.vue';
import type { CommercialAccountSummary } from '@/shared/types';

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
      <AccountCard
        class="account-list__link"
        :account="account"
        :current="currentId === account.id"
        @activate="emit('activate')"
      />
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

@media (min-width: 768px) {
  .account-list__grid:not(.account-list__grid--single) {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: var(--space-20);
  }
}
</style>
