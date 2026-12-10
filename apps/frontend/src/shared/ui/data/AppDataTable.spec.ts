import { describe, expect, it, vi } from 'vitest';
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

  it('reflows one set of rows, preserves row hooks, and only selects eligible records', async () => {
    const contextMenu = vi.fn();
    const wrapper = mountTable({
      mobileLayout: 'list',
      columns: [
        { ...columns[0], mobile: 'primary' },
        { ...columns[1], mobile: 'hidden' },
        columns[2],
      ],
      selectable: true,
      rowSelectable: (row: (typeof rows)[number]) => row.id === 'b',
      rowAttrs: (row: (typeof rows)[number]) => ({ 'data-name': row.name, onContextmenu: contextMenu }),
    }, { actions: '<button type="button">Open</button>' });
    expect(wrapper.classes()).toContain('app-data-table--mobile-list');
    expect(wrapper.findAll('tbody tr')).toHaveLength(2);
    expect(wrapper.findAll('tbody button')).toHaveLength(2);
    const first = wrapper.get('tbody tr[data-row-key="a"]');
    expect(first.attributes('data-name')).toBe('Alpha');
    expect(first.get('.app-data-table__cell--mobile-primary').text()).toBe('Alpha');
    expect(first.get('.app-data-table__cell--mobile-hidden').text()).toBe('$12.00');
    expect(first.get('.app-data-table__mobile-label').text()).toBe('Status');
    expect(first.find('input[type="checkbox"]').exists()).toBe(false);
    await first.trigger('contextmenu');
    expect(contextMenu).toHaveBeenCalledOnce();
    await wrapper.get('thead input[type="checkbox"]').setValue(true);
    expect(wrapper.emitted('update:selected')).toEqual([[['b']]]);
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

  it('uses the compact identity layout only when one column stays visible next to the actions', () => {
    const slots = { actions: '<button type="button">Open</button>' };
    expect(mountTable({ mobileLayout: 'list' }, slots).classes()).not.toContain('app-data-table--mobile-identity');
    const singleIdentity = mountTable({
      mobileLayout: 'list',
      columns: [columns[0], { ...columns[1], mobile: 'hidden' }],
    }, slots);
    expect(singleIdentity.classes()).toContain('app-data-table--mobile-identity');
  });

  it('renders one mobile accordion with exclusive rows, labeled details and working slots', async () => {
    const media = vi.spyOn(window, 'matchMedia').mockReturnValue({
      matches: true,
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    } as unknown as MediaQueryList);
    const wrapper = mountTable({
      mobileLayout: 'accordion',
      framed: true,
      selectable: true,
      columns: [columns[0], { ...columns[1], mobile: 'hidden' }, columns[2]],
    }, { 'cell-name': '<a href="/profile">Profile</a>', actions: '<button type="button">Open</button>' });
    try {
      expect(wrapper.find('table').exists()).toBe(false);
      const list = wrapper.get('.app-table-frame[role="list"]');
      const first = list.get('[data-row-key="a"]');
      const second = list.get('[data-row-key="b"]');
      expect(first.get('button[aria-expanded]').text()).toBe('Alpha');
      expect(first.get('button[aria-expanded]').find('a').exists()).toBe(false);
      await first.get('button[aria-expanded]').trigger('click');
      expect(first.get('[role="region"]').attributes('aria-hidden')).toBe('false');
      expect(first.findAll('dt').map((field) => field.text())).toEqual(['Name', 'Status']);
      expect(first.get('dd a').text()).toBe('Profile');
      await first.get('input[type="checkbox"]').setValue(true);
      expect(wrapper.emitted('update:selected')).toEqual([[['a']]]);
      await second.get('button[aria-expanded]').trigger('click');
      expect(first.get('button[aria-expanded]').attributes('aria-expanded')).toBe('false');
      expect(second.get('button[aria-expanded]').attributes('aria-expanded')).toBe('true');
      await wrapper.setProps({ rows: rows.slice(0, 1) });
      await wrapper.setProps({ rows });
      expect(wrapper.get('[data-row-key="b"] button[aria-expanded]').attributes('aria-expanded')).toBe('false');
    } finally {
      wrapper.unmount();
      media.mockRestore();
    }
  });

  it('omits only a redundant mobile label without removing the heading or action', () => {
    const wrapper = mountTable(
      { mobileLayout: 'list', columns: [columns[0], { ...columns[2], showMobileLabel: false }] },
      { 'cell-status': '<button type="button" aria-label="Alpha status">Ready</button>' },
    );
    expect(wrapper.get('thead').text()).toContain('Status');
    expect(wrapper.find('tbody .app-data-table__mobile-label').exists()).toBe(false);
    expect(wrapper.get('tbody button[aria-label="Alpha status"]').text()).toBe('Ready');
  });
});
