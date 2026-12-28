import { mount } from '@vue/test-utils';
import { expect, it } from 'vitest';
import { formatDateTime } from '@/shared/formatting/date';
import { i18n } from '@/shared/i18n';
import RecordView from './RecordView.vue';
import { auditActionTitle } from '@/shared/ui/data/AppAuditAction.vue';

it.each(['ru', 'en'] as const)(
  'shows the saved permission delta and role code in the audit record (%s)',
  (locale) => {
    const previous = i18n.global.locale.value;
    i18n.global.locale.value = locale;
    const data = {
      action: 'core.rbac.permissions_updated',
      metadata: {
        roleCode: 'custom.editor',
        permissionCount: 1,
        grantedCount: 0,
        revokedCount: 1,
        revokedPermission: 'core.accounts.read',
      },
    };
    const wrapper = mount(RecordView, { props: { data }, global: { plugins: [i18n] } });
    try {
      expect(auditActionTitle(data.action)).toContain(
        i18n.global.t('audit.actions.core.rbac.permissions_updated'),
      );
      expect(wrapper.text()).toContain('custom.editor');
      expect(wrapper.text()).toContain('core.accounts.read');
      for (const key of Object.keys(data.metadata))
        expect(wrapper.text()).toContain(i18n.global.t('workbench.fields.' + key));
    } finally {
      wrapper.unmount();
      i18n.global.locale.value = previous;
    }
  },
);

it.each(['ru', 'en'] as const)(
  'presents all record dates in the same locale and time zone (%s)',
  (locale) => {
    const previous = i18n.global.locale.value;
    i18n.global.locale.value = locale;
    const stamp = '2026-12-28 18:05:43.067516+00';
    const data = { createdAt: stamp, updatedAt: stamp, archived_at: stamp, changed: true };
    const wrapper = mount(RecordView, { props: { data }, global: { plugins: [i18n] } });
    try {
      const text = wrapper.text();
      for (const field of ['createdAt', 'updatedAt', 'archivedAt'])
        expect(text).toContain(i18n.global.t('workbench.fields.' + field));
      expect(text.split(formatDateTime(stamp, locale))).toHaveLength(4);
      expect(text).not.toContain(stamp);
      expect(text).toContain(i18n.global.t('workbench.fields.changed'));
    } finally {
      wrapper.unmount();
      i18n.global.locale.value = previous;
    }
  },
);
