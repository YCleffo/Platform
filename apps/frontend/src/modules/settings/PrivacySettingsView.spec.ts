import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { commercialPrivacy } from '@/core/api';
import { beginSession, endSession } from '@/core/auth/session';
import { i18n } from '@/shared/i18n';
import type { PersonalDataExport } from '@/shared/types';
import PrivacySettingsView from './PrivacySettingsView.vue';

vi.mock('@/core/api', () => ({ commercialPrivacy: { exportMyData: vi.fn() } }));

const report = {
  schema_version: 1,
  subject_id: 'example-account',
  data: { records: [{ title: 'Report fixture' }] },
};
const global = { plugins: [i18n] };

afterEach(() => {
  endSession();
  vi.restoreAllMocks();
  vi.useRealTimers();
});

describe('PrivacySettingsView', () => {
  it('clears the downloaded result and releases the browser URL on a session change', async () => {
    vi.useFakeTimers();
    vi.mocked(commercialPrivacy.exportMyData).mockResolvedValue(report);
    const url = 'blob:https://platform.example/report';
    vi.spyOn(URL, 'createObjectURL').mockReturnValue(url);
    const revoke = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {});
    const handoff = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (
      this: HTMLAnchorElement,
    ) {
      expect(this.download).toMatch(/^platform-personal-data-\d{4}-\d{2}-\d{2}\.json$/);
    });
    const wrapper = mount(PrivacySettingsView, { global });

    try {
      await wrapper.get('button').trigger('click');
      await flushPromises();
      expect(handoff).toHaveBeenCalledOnce();
      expect(revoke).not.toHaveBeenCalled();
      expect(wrapper.text()).toContain('records');
      beginSession('other-account');
      await flushPromises();
      expect(wrapper.text()).not.toContain('records');
      expect(revoke).toHaveBeenCalledExactlyOnceWith(url);
    } finally {
      wrapper.unmount();
    }
  });

  it('ignores a delayed export after leaving the settings view', async () => {
    let resolveReport!: (value: PersonalDataExport) => void;
    vi.mocked(commercialPrivacy.exportMyData).mockReturnValue(
      new Promise((resolve) => {
        resolveReport = resolve;
      }),
    );
    const createUrl = vi.spyOn(URL, 'createObjectURL');
    const wrapper = mount(PrivacySettingsView, { global });
    await wrapper.get('button').trigger('click');
    wrapper.unmount();
    resolveReport(report);
    await flushPromises();
    expect(createUrl).not.toHaveBeenCalled();
  });
});
