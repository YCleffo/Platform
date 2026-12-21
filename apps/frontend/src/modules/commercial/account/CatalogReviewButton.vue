<script setup lang="ts">
import { computed, onBeforeUnmount, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAccountStore } from '@/core/account/accountStore';
import { commercialAccount } from '@/core/api';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import ReauthenticateDialog from '../security/ReauthenticateDialog.vue';
import { useAccountAction } from './useAccountAction';

const props = defineProps<{ disabled?: boolean }>();
const emit = defineEmits<{ busy: [value: boolean] }>();
const { t } = useI18n();
const toast = useToast();
const store = useAccountStore();
const accountId = computed(() => store.accountDetail?.id ?? '');
const allowed = computed(
  () =>
    store.accountDetail?.permissions.manage_account === true &&
    store.accountDetail.onboarding_state === 'catalog_selection_pending',
);
const { perform, busy, error, reauthOpen, resume, cancel } = useAccountAction(
  accountId,
  () => store.refreshAccount(accountId.value),
  [],
);

watch(busy, (value) => emit('busy', value), { flush: 'sync' });
onBeforeUnmount(() => {
  if (busy.value) emit('busy', false);
});

async function confirm(): Promise<void> {
  if (!allowed.value || busy.value || props.disabled) return;
  const completed = await perform((id) => commercialAccount.reviewCatalog(id));
  if (completed) toast.show(t('billing.catalogReviewed'), 'success');
  else if (error.value) toast.show(resolveErrorMessage(error.value), 'error');
}
</script>

<template>
  <AppButton
    v-if="allowed"
    type="button"
    variant="secondary"
    :disabled="disabled"
    :loading="busy"
    @click="confirm"
  >
    {{ $t('billing.confirmCatalog') }}
  </AppButton>
  <ReauthenticateDialog
    v-if="reauthOpen"
    v-model="reauthOpen"
    @authenticated="resume"
    @cancelled="cancel"
  />
</template>
