<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { getSessionPrincipal, sessionEpoch } from '@/core/auth/session';
import { useI18n } from 'vue-i18n';
import { useRoute, useRouter } from 'vue-router';
import { useAccountStore } from '@/core/account/accountStore';
import { useCommercialAccountList } from '@/core/account/useCommercialAccountList';
import { accountDestination } from './accountPresentation';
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

// The filtered picker must never replace the unfiltered cabinet or switcher data.
const eligible = reactive(useCommercialAccountList(undefined, 'billing.manage'));
const page = computed(() => (pendingPlanPrice.value ? eligible : store));
let revision = 0;

async function loadPage(offset: number): Promise<void> {
  const request = ++revision;
  const price = pendingPlanPrice.value;
  if (!getSessionPrincipal()) return;
  await page.value.loadPage(offset);
  if (request !== revision || !price || eligible.errorMessage || !getSessionPrincipal()) return;
  const [only] = eligible.accounts;
  if (eligible.total === 1 && eligible.accounts.length === 1 && only) {
    await router.replace(accountDestination(only.id, price));
  }
}

watch(
  [sessionEpoch, pendingPlanPrice],
  (_next, _previous, onCleanup) => {
    onCleanup(() => {
      revision += 1;
      eligible.clear();
    });
    dialogOpen.value = false;
    if (route.name === 'cabinet') void loadPage(0);
  },
  { immediate: true, flush: 'sync' },
);

function openCreate(): void {
  dialogOpen.value = true;
}

async function onCreated(accountId: string): Promise<void> {
  toast.show(t('cabinet.createSuccess'), 'success');
  if (pendingPlanPrice.value !== '') {
    await router.push(accountDestination(accountId, pendingPlanPrice.value));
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
    :loading="page.loading"
    :error="page.errorMessage"
    :empty="
      page.accounts.length === 0
        ? $t(pendingPlanPrice ? 'cabinet.noBillingAccounts' : 'cabinet.noAccounts')
        : null
    "
    :offset="page.offset"
    :limit="page.limit"
    :total="page.total"
    :pagination-label="t('cabinet.title')"
    @retry="loadPage(page.offset)"
    @update:offset="loadPage"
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

    <AccountList
      :accounts="page.accounts"
      :plan-price="pendingPlanPrice"
    />
    <template #overlays>
      <AccountCreateDialog
        v-model="dialogOpen"
        @created="onCreated"
      />
    </template>
  </AppCollectionPage>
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
