<script setup lang="ts">
import AccountCard from './AccountCard.vue';
import type { CommercialAccountSummary } from '@/shared/types';

defineProps<{
  accounts: readonly CommercialAccountSummary[];
  currentId?: string;
  planPrice?: string;
  singleColumn?: boolean;
}>();

const emit = defineEmits<{ activate: [] }>();
</script>

<template>
  <ul
    class="app-card-grid"
    :class="{ 'app-card-grid--single': singleColumn }"
    role="list"
  >
    <li
      v-for="account in accounts"
      :key="account.id"
    >
      <AccountCard
        class="account-list__link"
        :account="account"
        :plan-price="planPrice"
        :current="currentId === account.id"
        @activate="emit('activate')"
      />
    </li>
  </ul>
</template>
