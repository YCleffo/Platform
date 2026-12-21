import { mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import { describe, expect, it } from 'vitest';
import { createI18n } from 'vue-i18n';
import en from '@/shared/i18n/messages/en';
import ru from '@/shared/i18n/messages/ru';
import ConfigValueView from './configuration/ConfigValueView.vue';
import RecordView from './workbench/RecordView.vue';
import RecordDetailsDialog from './workbench/RecordDetailsDialog.vue';
import AppRecordDetailsDialog from '@/shared/ui/overlays/AppRecordDetailsDialog.vue';

function createLocale() {
  return createI18n({ legacy: false, locale: 'en', fallbackLocale: 'en', messages: { en, ru } });
}

describe('structured data in configuration and operation details', () => {
  it('uses the same record dialog for a record with an operation notice', async () => {
    const i18n = createLocale();
    const wrapper = mount(RecordDetailsDialog, {
      props: { modelValue: true, title: 'Details', data: { given_name: 'Jane' } },
      slots: { notice: '<p role="status">Completed</p>' },
      global: { plugins: [i18n], stubs: { Teleport: true } },
    });
    try {
      expect(wrapper.get('[role=dialog] h2').text()).toBe('Details');
      expect(wrapper.get('[role=status]').text()).toBe('Completed');
      expect(wrapper.get('dd').text()).toBe('Jane');
      await wrapper.get('button[aria-label="Close"]').trigger('click');
      expect(wrapper.emitted('update:modelValue')).toEqual([[false]]);
    } finally {
      wrapper.unmount();
    }
  });

  it('displays commercial audit metadata without changing its raw field names', () => {
    const wrapper = mount(AppRecordDetailsDialog, {
      props: { modelValue: true, title: 'Metadata', data: { given_name: 'Jane' } },
      global: { plugins: [createLocale()], stubs: { Teleport: true } },
    });
    try {
      expect(wrapper.get('[role=dialog] h2').text()).toBe('Metadata');
      expect(wrapper.get('dt').text()).toBe('given_name');
      expect(wrapper.get('dd').text()).toBe('Jane');
    } finally {
      wrapper.unmount();
    }
  });
  it('shows configuration keys and literal values with localized empty-value labels', () => {
    const i18n = createLocale();
    const wrapper = mount(ConfigValueView, {
      props: {
        value: {
          current_status: 'active',
          parameters: [false, null, {}, [], '', { raw_name: 'line 1\nline 2' }],
        },
      },
      global: { plugins: [i18n] },
    });
    expect(wrapper.findAll('dt').map((node) => node.text())).toEqual([
      'current_status',
      'parameters',
      'raw_name',
    ]);
    expect(wrapper.get('dd').text()).toBe('active');
    expect(
      wrapper
        .findAll('li')
        .slice(0, 5)
        .map((node) => node.text()),
    ).toEqual([
      i18n.global.t('configuration.no'),
      i18n.global.t('configuration.type_null'),
      i18n.global.t('configuration.emptyObject'),
      i18n.global.t('configuration.emptyArray'),
      i18n.global.t('configuration.emptyText'),
    ]);
    expect(wrapper.get('li:last-child dd').element.textContent).toBe('line 1\nline 2');
    wrapper.unmount();
  });

  it('localizes Workbench field names, states and field booleans while preserving arrays and raw timestamps', async () => {
    const i18n = createLocale();
    const timestamp = '2026-12-12T13:44:08Z';
    const wrapper = mount(RecordView, {
      props: {
        data: {
          given_name: 'Jane',
          status: 'completed',
          enabled: true,
          timestamp,
          results: [true, null, []],
        },
      },
      global: { plugins: [i18n] },
    });
    const terms = () => wrapper.findAll('dt').map((node) => node.text());
    const fields = () => wrapper.findAll('dd').map((node) => node.text());
    expect(terms()[0]).toBe(i18n.global.t('workbench.fields.givenName'));
    expect(fields().slice(0, 4)).toEqual([
      'Jane',
      i18n.global.t('operator.states.completed'),
      i18n.global.t('configuration.yes'),
      timestamp,
    ]);
    expect(wrapper.findAll('li').map((node) => node.text())).toEqual([
      'true',
      '—',
      i18n.global.t('workbench.noRecords'),
    ]);
    const englishLabel = terms()[0];
    i18n.global.locale.value = 'ru';
    await nextTick();
    expect(terms()[0]).toBe(i18n.global.t('workbench.fields.givenName'));
    expect(terms()[0]).not.toBe(englishLabel);
    expect(fields()[2]).toBe(i18n.global.t('configuration.yes'));
    wrapper.unmount();
  });

  it('translates account, person and audit codes without replacing free text', async () => {
    const i18n = createLocale();
    const wrapper = mount(RecordView, {
      props: {
        data: { account_type: 'human', status: 'active', actorType: 'account', label: 'active' },
      },
      global: { plugins: [i18n] },
    });
    for (const locale of ['en', 'ru'] as const) {
      i18n.global.locale.value = locale;
      await nextTick();
      expect(wrapper.findAll('dd').map((node) => node.text())).toEqual([
        i18n.global.t('workbench.options.human'),
        i18n.global.t('workbench.options.active'),
        i18n.global.t('workbench.actors.account'),
        'active',
      ]);
    }
    wrapper.unmount();
  });

  it('keeps extension identifiers but never shows unstructured diagnostics as error codes', async () => {
    const i18n = createLocale();
    const wrapper = mount(RecordView, {
      props: {
        data: {
          status: 'plugin_pending',
          error_code: 'private diagnostic details',
          statement: 'active',
        },
      },
      global: { plugins: [i18n] },
    });
    for (const locale of ['ru', 'en'] as const) {
      i18n.global.locale.value = locale;
      await nextTick();
      expect(wrapper.findAll('dd').map((node) => node.text())).toEqual([
        `${i18n.global.t('common.otherStatus')} (plugin_pending)`,
        i18n.global.t('common.otherReason'),
        'active',
      ]);
    }
    wrapper.unmount();
  });

  it('keeps Workbench records raw at the existing depth limit and leaves configuration records expanded', () => {
    const i18n = createLocale();
    const value = { result: [{ field_under_limit: { raw_nested_key: 'shown' } }] };
    const globals = { plugins: [i18n] };
    const workbench = mount(RecordView, { props: { data: value, depth: 7 }, global: globals });
    const configuration = mount(ConfigValueView, { props: { value }, global: globals });
    expect(workbench.findAll('dt')).toHaveLength(1);
    expect(workbench.get('li').text()).toContain('"raw_nested_key": "shown"');
    expect(configuration.findAll('dt').map((node) => node.text())).toEqual([
      'result',
      'field_under_limit',
      'raw_nested_key',
    ]);
    workbench.unmount();
    configuration.unmount();
  });
});
