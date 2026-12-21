import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, onTestFinished, vi } from 'vitest';
import { createMemoryHistory, createRouter } from 'vue-router';
import { commercialBilling } from '@/core/api';
import { beginSession, endSession } from '@/core/auth/session';
import { ApiResponseError } from '@/shared/api/errors';
import { i18n } from '@/shared/i18n';
import PaymentReturnView from './PaymentReturnView.vue';

const payment = '018f0000-0000-7000-8000-000000000001';
const account = '018f0000-0000-7000-8000-000000000002';
const other = '018f0000-0000-7000-8000-000000000003';
const path = '/payments/return?paymentId=' + payment;
const t = i18n.global.t;
const request = vi.fn<(url: string, init: RequestInit) => Promise<Response>>();

function response(status: string, id = payment, accountId = account): Response {
  return new Response(JSON.stringify({ payment_id: id, account_id: accountId, status }));
}

async function open(url: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/payments/return', name: 'payment-return', component: PaymentReturnView },
      { path: '/cabinet', name: 'cabinet', component: {} },
      { path: '/accounts/:accountId/billing', name: 'account-billing', component: {} },
    ],
  });
  await router.push(url);
  const view = mount(PaymentReturnView, { global: { plugins: [createPinia(), i18n, router] } });
  onTestFinished(() => view.unmount());
  await flushPromises();
  return { view, router };
}

describe('payment return', () => {
  beforeEach(() => {
    request.mockReset();
    vi.stubGlobal('fetch', request);
    beginSession('owner');
  });
  afterEach(() => {
    endSession();
    vi.unstubAllGlobals();
  });

  it('uses only the server status and account, and checks again on request', async () => {
    request.mockResolvedValueOnce(response('pending')).mockResolvedValueOnce(response('succeeded'));
    const { view } = await open(path + '&status=succeeded&accountId=' + other);
    expect(request).toHaveBeenCalledOnce();
    expect(view.text()).toContain(t('billing.paymentReturnPending'));
    expect(view.text()).not.toContain(t('billing.paymentReturnSucceeded'));
    expect(view.get('a[href$="/billing"]').attributes('href')).toBe(
      '/accounts/' + account + '/billing',
    );
    await view.get('button').trigger('click');
    await flushPromises();
    expect(view.text()).toContain(t('billing.paymentReturnSucceeded'));
    expect(view.text()).not.toContain(t('billing.recheckStatus'));
    expect(request).toHaveBeenCalledTimes(2);
    for (const [url, init] of request.mock.calls) {
      expect(new URL(url, location.origin).pathname).toBe(
        '/api/control/me/payments/' + payment + '/return',
      );
      expect(init.method).toBe('GET');
      expect(new Headers(init.headers).get('X-Platform-Expected-Control-User')).toBe('owner');
    }
  });

  it.each(['', '?paymentId=bad', '?paymentId=' + payment + '&paymentId=' + other])(
    'offers the cabinet without guessing a payment for %s',
    async (query) => {
      const { view } = await open('/payments/return' + query);
      expect(request).not.toHaveBeenCalled();
      expect(view.text()).toContain(t('billing.paymentReturnUnavailable'));
      expect(view.get('[data-page-back]').attributes('href')).toBe('/cabinet');
    },
  );

  it.each([403, 404])('clears billing details when access is lost (%s)', async (status) => {
    request
      .mockResolvedValueOnce(response('pending'))
      .mockResolvedValueOnce(
        new Response(JSON.stringify({ error: { code: 'not_found', message: other } }), { status }),
      );
    const { view } = await open(path);
    await view.get('button').trigger('click');
    await flushPromises();
    expect(view.text()).toContain(t('billing.paymentReturnUnavailable'));
    expect(view.html()).not.toContain(other);
    expect(view.find('a[href$="/billing"]').exists()).toBe(false);
    expect(view.get('[data-page-back]').attributes('href')).toBe('/cabinet');
  });

  it('discards late results after navigation and resets on session changes', async () => {
    let finish!: (value: Response) => void;
    request
      .mockReturnValueOnce(
        new Promise((resolve) => {
          finish = resolve;
        }),
      )
      .mockResolvedValueOnce(response('cancelled', other))
      .mockResolvedValueOnce(response('pending', other));
    const { view, router } = await open(path);
    await router.push('/payments/return?paymentId=' + other);
    expect(request.mock.calls[0]?.[1].signal?.aborted).toBe(true);
    finish(response('succeeded'));
    await flushPromises();
    expect(view.text()).toContain(t('billing.paymentReturnCancelled'));
    endSession();
    await flushPromises();
    expect(view.html()).not.toContain(account);
    expect(request).toHaveBeenCalledTimes(2);
    beginSession('new-user');
    await flushPromises();
    expect(view.text()).toContain(t('billing.paymentReturnPending'));
    expect(
      new Headers(request.mock.calls[2]?.[1].headers).get('X-Platform-Expected-Control-User'),
    ).toBe('new-user');
  });

  it('lets the user retry a failed status lookup without reinitiating a payment', async () => {
    request
      .mockResolvedValueOnce(new Response('{}', { status: 503 }))
      .mockResolvedValueOnce(new Response('{}', { status: 503 }))
      .mockResolvedValueOnce(response('succeeded'));
    const { view } = await open(path);
    await vi.waitFor(() => expect(view.text()).toContain(t('common.retry')));
    expect(request).toHaveBeenCalledTimes(2);
    expect(view.find('a[href$="/billing"]').exists()).toBe(false);
    await view.get('button').trigger('click');
    await flushPromises();
    expect(view.text()).toContain(t('billing.paymentReturnSucceeded'));
    expect(request.mock.calls.map(([, init]) => init.method)).toEqual(['GET', 'GET', 'GET']);
  });

  it('cancels the lookup on sign-out and never renders its response for another user', async () => {
    let finish!: (value: Response) => void;
    request
      .mockReturnValueOnce(
        new Promise((resolve) => {
          finish = resolve;
        }),
      )
      .mockResolvedValueOnce(new Response('{}', { status: 404 }));
    const { view } = await open(path);
    endSession();
    expect(request.mock.calls[0]?.[1].signal?.aborted).toBe(true);
    beginSession('other-user');
    await flushPromises();
    finish(response('succeeded'));
    await flushPromises();
    expect(view.text()).toContain(t('billing.paymentReturnUnavailable'));
    expect(view.text()).not.toContain(t('billing.paymentReturnSucceeded'));
    expect(view.html()).not.toContain(account);
  });

  it('rejects mismatched payment IDs, invalid accounts and unknown status codes', async () => {
    for (const invalid of [
      response('pending', other),
      response('pending', payment, 'invalid'),
      response('unknown'),
    ]) {
      request.mockResolvedValueOnce(invalid);
      await expect(
        commercialBilling.paymentReturnStatus(payment, new AbortController().signal),
      ).rejects.toBeInstanceOf(ApiResponseError);
    }
  });
});
