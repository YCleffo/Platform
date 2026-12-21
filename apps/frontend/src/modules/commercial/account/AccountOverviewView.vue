<script setup lang="ts">
import { useAccountStore } from '@/core/account/accountStore';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AccountDetailsPanel from './AccountDetailsPanel.vue';
import CatalogReviewButton from './CatalogReviewButton.vue';

const store = useAccountStore();
</script>

<template>
  <AppPageSection
    v-if="store.accountDetail"
    class="overview"
    :title="$t('account.details')"
  >
    <template #actions>
      <CatalogReviewButton />
    </template>
    <AccountDetailsPanel :account="store.accountDetail" />
  </AppPageSection>
</template>
