import { describe, expect, it } from 'vitest';
import { defineComponent } from 'vue';
import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import en from '@/shared/i18n/messages/en';
import AppDataTable from './AppDataTable.vue';
import type { AppDataTableColumn } from './AppDataTable.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en } });
const rows = [
  { id: 'a', name: 'Alpha', amount: 1200, status: 'active' },
  { id: 'b', name: 'Beta', amount: 500, status: 'blocked' },
];
const columns: AppDataTableColumn<(typeof rows)[number]>[] = [
  { key: 'name', label: 'Name' },
  { key: 'amount', label: 'Amount', format: 'money', currency: 'USD', align: 'end' },
  { key: 'status', label: 'Status', sortable: true },
];

function mountTable(props: Record<string, unknown> = {}, slots: Record<string, string> = {}) {
  return mount(AppDataTable, {
    props: {
      columns,
      rows,
      rowKey: 'id',
      label: 'People',
      ...props,
    } as never,
    slots,
    global: { plugins: [i18n] },
  });
}

const SlottedTable = defineComponent({
  components: { AppDataTable },
  setup: () => ({ columns, rows }),
  template: `
    <AppDataTable :columns="columns" :rows="rows" row-key="id" label="People">
      <template #cell-status="{ row }"><b>{{ row.status }}</b></template>
    </AppDataTable>
  `,
});

describe('AppDataTable', () => {
  it('renders typed columns, formats money and exposes cell slots', () => {
    const wrapper = mount(SlottedTable, { global: { plugins: [i18n] } });
    expect(wrapper.findAll('thead th').map((th) => th.text())).toEqual([
      'Name',
      'Amount',
      'Status',
    ]);
    expect(wrapper.text()).toContain('Alpha');
    expect(wrapper.text()).toContain('$12.00');
    expect(wrapper.findAll('tbody b').map((node) => node.text())).toEqual(['active', 'blocked']);
  });

  it('emits selected keys and supports select-all', async () => {
    const wrapper = mountTable({ selectable: true });
    const checks = wrapper.findAll('input[type="checkbox"]');
    await checks[1]!.setValue(true);
    expect(wrapper.emitted('update:selected')).toEqual([[['a']]]);
    await checks[0]!.setValue(true);
    expect(wrapper.emitted('update:selected')?.at(-1)).toEqual([['a', 'b']]);
  });

  it('emits sorting changes from sortable headers', async () => {
    const wrapper = mountTable();
    const sortButton = wrapper.findAll('thead button').at(-1)!;
    await sortButton.trigger('click');
    expect(wrapper.emitted('update:sort')).toEqual([[{ key: 'status', direction: 'asc' }]]);
  });

  it('renders error, empty and search-empty states canonically', async () => {
    const empty = mountTable({ rows: [], empty: 'No people' });
    expect(empty.text()).toContain('No people');

    const search = mountTable({ rows: [], searchActive: true, searchEmpty: 'No matches' });
    await search.get('button').trigger('click');
    expect(search.emitted('clear-search')).toHaveLength(1);

    const error = mountTable({ error: 'Failed' });
    await error.get('button').trigger('click');
    expect(error.emitted('retry')).toHaveLength(1);
  });
});
