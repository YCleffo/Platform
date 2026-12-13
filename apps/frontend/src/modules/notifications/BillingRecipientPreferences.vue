<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { notificationsApi, type BillingRecipientStatus } from '@/shared/api/notificationsApi';
import { writeClipboardText } from '@/shared/browser/clipboard';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppSettingsRow from '@/shared/ui/settings/AppSettingsRow.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';

const props = defineProps<{ organizationId: string }>();
const emit = defineEmits<{ revoked: [] }>();
const { t } = useI18n();
const toast = useToast();
const open = ref(false);
const pending = ref(false);
const confirming = ref(false);
const status = ref<BillingRecipientStatus | null>(null);
const error = ref('');
const confirm = computed(() => status.value?.status === 'pending');
const actionLabel = computed(() =>
  t(confirm.value ? 'billingRecipient.confirm' : 'billingRecipient.stop'),
);
let request: AbortController | undefined;

async function refresh() {
  if (pending.value || !open.value) return;
  request?.abort();
  request = new AbortController();
  const signal = request.signal;
  pending.value = true;
  error.value = '';
  status.value = null;
  try {
    const result = await notificationsApi.billingRecipient(props.organizationId, signal);
    if (!signal.aborted) status.value = result;
  } catch (failure) {
    if (!signal.aborted) error.value = resolveErrorMessage(failure);
  } finally {
    if (!signal.aborted) pending.value = false;
  }
}
async function copy(address: string) {
  const copied = await writeClipboardText(address);
  if (request?.signal.aborted) return;
  if (copied) toast.success(t('menus.copiedText'));
  else toast.error(t('menus.clipboardUnavailable'));
}
async function submit() {
  const current = status.value;
  if (
    pending.value ||
    !confirming.value ||
    !current ||
    current.status === 'disabled' ||
    !current.bindingId
  )
    return;
  const { signal } = request!;
  confirming.value = false;
  pending.value = true;
  const accepting = confirm.value;
  try {
    if (accepting)
      await notificationsApi.confirmBillingRecipient(props.organizationId, current.bindingId);
    else await notificationsApi.revokeBillingRecipient(props.organizationId, current.bindingId);
  } catch (failure) {
    if (!signal.aborted) error.value = resolveErrorMessage(failure);
  } finally {
    if (!signal.aborted) {
      pending.value = false;
      if (!accepting) emit('revoked');
      if (!error.value) await refresh();
    }
  }
}
watch(open, (shown) => {
  if (shown) void refresh();
  else {
    request?.abort();
    status.value = null;
    confirming.value = false;
  }
});
onBeforeUnmount(() => request?.abort());
</script>

<template>
  <AppSettingsSection>
    <AppDisclosure
      v-model="open"
      :disabled="pending"
      :label="t('billingRecipient.title')"
    >
      <template
        #actions
        v-if="open"
      >
        <AppButton
          icon="restart"
          variant="secondary"
          :label="t('common.refresh')"
          :disabled="pending"
          @click="refresh"
        />
      </template>
      <AppContentState
        v-if="open"
        :loading="pending"
        :error="error"
        retry
        compact
        @retry="refresh"
      >
        <p v-if="status?.status === 'disabled'">{{ t('billingRecipient.disabled') }}</p>
        <template v-else-if="status">
          <AppSettingsRow
            :label="t('billingRecipient.address')"
            :description="t('billingRecipient.send')"
            control-width="full"
          >
            <AppInput
              id="billing-recipient-code"
              :label="t('billingRecipient.address')"
              hide-label
              :model-value="status.address"
              readonly
            >
              <template #trailing>
                <AppButton
                  icon="copy"
                  variant="ghost"
                  :label="t('menus.copy')"
                  @click="copy(status.address)"
                />
              </template>
            </AppInput>
          </AppSettingsRow>
          <AppSettingsRow :label="t('billingRecipient.' + status.status)">
            <AppButton
              v-if="status.bindingId"
              :variant="confirm ? 'primary' : 'secondary'"
              @click="confirming = true"
            >
              {{ actionLabel }}
            </AppButton>
          </AppSettingsRow>
        </template>
      </AppContentState>
    </AppDisclosure>
    <AppConfirmDialog
      v-model="confirming"
      :title="actionLabel"
      :confirm-label="actionLabel"
      :danger="!confirm"
      :description="
        t(confirm ? 'billingRecipient.confirmDescription' : 'billingRecipient.stopDescription')
      "
      @confirm="submit"
    />
  </AppSettingsSection>
</template>
