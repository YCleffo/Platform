import { mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { describe, expect, it, onTestFinished } from 'vitest';
import { isReceipt } from '@/shared/api/guards';
import { i18n } from '@/shared/i18n';
import { formatMoney } from '@/shared/formatting/money';
import type { Receipt } from '@/shared/types';
import ReceiptDialog from './ReceiptDialog.vue';
import { receiptHtml, receiptVatLabel } from './receiptDocument';

const receipt: Receipt = {
  id: 'receipt-id',
  payment_id: 'payment-id',
  refund_id: 'refund-id',
  type: 'refund',
  test: false,
  status: 'succeeded',
  external_receipt_id: 'external-id',
  amount_minor: 1050,
  currency: 'RUB',
  created_at: '2026-12-01T10:00:00+00:00',
  completed_at: '2026-12-01T10:02:00+00:00',
  seller: {
    name: 'Поставщик',
    inn: '9876543210',
    ogrn: '9876543210127',
    phone: '+70000000000',
    address: 'Тестовый адрес',
    website: 'https://platform.example',
    email: 'merchant@example.test',
  },
  items: [
    {
      description: 'Период <img src=x onerror=alert(1)>',
      quantity: 2,
      unit_amount_minor: 525,
      total_minor: 1050,
      currency: 'RUB',
      vat_code: 11,
      payment_subject: 'service',
      payment_mode: 'full_payment',
    },
  ],
  fiscal: {
    registered_at: '2026-12-01T13:02:00+03:00',
    storage_number: '9288000100115785',
    document_number: '57',
    attribute: '2617603921',
    tax_system_code: 1,
    cashbox_receipt_id: null,
    qr: 't=20261201T1302&s=10.50&fn=9288000100115785&i=57&fp=2617603921&n=2',
  },
};

const t = i18n.global.t;

function openReceipt(data: Receipt) {
  const wrapper = mount(ReceiptDialog, {
    props: { receipt: data },
    global: { plugins: [createPinia(), i18n], stubs: { Teleport: true } },
  });
  onTestFinished(() => wrapper.unmount());
  return wrapper;
}

describe('receipt presentation and export', () => {
  it('renders the confirmed return at the register time and exports the same content without active markup', () => {
    const wrapper = openReceipt(receipt);
    const article = wrapper.get('article').element as HTMLElement;
    expect(wrapper.text()).toContain(t('billing.receiptDocument.refund'));
    expect(article.textContent).not.toContain(t('billing.receiptDocument.refund'));
    expect(article.textContent).toContain('UTC+03:00');
    expect(article.textContent).toContain('9288000100115785');
    expect(article.textContent).toContain('9876543210');
    expect(article.textContent).toContain(formatMoney(1050, 'RUB', i18n.global.locale.value));
    expect(article.textContent).toContain(receiptVatLabel(11, t));
    expect(article.querySelector('svg')?.getAttribute('aria-label')).toBe(
      t('billing.receiptDocument.verify'),
    );
    const title = t('billing.receiptDocument.refund');
    const html = receiptHtml(article, title, 'ru', 'data:font/woff2;base64,AA==');
    const parsed = new DOMParser().parseFromString(html, 'text/html');
    expect(parsed.documentElement.lang).toBe('ru');
    expect(parsed.querySelector('style')?.textContent).toContain('font-family: Inter');
    expect(parsed.querySelector('style')?.textContent).toContain('@media print');
    expect(parsed.querySelector('meta[http-equiv]')?.getAttribute('content')).toContain(
      "default-src 'none'",
    );
    expect(parsed.querySelector('h1')?.textContent).toBe(title);
    expect(parsed.body.textContent).toBe(title + article.textContent);
    expect(parsed.querySelector('script, img, iframe, a, button, form')).toBeNull();
    expect(parsed.querySelector('svg path')).not.toBeNull();
  });

  it('marks a test transaction on screen and in the standalone file', () => {
    const wrapper = openReceipt({ ...receipt, test: true });
    const article = wrapper.get('article').element as HTMLElement;
    expect(article.textContent).toContain(t('billing.testShop'));
    expect(receiptHtml(article, 'Чек', 'ru', 'data:font/woff2;base64,AA==')).toContain(
      t('billing.testShop'),
    );
    expect(isReceipt({ ...receipt, test: 'true' })).toBe(false);
    expect(isReceipt({ ...receipt, test: null })).toBe(true);
  });

  it.each(['pending', 'canceled'] as const)(
    'does not present a QR code or a registration time for %s',
    (status) => {
      const data = { ...receipt, status, fiscal: null, completed_at: null };
      const wrapper = openReceipt(data);
      expect(wrapper.get('article').text()).toContain(t(`billing.receiptDocument.${status}`));
      expect(wrapper.find('article svg').exists()).toBe(false);
      expect(wrapper.get('time').attributes('datetime')).toBe(receipt.created_at);
    },
  );

  it('distinguishes a historic receipt with missing fiscal details', () => {
    const wrapper = openReceipt({ ...receipt, fiscal: null });
    expect(wrapper.get('article').text()).toContain(t('billing.receiptDocument.partial'));
    expect(wrapper.find('article svg').exists()).toBe(false);
  });

  it('rejects invalid source, inconsistent totals, currencies and fiscal statuses', () => {
    expect(isReceipt(receipt)).toBe(true);
    expect(isReceipt({ ...receipt, type: 'payment' })).toBe(false);
    expect(isReceipt({ ...receipt, refund_id: null })).toBe(false);
    expect(isReceipt({ ...receipt, status: 'pending' })).toBe(false);
    expect(isReceipt({ ...receipt, amount_minor: 1051 })).toBe(false);
    expect(isReceipt({ ...receipt, currency: 'USD' })).toBe(false);
    expect(isReceipt({ ...receipt, items: [{ ...receipt.items[0], quantity: 3 }] })).toBe(false);
    expect(
      isReceipt({ ...receipt, fiscal: { ...receipt.fiscal, qr: 'https://other.invalid' } }),
    ).toBe(false);
  });

  it.each([
    [1, ''],
    [2, '0%'],
    [3, '10%'],
    [4, '20%'],
    [5, '10/110'],
    [6, '20/120'],
    [7, '5%'],
    [8, '7%'],
    [9, '5/105'],
    [10, '7/107'],
    [11, '22%'],
    [12, '22/122'],
  ] as const)('shows tax code %i', (code, rate) => {
    expect(receiptVatLabel(code, t)).toBe(
      rate ? t('billing.receiptDocument.vat', { rate }) : t('billing.receiptDocument.noVat'),
    );
  });
});
