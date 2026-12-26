<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import QrCode from '@/shared/ui/media/QrCode.vue';
import { formatMoney } from '@/shared/formatting/money';
import { formatNumber } from '@/shared/formatting/number';
import { formatDateTime } from '@/shared/formatting/date';
import type { Receipt } from '@/shared/types';
import { downloadReceipt, receiptVatLabel } from './receiptDocument';

const props = defineProps<{ receipt: Receipt }>();
const emit = defineEmits<{ close: [] }>();
const { t, te, locale } = useI18n();
const article = ref<HTMLElement>();
const saving = ref(false);
const failed = ref(false);
const title = computed(() => t(`billing.receiptDocument.${props.receipt.type}`));
const fiscal = computed(() => props.receipt.fiscal);
const status = computed(() => {
  if (props.receipt.status !== 'succeeded')
    return t(`billing.receiptDocument.${props.receipt.status}`);
  return t(
    fiscal.value?.qr ? 'billing.receiptDocument.registered' : 'billing.receiptDocument.partial',
  );
});
const registrationTime = computed(() => {
  const date = fiscal.value?.registered_at;
  if (!date) return null;
  const zone = date.slice(-6);
  return `${formatDateTime(date, locale.value, zone)} UTC${zone}`;
});
const details = computed(() => {
  const receipt = props.receipt;
  const data = fiscal.value;
  const rows: [string, string | null | undefined][] = [
    ['storage', data?.storage_number],
    ['document', data?.document_number],
    ['attribute', data?.attribute],
    [
      'taxSystem',
      data?.tax_system_code ? t(`billing.receiptDocument.tax.${data.tax_system_code}`) : null,
    ],
    ['cashbox', data?.cashbox_receipt_id],
    ['externalId', receipt.external_receipt_id],
    ['paymentId', receipt.payment_id],
    ['refundId', receipt.refund_id],
  ];
  return rows.filter(([, value]) => value);
});

function subject(key: string): string {
  const label = `billing.receiptDocument.subject.${key}`;
  return te(label) ? t(label) : key;
}

async function save() {
  if (!article.value || saving.value) return;
  saving.value = true;
  failed.value = false;
  try {
    await downloadReceipt(article.value, title.value, locale.value, props.receipt.id);
  } catch {
    failed.value = true;
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <AppDialog
    :model-value="true"
    :title="title"
    @update:model-value="emit('close')"
  >
    <article
      ref="article"
      class="receipt-document"
      :aria-label="title"
    >
      <header class="receipt-document__header">
        <strong v-if="receipt.test">{{ t('billing.testShop') }}</strong>
        <template v-if="receipt.seller">
          <strong>{{ receipt.seller.name }}</strong>
          <span>{{ t('billing.receiptDocument.inn') }} {{ receipt.seller.inn }}</span>
          <span class="receipt-document__secondary">
            {{ receipt.seller.website }} · {{ receipt.seller.address }}
          </span>
          <span class="receipt-document__secondary">
            {{ receipt.seller.email }} · {{ receipt.seller.phone }}
          </span>
        </template>
        <strong class="receipt-document__amount">
          {{ formatMoney(receipt.amount_minor, receipt.currency, locale) }}
        </strong>
        <span>{{ status }}</span>
        <time
          v-if="registrationTime"
          :datetime="fiscal?.registered_at ?? undefined"
        >
          {{ registrationTime }}
        </time>
        <time
          v-else
          :datetime="receipt.created_at"
          class="receipt-document__secondary"
        >
          {{ t('billing.receiptDocument.created') }}
          {{ formatDateTime(receipt.created_at, locale) }}
        </time>
      </header>
      <ul class="receipt-document__items">
        <li
          v-for="(item, index) in receipt.items"
          :key="index"
          class="receipt-document__item"
        >
          <div class="receipt-document__row">
            <span>{{ item.description }}</span>
            <strong>{{ formatMoney(item.total_minor, item.currency, locale) }}</strong>
          </div>
          <span class="receipt-document__secondary">
            {{ formatNumber(item.quantity, locale) }} ×
            {{ formatMoney(item.unit_amount_minor, item.currency, locale) }} ·
            {{ receiptVatLabel(item.vat_code, t) }} · {{ subject(item.payment_subject) }}
          </span>
        </li>
      </ul>
      <div class="receipt-document__row">
        <strong>{{ t('billing.receiptDocument.total') }}</strong>
        <strong>{{ formatMoney(receipt.amount_minor, receipt.currency, locale) }}</strong>
      </div>
      <span class="receipt-document__secondary">
        {{ t('billing.receiptDocument.cashless') }} · {{ t('billing.receiptDocument.fullPayment') }}
      </span>
      <dl class="receipt-document__details">
        <div
          v-for="[key, value] in details"
          :key="key"
          class="receipt-document__row"
        >
          <dt class="receipt-document__secondary">{{ t(`billing.receiptDocument.${key}`) }}</dt>
          <dd>{{ value }}</dd>
        </div>
      </dl>
      <figure
        v-if="fiscal?.qr"
        class="receipt-document__qr"
      >
        <QrCode
          :value="fiscal.qr"
          :margin="4"
          :size="168"
          :label="t('billing.receiptDocument.verify')"
        />
        <figcaption class="receipt-document__secondary">
          {{ t('billing.receiptDocument.verify') }}
        </figcaption>
      </figure>
    </article>
    <AppErrorState
      v-if="failed"
      :message="t('billing.receiptDocument.downloadError')"
      inline
    />
    <template #footer>
      <AppButton
        :loading="saving"
        @click="save"
      >
        {{ t('billing.receiptDocument.download') }}
      </AppButton>
    </template>
  </AppDialog>
</template>

<style src="./receiptDocument.css"></style>
