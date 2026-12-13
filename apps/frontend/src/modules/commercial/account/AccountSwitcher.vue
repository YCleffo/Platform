<script setup lang="ts">
import { ref } from 'vue';
import { useCommercialAccountList } from '@/core/account/useCommercialAccountList';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppMetadataList from '@/shared/ui/surfaces/AppMetadataList.vue';
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';
import AccountList from './AccountList.vue';

defineProps<{
  currentId: string;
  currentName: string;
}>();

const open = ref(false);
const { accounts, total, limit, offset, loading, errorMessage, loadPage } =
  useCommercialAccountList(open);
</script>

<template>
  <AppButton
    leading-icon="chevron-down"
    variant="secondary"
    :label="`${$t('account.switchAccount')} ${currentName}`"
    aria-haspopup="dialog"
    :aria-expanded="open"
    @click="open = true"
  >
    {{ $t('account.switchAccount') }}
  </AppButton>
  <AppDialog
    v-model="open"
    :title="$t('account.switchAccount')"
  >
    <div class="account-switcher">
      <AppMetadataList
        :items="[{ label: $t('account.currentAccount'), value: currentName }]"
        :columns="1"
      />
      <AppContentState
        :loading="loading"
        loading-variant="list"
        :loading-lines="3"
        :error="errorMessage"
        :empty="accounts.length === 0 ? $t('cabinet.noAccounts') : null"
        compact
        retry
        @retry="loadPage(offset)"
      >
        <AppScrollArea
          v-slot="{ viewport }"
          :label="$t('account.switchAccount')"
          compact
        >
          <div
            v-bind="viewport"
            class="account-switcher__list"
          >
            <AccountList
              :accounts="accounts"
              :current-id="currentId"
              single-column
              @activate="open = false"
            />
          </div>
        </AppScrollArea>
      </AppContentState>
      <AppPagination
        v-if="!errorMessage"
        :offset="offset"
        :limit="limit"
        :total="total"
        :loading="loading"
        :label="$t('account.switchAccount')"
        @update:offset="loadPage"
      />
    </div>
  </AppDialog>
</template>

<style scoped>
.account-switcher {
  display: grid;
  gap: var(--space-12);
}

.account-switcher__list {
  max-block-size: 50dvh;
}
</style>
