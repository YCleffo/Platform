import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import { beforeEach, describe, expect, it, onTestFinished, vi } from 'vitest';
import { ApiError } from '@/shared/api/errors';
import { i18n } from '@/shared/i18n';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import OperatorPaymentsView from './OperatorPaymentsView.vue';
import OperatorAnalyticsView from './OperatorAnalyticsView.vue';
import { operatorEpoch, operatorIdentity } from './session';

const http = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }));
vi.mock('./session', async () => {
  const { ref } = await import('vue');
  return {
    operatorHttp: http,
    operatorIdentity: ref({ finance: true, privacy: true }),
    operatorEpoch: ref(1),
  };
});

const seller = {
  name: 'Test company',
  inn: '9876543210',
  ogrn: '9876543210127',
  phone: '+70000000000',
  address: 'Example address',
  website: 'https://platform.example',
  email: 'merchant@example.test',
};
const payment = {
  provider: 'yookassa',
  revision: 1,
  enabled: true,
  shop_id: '100500',
  has_key: true,
  verified_at: '2026-12-01T10:00:00Z',
  test: true,
  methods: ['bank_card', 'sbp'],
  vat_code: 11,
  tax_system_code: 1,
  payment_subject: 'service',
  fiscal_provider: 'atol',
  publication_id: '019c0000-0000-7000-8000-000000000001',
  seller,
};
const counter = {
  provider: 'yandex_metrica',
  enabled: false,
  revision: 0,
  counter_id: null,
  property_id: null,
  report_enabled: false,
  publication_id: null,
  seller: null,
};

async function view(component: typeof OperatorPaymentsView | typeof OperatorAnalyticsView) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component },
      { path: '/legal/:id?/:document?', name: 'legal', component },
    ],
  });
  await router.push('/');
  const wrapper = mount(component, {
    global: { plugins: [createPinia(), i18n, router], stubs: { Teleport: true } },
  });
  onTestFinished(() => wrapper.unmount());
  await flushPromises();
  return wrapper;
}

describe('Operator integrations', () => {
  beforeEach(() => {
    http.get.mockReset();
    http.put.mockReset();
    operatorIdentity.value = {
      user: { id: 'one', email: 'operator@example.test' },
      finance: true,
      privacy: true,
      catalog: false,
    };
  });

  it('publishes the merchant documents before credentials exist and keeps checkout disabled', async () => {
    const empty = {
      ...payment,
      enabled: false,
      revision: 0,
      shop_id: null,
      test: null,
      has_key: false,
      vat_code: null,
      tax_system_code: null,
      payment_subject: null,
      publication_id: null,
      verified_at: null,
      fiscal_provider: null,
      methods: [],
    };
    http.get.mockResolvedValue({ items: [empty] });
    http.put.mockResolvedValue({ ...empty, publication_id: payment.publication_id });
    const wrapper = await view(OperatorPaymentsView);
    const publish = () =>
      wrapper
        .findAll('button')
        .find((button) => button.text() === i18n.global.t('operator.payments.publishDocuments'))!;
    expect(publish().attributes('disabled')).toBeDefined();
    await wrapper.get('#seller-publication').setValue(true);
    expect(publish().attributes('disabled')).toBeUndefined();
    await publish().trigger('click');
    await flushPromises();
    expect(http.put).toHaveBeenCalledOnce();
    expect(http.put.mock.calls[0]?.[1]).toEqual({
      action: 'publish_documents',
      revision: 0,
      publication_id: null,
      seller,
    });
    expect(wrapper.text()).toContain(i18n.global.t('operator.payments.published'));
    expect(
      wrapper.get('a[href="/legal/' + payment.publication_id + '/offer"]').attributes('target'),
    ).toBe('_blank');
    expect(wrapper.get('form button[type="submit"]').attributes('disabled')).toBeDefined();
  });

  it('updates the stored shop once, clears the new secret and never sends it as a field on later changes', async () => {
    http.get.mockResolvedValue({ items: [payment] });
    http.put.mockResolvedValue({ ...payment, revision: 2 });
    const wrapper = await view(OperatorPaymentsView);
    const field = wrapper.get<HTMLInputElement>('#payment-secret');
    expect(wrapper.text()).not.toContain(i18n.global.t('operator.payments.noProviders'));
    expect(field.element.value).toBe('');
    await field.setValue('test_rotate_key_only');
    await wrapper.get('#seller-publication').setValue(true);
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(http.put).toHaveBeenCalledOnce();
    expect(http.put.mock.calls[0]?.[0]).toBe('/operator/payment-providers/yookassa');
    expect(http.put.mock.calls[0]?.[1]).toMatchObject({
      shop_id: '100500',
      revision: 1,
      secret_key: 'test_rotate_key_only',
      seller,
    });
    expect(field.element.value).toBe('');
    expect(wrapper.text()).toContain(i18n.global.t('operator.payments.saved'));
    expect(wrapper.text()).not.toContain(i18n.global.t('operator.payments.noProviders'));
    await wrapper.get('#seller-publication').setValue(true);
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(http.put.mock.calls[1]?.[1]).not.toHaveProperty('secret_key');
    expect(http.put.mock.calls[1]?.[1].revision).toBe(2);
  });

  it('blocks a different shop without a new key and discards secrets after permission revocation', async () => {
    http.get.mockResolvedValue({ items: [payment] });
    const wrapper = await view(OperatorPaymentsView);
    await wrapper.get('#payment-shop').setValue('100501');
    await wrapper.get('#seller-publication').setValue(true);
    await wrapper.get('form').trigger('submit');
    expect(http.put).not.toHaveBeenCalled();
    await wrapper.get('#payment-secret').setValue('test_new_shop_secret');
    operatorIdentity.value!.finance = false;
    await flushPromises();
    expect(wrapper.find('#payment-secret').exists()).toBe(false);
    expect(wrapper.text()).not.toContain('100501');
  });

  it('keeps the operation key on a repeat after a failed verification and uses a new one after an edit', async () => {
    http.get.mockResolvedValue({ items: [payment] });
    http.put.mockRejectedValue(new ApiError(502, 'provider_authentication_failed', 'remote error'));
    const wrapper = await view(OperatorPaymentsView);
    await wrapper.get('#seller-publication').setValue(true);
    await wrapper.get('#payment-secret').setValue('bad_fixture_credential');
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(wrapper.text()).toContain(i18n.global.t('operator.payments.badKey'));
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(http.put.mock.calls[1]?.[2].idempotencyKey).toBe(
      http.put.mock.calls[0]?.[2].idempotencyKey,
    );
    await wrapper.get('#payment-secret').setValue('new_fixture_credential');
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(http.put.mock.calls[2]?.[2].idempotencyKey).not.toBe(
      http.put.mock.calls[0]?.[2].idempotencyKey,
    );
  });

  it('does not apply an older account response after a session change', async () => {
    let resolve!: (value: { items: (typeof payment)[] }) => void;
    http.get
      .mockReturnValueOnce(
        new Promise((done) => {
          resolve = done;
        }),
      )
      .mockResolvedValue({ items: [] });
    const wrapper = await view(OperatorPaymentsView);
    operatorEpoch.value += 1;
    await flushPromises();
    resolve({ items: [payment] });
    await flushPromises();
    expect(wrapper.find('#payment-secret').exists()).toBe(false);
    expect(wrapper.text()).not.toContain('100500');
  });

  it('switches counter providers, separates a GA property from the public measurement ID and sends no token for collection only', async () => {
    http.get.mockResolvedValue({
      items: [counter, { ...counter, provider: 'google_analytics', seller }],
    });
    http.put.mockResolvedValue({
      ...counter,
      provider: 'google_analytics',
      seller,
      revision: 1,
      enabled: true,
      counter_id: 'G-1234567',
    });
    const wrapper = await view(OperatorAnalyticsView);
    const provider = wrapper.getComponent(AppDropdown);
    provider.vm.$emit('update:modelValue', 'google_analytics');
    await flushPromises();
    expect(wrapper.find('#site-property-id').exists()).toBe(true);
    await wrapper.get('#site-counter-id').setValue('G-1234567');
    await wrapper.get('#seller-publication').setValue(true);
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(http.put.mock.calls[0]?.[0]).toBe('/operator/site-analytics/google_analytics');
    expect(http.put.mock.calls[0]?.[1]).toMatchObject({
      counter_id: 'G-1234567',
      property_id: null,
      enabled: true,
    });
    expect(http.put.mock.calls[0]?.[1]).not.toHaveProperty('report_key');
    expect(http.get).toHaveBeenCalledOnce();
  });
});
