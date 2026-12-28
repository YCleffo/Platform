import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { createMemoryHistory } from 'vue-router';
import { createAppRouter } from '@/app/router';
import { i18n } from '@/shared/i18n';

const password = 'Synthetic-confirmation-07';
const token = 'fixture-link-token';
const failed = (code: string, status = 400) =>
  Response.json({ error: { code, message: 'Not a display message' } }, { status });
const t = i18n.global.t;

enableAutoUnmount(afterEach);
afterEach(() => {
  vi.unstubAllGlobals();
  sessionStorage.clear();
});

async function open(path: string) {
  const fetch = vi.fn<typeof window.fetch>(async () => Response.json({ status: 'verified' }));
  vi.stubGlobal('fetch', fetch);
  const pinia = createPinia();
  setActivePinia(pinia);
  const router = createAppRouter(createMemoryHistory());
  await router.push(path);
  const record = router.currentRoute.value.matched.at(-1)!;
  const component = record.components!.default!;
  const props = record.props.default;
  const page = mount(component, {
    props: typeof props === 'object' ? props : {},
    global: { plugins: [pinia, router, i18n] },
  });
  await flushPromises();
  expect(fetch.mock.calls.length).toBe(0);
  const submit = async (value: string, confirmation = value) => {
    const inputs = page.findAll('input[autocomplete="new-password"]');
    expect(inputs).toHaveLength(2);
    await inputs[0]!.setValue(value);
    await inputs[1]!.setValue(confirmation);
    await page.get('form').trigger('submit');
  };
  return { page, router, fetch, submit };
}

describe('Commercial password links', () => {
  it.each([
    ['/forgot-password', '/api/control/auth/password/reset/request'],
    ['/resend-verification', '/api/control/auth/verification/resend'],
  ])('keeps %s independent of registration and its redirect', async (path, endpoint) => {
    const { page, fetch } = await open(path + '?redirect=/cabinet');
    const email = 'owner@example.test';
    expect(page.get('a[href="/login"]').text()).toBe(t('nav.login'));
    expect(page.find('a[href="/resend-verification"]').exists()).toBe(false);
    await page.get('input').setValue(email);
    fetch.mockResolvedValueOnce(Response.json({ status: 'accepted' }, { status: 202 }));
    await page.get('form').trigger('submit');
    await flushPromises();
    expect(fetch).toHaveBeenCalledTimes(1);
    const [url, options] = fetch.mock.calls[0]!;
    expect(url).toBe(location.origin + endpoint);
    expect(JSON.parse(String(options?.body))).toEqual({ email });
    expect(page.get('a[href="/login"]').text()).toBe(t('nav.login'));
    expect(page.find('button').exists()).toBe(false);
  });

  it('requests a registration link once using only the address and active locale', async () => {
    const { page, fetch } = await open('/register?redirect=/cabinet');
    const email = 'owner@example.test';
    const form = page.get('form');
    expect(page.findAll('input')).toHaveLength(1);
    expect(form.text()).toContain(t('auth.haveAccount') + ' ' + t('nav.login'));
    expect(page.get('a[href="/login?redirect=/cabinet"]').text()).toBe(t('nav.login'));
    expect(page.get('a[href="/resend-verification"]').text()).toBe(t('auth.resendTitle'));
    await page.get('#register-email').setValue('invalid');
    await form.trigger('submit');
    expect(fetch).not.toHaveBeenCalled();
    await page.get('#register-email').setValue(email);
    let finish!: (response: Response) => void;
    fetch.mockReturnValueOnce(new Promise((resolve) => (finish = resolve)));
    await form.trigger('submit');
    await form.trigger('submit');
    expect(fetch).toHaveBeenCalledTimes(1);
    const [url, options] = fetch.mock.calls[0]!;
    expect(url).toBe(location.origin + '/api/control/auth/register');
    expect(JSON.parse(String(options?.body))).toEqual({ email, locale: i18n.global.locale.value });
    expect(new Headers(options?.headers).has('Authorization')).toBe(false);
    finish(Response.json({ status: 'verification_required', user_id: 'opaque' }, { status: 202 }));
    await flushPromises();
    expect(page.get('p[role="status"]').text()).toBe(t('auth.registerSuccess'));
    expect(page.get('a[href="/login?redirect=/cabinet"]').text()).toBe(t('nav.login'));
  });

  it.each(['/verify-email', '/reset-password'])(
    'counts Unicode code points for %s',
    async (path) => {
      const { page, fetch, submit } = await open(path + '?token=' + token);
      await submit('🦔'.repeat(11));
      expect(fetch).not.toHaveBeenCalled();
      expect(page.text()).toContain(t('validation.passwordMin'));
      await submit('🦔'.repeat(12));
      expect(fetch).toHaveBeenCalledTimes(1);
    },
  );

  it.each(['/verify-email', '/reset-password'])(
    'keeps an oversized UTF-8 password local on %s',
    async (path) => {
      const { page, fetch, submit } = await open(path + '?token=' + token);
      await submit('я'.repeat(2048) + 'x');
      expect(fetch).not.toHaveBeenCalled();
      expect(page.text()).toContain(t('validation.passwordMax'));
      await submit('я'.repeat(2048));
      expect(fetch).toHaveBeenCalledTimes(1);
    },
  );

  it('only submits an explicit matching password once, then removes the verification token', async () => {
    const { page, router, fetch, submit } = await open('/verify-email?token=' + token);
    expect(page.get('h1').text()).toBe(t('auth.verifyTitle'));
    await submit('short');
    expect(page.text()).toContain(t('validation.passwordMin'));
    await submit(password, password + 'typo');
    expect(page.text()).toContain(t('validation.passwordMismatch'));
    expect(fetch).not.toHaveBeenCalled();

    let finish!: (response: Response) => void;
    fetch.mockReturnValueOnce(new Promise((resolve) => (finish = resolve)));
    await submit(password);
    await page.get('form').trigger('submit');
    expect(fetch).toHaveBeenCalledTimes(1);
    const [url, options] = fetch.mock.calls[0]!;
    expect(url).toBe(location.origin + '/api/control/auth/verify');
    expect(options).toMatchObject({ method: 'POST', cache: 'no-store' });
    expect(JSON.parse(String(options?.body))).toEqual({ token, password });
    expect(new Headers(options?.headers).has('Authorization')).toBe(false);
    finish(Response.json({ status: 'verified' }));
    await flushPromises();
    expect(page.get('h1').text()).toBe(t('auth.verifySuccess'));
    expect(page.find('form').exists()).toBe(false);
    expect(router.currentRoute.value.fullPath).toBe('/verify-email');
    for (const storage of [localStorage, sessionStorage]) {
      for (const key of Object.keys(storage)) {
        expect(key + storage.getItem(key)).not.toContain(password);
        expect(key + storage.getItem(key)).not.toContain(token);
      }
    }
  });

  it.each(['verification_invalid', 'verification_used', 'verification_expired'])(
    'lets the owner request another link after %s',
    async (code) => {
      const { page, fetch, submit } = await open('/verify-email?token=' + token);
      expect(fetch).not.toHaveBeenCalled();
      fetch.mockResolvedValueOnce(failed(code));
      await submit(password);
      await flushPromises();
      expect(page.get('h1').text()).toBe(t('auth.verifyFailed'));
      expect(page.text()).toContain(t('auth.verifyLinkInvalid'));
      expect(page.text()).not.toContain('Not a display message');
      expect(page.get('a[href="/resend-verification"]').text()).toBe(t('auth.resendLink'));
      expect(page.find('form').exists()).toBe(false);
    },
  );

  it('allows correction after server validation without assuming success', async () => {
    const { page, fetch, submit } = await open('/verify-email?token=' + token);
    fetch.mockResolvedValueOnce(failed('validation_failed', 422));
    await submit(password);
    await flushPromises();
    expect(page.text()).toContain(t('errors.validation_failed'));
    fetch.mockResolvedValueOnce(Response.json({ status: 'verified' }));
    await submit(password + '2');
    await flushPromises();
    expect(page.get('h1').text()).toBe(t('auth.verifySuccess'));
  });

  it.each(['/verify-email', '/verify-email?token=a&token=b', '/reset-password'])(
    'does not submit %s without one unambiguous token',
    async (path) => {
      const { page, fetch } = await open(path);
      expect(page.find('form').exists()).toBe(false);
      expect(page.text()).toContain(
        t(path.startsWith('/verify') ? 'auth.verifyTokenMissing' : 'auth.resetTokenMissing'),
      );
      expect(fetch).not.toHaveBeenCalled();
    },
  );

  it.each(['/verify-email', '/reset-password'])(
    'clears both fields and ignores a late completion after a new %s link',
    async (path) => {
      const { page, router, fetch, submit } = await open(path + '?token=' + token);
      let finish!: (response: Response) => void;
      fetch.mockReturnValueOnce(new Promise((resolve) => (finish = resolve)));
      await submit(password);
      await router.push(path + '?token=replacement');
      expect(fetch.mock.calls[0]![1]?.signal?.aborted).toBe(true);
      finish(Response.json({ status: path === '/verify-email' ? 'verified' : 'password_changed' }));
      await flushPromises();
      expect(router.currentRoute.value.fullPath).toBe(path + '?token=replacement');
      const inputs = page.findAll<HTMLInputElement>('input[autocomplete="new-password"]');
      expect(inputs.map((input) => input.element.value)).toEqual(['', '']);
      expect(fetch).toHaveBeenCalledTimes(1);
    },
  );

  it('retains the reset endpoint, validation and login redirect', async () => {
    const { page, router, fetch, submit } = await open('/reset-password?token=' + token);
    expect(page.get('h1').text()).toBe(t('auth.resetTitle'));
    expect(fetch).not.toHaveBeenCalled();
    await submit(password, password + 'typo');
    expect(fetch).not.toHaveBeenCalled();
    fetch.mockResolvedValueOnce(Response.json({ status: 'password_changed' }));
    await submit(password);
    await vi.waitFor(() => expect(router.currentRoute.value.fullPath).toBe('/login?reset=success'));
    expect(fetch.mock.calls[0]![0]).toBe(
      location.origin + '/api/control/auth/password/reset/confirm',
    );
    expect(JSON.parse(String(fetch.mock.calls[0]![1]?.body))).toEqual({ token, password });
  });
});
