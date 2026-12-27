import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import { coreAdminSession } from '@/core/admin/session';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import type { PrivacyRepresentation } from '@/shared/api/core/privacy';
import type { CoreConsent, CoreConsentDefinition, CoreConsents } from '@/shared/api/core/account';
import { i18n } from '@/shared/i18n';
import CoreConsentsView from './CoreConsentsView.vue';

const definition: CoreConsentDefinition = {
  code: 'test.processing',
  purpose_code: 'test.processing',
  current_document_version: 'v2',
  current_document_sha256: 'a'.repeat(64),
  withdrawable: true,
  representative_allowed: false,
  document: { title: 'Published document', text: 'Version 2\n<em>Plain text</em>' },
};

const record: CoreConsent = {
  id: '01900000-0000-7000-8000-000000000001',
  consent_code: definition.code,
  purpose_code: definition.purpose_code,
  document_version: definition.current_document_version,
  document_sha256: definition.current_document_sha256,
  locale: 'en-US',
  source: 'self_api',
  granted_at: '2026-11-03T00:00:00Z',
  withdrawn_at: null,
  current: true,
};

let wrapper: VueWrapper;
async function setup(
  data: CoreConsents,
  authorities: PrivacyRepresentation[] = [],
  notices: unknown[] = [],
) {
  vi.spyOn(coreAdminHttp, 'get').mockImplementation(async (path) =>
    path === '/auth/me/privacy/collection-notices'
      ? { items: notices }
      : path === '/auth/me/privacy/representations?purpose=child-consent'
        ? { items: authorities }
        : data,
  );
  vi.spyOn(coreAdminHttp, 'post').mockResolvedValue(record);
  vi.spyOn(coreAdminHttp, 'delete').mockResolvedValue(undefined);
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/admin/profile/consents', component: CoreConsentsView }],
  });
  await router.push('/admin/profile/consents');
  wrapper = mount(CoreConsentsView, {
    attachTo: document.body,
    global: { plugins: [router, i18n] },
  });
  await flushPromises();
}

function dialogButton(text: string) {
  return Array.from(document.querySelectorAll<HTMLButtonElement>('[role="dialog"] button')).find(
    (button) => button.textContent?.trim() === text,
  );
}

beforeEach(() => {
  coreAdminSession.clear();
  i18n.global.locale.value = 'en';
});
afterEach(() => {
  wrapper?.unmount();
  vi.restoreAllMocks();
});

describe('personal consents', () => {
  const authority = {
    id: '01900000-0000-7000-8000-000000000041',
    subjectPersonId: '01900000-0000-7000-8000-000000000042',
    subjectName: 'Child Fixture',
    validUntil: null,
    scopes: ['privacy.consent.grant'],
  };
  const delegated = { ...definition, representative_allowed: true };
  const path =
    '/auth/me/privacy/representations/' +
    authority.id +
    '/consents/test.processing?purpose=child-consent';

  async function selectChild() {
    await wrapper.get('#core-consent-subject').trigger('click');
    await flushPromises();
    const child = Array.from(document.querySelectorAll<HTMLElement>('[role="menuitemradio"]')).find(
      (item) => item.textContent?.includes(authority.subjectName),
    );
    expect(child).toBeTruthy();
    child!.click();
    await flushPromises();
  }

  it('reviews a child document for a verified authority independently of own consent', async () => {
    await setup(
      {
        definitions: [
          delegated,
          { ...definition, code: 'only.self', document: { title: 'Self only', text: 'Private' } },
        ],
        consents: [record],
      },
      [authority],
    );
    await selectChild();
    expect(wrapper.text()).not.toContain('Self only');
    expect(wrapper.text()).not.toContain('Withdraw consent');
    await wrapper.get('.app-card button').trigger('click');
    await flushPromises();
    expect(document.querySelector('[role="dialog"]')?.textContent).toContain(authority.subjectName);
    expect(dialogButton('Give consent')?.disabled).toBe(true);
    expect(coreAdminHttp.post).not.toHaveBeenCalled();
    document.querySelector<HTMLInputElement>('#core-consent-accepted')!.click();
    await flushPromises();
    dialogButton('Give consent')!.click();
    await flushPromises();
    expect(coreAdminHttp.post).toHaveBeenCalledExactlyOnceWith(path, {
      document_version: 'v2',
      document_sha256: definition.current_document_sha256,
    });
  });

  it('limits a withdrawal-only authority to a confirmed withdrawal for the named child', async () => {
    await setup({ definitions: [delegated], consents: [] }, [
      { ...authority, scopes: ['privacy.consent.withdraw'] },
    ]);
    await selectChild();
    await wrapper
      .findAll('.app-card button')
      .find((button) => button.text() === 'Withdraw consent')!
      .trigger('click');
    await flushPromises();
    expect(document.querySelector('[role="dialog"]')?.textContent).toContain(authority.subjectName);
    expect(coreAdminHttp.delete).not.toHaveBeenCalled();
    dialogButton('Withdraw consent')!.click();
    await flushPromises();
    expect(coreAdminHttp.delete).toHaveBeenCalledExactlyOnceWith(path);
    expect(coreAdminHttp.post).not.toHaveBeenCalled();
  });

  it('clears the selected authority and open review immediately on session change', async () => {
    await setup({ definitions: [delegated], consents: [] }, [authority]);
    await selectChild();
    await wrapper.get('.app-card button').trigger('click');
    await flushPromises();
    expect(dialogButton('Give consent')).toBeDefined();
    coreAdminSession.clear();
    await flushPromises();
    expect(document.body.textContent).not.toContain(authority.subjectName);
    expect(dialogButton('Give consent')).toBeUndefined();
    expect(coreAdminHttp.post).not.toHaveBeenCalled();
  });

  it('uses the shared empty state only when the registry and history are empty', async () => {
    await setup({ definitions: [], consents: [] });
    expect(wrapper.get('.app-empty').text()).toBe(i18n.global.t('coreProfile.noPublishedConsents'));
    expect(wrapper.findAll('.app-card, button')).toHaveLength(0);
    expect(coreAdminHttp.post).not.toHaveBeenCalled();
  });

  it('keeps decisions for retired definitions visible without granting or withdrawing them', async () => {
    await setup({
      definitions: [],
      consents: [
        { ...record, current: false },
        {
          ...record,
          id: '01900000-0000-7000-8000-000000000002',
          consent_code: 'test.retired',
          current: false,
          withdrawn_at: '2026-11-04T00:00:00Z',
        },
      ],
    });
    expect(wrapper.find('.app-empty').exists()).toBe(false);
    expect(wrapper.findAll('li')).toHaveLength(2);
    expect(wrapper.text()).toContain('test.retired');
    expect(wrapper.text()).toContain(definition.code);
    expect(wrapper.text()).toContain('Withdrawn');
    expect(wrapper.findAll('button')).toHaveLength(0);
  });

  it('allows a permitted withdrawal even when the document is unavailable', async () => {
    await setup({ definitions: [{ ...definition, document: null }], consents: [record] });
    expect(wrapper.text()).toContain(i18n.global.t('coreProfile.documentNotPublished'));
    expect(wrapper.findAll('button').map((button) => button.text())).toEqual(['Withdraw consent']);
    await wrapper.get('button').trigger('click');
    await flushPromises();
    dialogButton('Withdraw consent')!.click();
    await flushPromises();
    expect(coreAdminHttp.delete).toHaveBeenCalledWith('/auth/me/consents/test.processing');
    expect(coreAdminHttp.post).not.toHaveBeenCalled();
  });

  it('does not replace a missing document or allow withdrawal under a changed purpose', async () => {
    await setup({
      definitions: [{ ...definition, document: null }],
      consents: [
        { ...record, current: false, purpose_code: 'old.purpose', document_version: 'v1' },
      ],
    });
    expect(wrapper.findAll('button')).toHaveLength(0);
    expect(wrapper.text()).toContain('v1');
    expect(wrapper.text()).toContain('v2');
    expect(coreAdminHttp.delete).not.toHaveBeenCalled();
    expect(coreAdminHttp.post).not.toHaveBeenCalled();
  });

  it('shows only the published text and submits its reviewed version and hash after confirmation', async () => {
    await setup({ definitions: [definition], consents: [] });
    await wrapper.get('button').trigger('click');
    await flushPromises();
    expect(document.querySelector('.core-consents__document')?.textContent).toBe(
      definition.document?.text,
    );
    expect(document.querySelector('.core-consents__document em')).toBeNull();
    expect(dialogButton('Give consent')?.disabled).toBe(true);
    expect(coreAdminHttp.post).not.toHaveBeenCalled();
    document.querySelector<HTMLInputElement>('#core-consent-accepted')!.click();
    await flushPromises();
    dialogButton('Give consent')!.click();
    await flushPromises();
    expect(coreAdminHttp.post).toHaveBeenCalledWith('/v2/auth/me/consents/test.processing', {
      document_version: 'v2',
      document_sha256: definition.current_document_sha256,
    });
  });
});

it('shows the exact collection notice and acknowledges only its displayed version', async () => {
  const notice = {
    id: record.id,
    source: 'teacher',
    purpose: 'identity',
    basis: 'test',
    collectedAt: record.granted_at,
    version: 'v2',
    sha256: 'f'.repeat(64),
    text: 'Collection <em>notice</em>\n\n1. Second paragraph',
  };
  const pending = [notice];
  await setup({ definitions: [], consents: [] }, [], pending);
  vi.mocked(coreAdminHttp.post).mockImplementation(async () => {
    pending.splice(0);
    return { acknowledged: true };
  });
  const document = wrapper.findAll('.app-multiline').find((node) => node.text() === notice.text);
  expect(document, 'line breaks of the approved text stay visible').toBeTruthy();
  expect(wrapper.find('em').exists()).toBe(false);
  const button = wrapper.findAll('button').find((item) => item.text().includes('Acknowledge'));
  expect(button).toBeDefined();
  await button!.trigger('click');
  await flushPromises();
  expect(coreAdminHttp.post).toHaveBeenCalledWith(
    '/auth/me/privacy/collection-notices/' + notice.id + '/acknowledge',
    { version: 'v2', sha256: notice.sha256 },
  );
  expect(wrapper.text()).not.toContain(notice.text);
});
