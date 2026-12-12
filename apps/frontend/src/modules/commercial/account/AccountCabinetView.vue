<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute, useRouter } from 'vue-router';
import { useAccountStore } from '@/core/account/accountStore';
import { useToast } from '@/shared/composables/useToast';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AccountCreateDialog from './AccountCreateDialog.vue';
import AccountList from './AccountList.vue';

const store = useAccountStore();
const toast = useToast();
const route = useRoute();
const router = useRouter();
const { t } = useI18n();

const dialogOpen = ref(false);
const pendingPlanPrice = computed(() =>
  typeof route.query.planPrice === 'string' ? route.query.planPrice : '',
);

onMounted(async () => {
  await store.loadPage(0);
  if (pendingPlanPrice.value === '' || store.errorMessage !== null) {
    return;
  }
  const accountId = store.accounts[0]?.id;
  if (accountId !== undefined) {
    await router.replace({
      name: 'account-billing',
      params: { accountId },
      query: { planPrice: pendingPlanPrice.value },
    });
    return;
  }
  if (store.total === 0) {
    dialogOpen.value = true;
  }
});

function openCreate(): void {
  dialogOpen.value = true;
}

async function onCreated(accountId: string): Promise<void> {
  toast.show(t('cabinet.createSuccess'), 'success');
  if (pendingPlanPrice.value !== '') {
    await router.push({
      name: 'account-billing',
      params: { accountId },
      query: { planPrice: pendingPlanPrice.value },
    });
    return;
  }
  await store.loadPage(0);
}
</script>

<template>
  <AppCollectionPage
    class="cabinet"
    :title="$t('cabinet.title')"
    title-visually-hidden
    width="standard"
    :loading="store.loading"
    :error="store.errorMessage"
    :empty="store.accounts.length === 0 ? $t('cabinet.noAccounts') : null"
    :offset="store.offset"
    :limit="store.limit"
    :total="store.total"
    :pagination-label="t('cabinet.title')"
    @retry="store.loadPage(store.offset)"
    @update:offset="store.loadPage"
  >
    <template #header-actions>
      <AppButton
        leading-icon="plus"
        data-testid="cabinet-create-account"
        @click="openCreate"
      >
        {{ $t('cabinet.create') }}
      </AppButton>
    </template>

    <template
      v-if="pendingPlanPrice !== ''"
      #toolbar
    >
      <p
        class="cabinet__intent"
        role="status"
      >
        {{ $t('cabinet.planIntent') }}
      </p>
    </template>

    <AccountList :accounts="store.accounts" />
  </AppCollectionPage>

  <AccountCreateDialog
    v-model="dialogOpen"
    @created="onCreated"
  />
</template>

<style scoped>
.cabinet__intent {
  margin: 0;
  padding: var(--space-12) var(--space-16);
  border-radius: var(--radius-control-m);
  background: var(--accent-soft);
  color: var(--accent-text);
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  transition: var(--theme-transition);
}
</style>
