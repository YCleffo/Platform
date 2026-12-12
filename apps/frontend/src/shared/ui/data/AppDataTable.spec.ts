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

  it('preserves numeric and off-page keys across row and select-all controls', async () => {
    const wrapper = mountTable({
      selectable: true,
      selected: [99],
      rows: [
        { ...rows[0], id: 1 },
        { ...rows[1], id: 2 },
      ],
    });
    await wrapper.get('tbody input[type="checkbox"]').setValue(true);
    expect(wrapper.emitted('update:selected')?.at(-1)).toEqual([[99, 1]]);
    await wrapper.setProps({ selected: [99, 1] });
    await wrapper.get('thead input[type="checkbox"]').setValue(true);
    expect(wrapper.emitted('update:selected')?.at(-1)).toEqual([[99, 1, 2]]);
    await wrapper.setProps({ selected: [99, 1, 2] });
    await wrapper.get('thead input[type="checkbox"]').setValue(false);
    expect(wrapper.emitted('update:selected')?.at(-1)).toEqual([[99]]);
  });

  it('drops rows from an active selection when they become ineligible', async () => {
    const wrapper = mountTable({ selectable: true, animatedSelection: true, selected: ['a', 'b'] });
    await wrapper.setProps({ rowSelectable: (row) => !('id' in row) || row.id !== 'b' });
    expect(wrapper.emitted('update:selected')).toEqual([[['a']]]);
  });

  it('opens the checkbox column, extends the visible range and supports keyboard exit', async () => {
    const wrapper = mountTable({
      rows: [...rows, { id: 'c', name: 'Gamma' }, { id: 'd', name: 'Delta' }],
      animatedSelection: true,
      rowSelectable: (row: { id: string }) => row.id !== 'c',
    });
    expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false);
    expect(wrapper.get('th.app-data-table__select').attributes('aria-hidden')).toBe('true');
    await wrapper.setProps({ selectable: true });
    const check = (id: string) => wrapper.get(`tr[data-row-key="${id}"] input[type="checkbox"]`);
    await check('a').setValue(true);
    await wrapper.setProps({ selected: ['a'] });
    await check('d').trigger('keydown', { key: ' ', code: 'Space', shiftKey: true });
    expect(wrapper.emitted('update:selected')?.at(-1)).toEqual([['a', 'b', 'd']]);
    await wrapper.setProps({ selected: ['a', 'b', 'd'] });
    await wrapper.get('tr[data-row-key="b"] td:nth-child(2)').trigger('click', { ctrlKey: true });
    expect(wrapper.emitted('update:selected')?.at(-1)).toEqual([['a', 'd']]);
    await wrapper.setProps({ selected: ['a', 'd'] });
    await check('a').trigger('keydown', { code: 'KeyA', key: 'a', ctrlKey: true });
    expect(wrapper.emitted('update:selected')?.at(-1)).toEqual([['a', 'd', 'b']]);
    await check('a').trigger('keydown', { key: 'Escape' });
    expect(wrapper.emitted('exit-selection')).toHaveLength(1);
  });

  it('does not carry the range anchor into a new selection session', async () => {
    const wrapper = mountTable({ selectable: true, animatedSelection: true });
    const checkbox = (id: string) => wrapper.get(`tr[data-row-key="${id}"] input[type="checkbox"]`);
    await checkbox('a').setValue(true);
    await wrapper.setProps({ selected: ['a'] });
    await checkbox('a').trigger('keydown', { key: 'Escape' });
    await wrapper.setProps({ selectable: false, selected: [] });
    await wrapper.setProps({ selectable: true });
    await checkbox('b').trigger('keydown', { key: ' ', code: 'Space', shiftKey: true });
    expect(wrapper.emitted('update:selected')?.at(-1)).toEqual([['b']]);
  });

  it('emits sorting changes from sortable headers', async () => {
    const wrapper = mountTable();
    const sortButton = wrapper.findAll('thead button').at(-1)!;
    await sortButton.trigger('click');
    expect(wrapper.emitted('update:sort')).toEqual([[{ key: 'status', direction: 'asc' }]]);
  });

  it('sorts a local collection before taking a page and uses the toolbar pagination', async () => {
    const records = Array.from({ length: 28 }, (_, index) => ({
      id: String(index),
      name: `Person ${index + 1}`,
    }));
    const wrapper = mountTable({
      rows: records,
      columns: [{ key: 'name', label: 'Name', sortable: true }],
      sort: { key: 'name', direction: 'desc' },
      localSort: true,
      localPagination: true,
      routePanel: true,
    });
    const table = wrapper.get('table');
    const navigation = wrapper.get('.app-table-frame');
    expect(wrapper.find('.app-pagination--toolbar').exists()).toBe(true);
    expect(table.findAll('tbody tr')).toHaveLength(25);
    expect(table.get('tbody tr').text()).toBe('Person 28');
    await wrapper.get('button[aria-label="Next"]').trigger('click');
    expect(table.findAll('tbody tr')).toHaveLength(3);
    expect(table.get('tbody[data-page-motion="forward"] tr').text()).toBe('Person 3');
    expect(wrapper.get('.app-table-frame').element).toBe(navigation.element);
    const viewport = wrapper.get<HTMLElement>('[data-app-scroll-panel]').element;
    viewport.scrollTop = 400;
    await wrapper.setProps({ sort: { key: 'name', direction: 'asc' } });
    expect(table.get('tbody tr').text()).toBe('Person 1');
    expect(table.get('tbody').attributes('data-page-motion')).toBeUndefined();
    expect(viewport.scrollTop).toBe(0);
    await wrapper.setProps({ loading: true });
    expect(wrapper.get('nav').attributes('aria-busy')).toBe('true');
    expect(wrapper.get('button[aria-label="Next"]').attributes('disabled')).toBeDefined();
  });

  it('moves and scrolls server pages only when the displayed data changes', async () => {
    const page = (offset: number) => ({ offset, limit: 2, total: 6 });
    const wrapper = mountTable({ pagination: page(0), externalToolbar: true, routePanel: true });
    const viewport = wrapper.get<HTMLElement>('[data-app-scroll-panel]').element;
    expect(viewport.style.maxBlockSize).toBe('');
    viewport.scrollTop = 400;
    await wrapper.setProps({ pagination: page(2) });
    expect(viewport.scrollTop).toBe(400);
    expect(wrapper.find('tbody[data-page-motion]').exists()).toBe(false);
    await wrapper.setProps({ rows: [{ ...rows[0], id: 'c', name: 'Gamma' }] });
    expect(wrapper.get('tbody[data-page-motion="forward"] tr').text()).toContain('Gamma');
    expect(viewport.scrollTop).toBe(0);

    viewport.scrollTop = 400;
    await wrapper.setProps({
      animatePageChanges: false,
      pagination: page(0),
      rows: rows.slice(),
    });
    expect(viewport.scrollTop).toBe(0);
    expect(wrapper.find('tbody[data-page-motion]').exists()).toBe(false);
  });

  it('reuses the same table frame for a structured matrix', () => {
    const wrapper = mountTable(
      { columns: [], rows: [], stickyFirstColumn: true },
      {
        structure:
          '<thead><tr><th scope="col">Column</th></tr></thead><tbody><tr><td>Cell</td></tr></tbody>',
      },
    );
    const table = wrapper.get('.app-table-frame table');
    expect(table.classes()).toContain('app-table--sticky-column');
    expect(table.get('thead').text()).toBe('Column');
    expect(table.get('tbody').text()).toBe('Cell');
  });

  it('scrolls a contained table without replacing its header or sort controls', async () => {
    const wrapper = mountTable();
    const header = wrapper.get('thead').element;
    expect(wrapper.find('[data-app-scroll-panel]').exists()).toBe(false);
    await wrapper.setProps({ scrollRows: true, routePanel: true });
    expect(wrapper.get('[data-app-scroll-panel]').get('table').classes()).toContain(
      'app-table--sticky',
    );
    expect(wrapper.get('thead').element).toBe(header);
    await wrapper.get('thead button').trigger('click');
    expect(wrapper.emitted('update:sort')).toEqual([[{ key: 'status', direction: 'asc' }]]);
  });

  it('reflows one set of rows, preserves row hooks, and only selects eligible records', async () => {
    const contextMenu = vi.fn();
    const wrapper = mountTable(
      {
        mobileLayout: 'list',
        columns: [
          { ...columns[0], mobile: 'primary' },
          { ...columns[1], mobile: 'hidden' },
          columns[2],
        ],
        selectable: true,
        rowSelectable: (row: (typeof rows)[number]) => row.id === 'b',
        rowAttrs: (row: (typeof rows)[number]) => ({
          'data-name': row.name,
          onContextmenu: contextMenu,
        }),
      },
      { actions: '<button type="button">Open</button>' },
    );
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
    expect(mountTable({ mobileLayout: 'list' }, slots).classes()).not.toContain(
      'app-data-table--mobile-identity',
    );
    const singleIdentity = mountTable(
      {
        mobileLayout: 'list',
        columns: [columns[0], { ...columns[1], mobile: 'hidden' }],
      },
      slots,
    );
    expect(singleIdentity.classes()).toContain('app-data-table--mobile-identity');
  });

  it('renders one mobile accordion with exclusive rows, labeled details and working slots', async () => {
    const media = vi.spyOn(window, 'matchMedia').mockReturnValue({
      matches: true,
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    } as unknown as MediaQueryList);
    const wrapper = mountTable(
      {
        mobileLayout: 'accordion',
        selectable: true,
        columns: [columns[0], { ...columns[1], mobile: 'hidden' }, columns[2]],
      },
      {
        'cell-name': '<a href="/profile">Profile</a>',
        actions: '<button type="button">Open</button>',
      },
    );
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
      expect(
        wrapper.get('[data-row-key="b"] button[aria-expanded]').attributes('aria-expanded'),
      ).toBe('false');
    } finally {
      wrapper.unmount();
      media.mockRestore();
    }
  });

  it('keeps the mobile sort and more controls while collapsing filters, creation and paging', async () => {
    const media = vi.spyOn(window, 'matchMedia').mockReturnValue({
      matches: true,
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    } as unknown as MediaQueryList);
    const wrapper = mountTable(
      {
        mobileLayout: 'accordion',
        pagination: { offset: 0, limit: 25, total: 45, selectPageSize: true },
        sortOptions: [
          { value: null, label: 'Original order' },
          { value: { key: 'status', direction: 'asc' }, label: 'By status' },
        ],
      },
      {
        filters: '<button data-test="aux-filter">Filter</button>',
        'toolbar-actions': '<button data-test="new-row">Create</button>',
      },
    );
    try {
      const more = wrapper.get('button[aria-label="More table controls"]');
      expect(wrapper.get('button[aria-label="Sort"]').attributes('aria-haspopup')).toBe('dialog');
      const filters = wrapper.get('.app-table-toolbar__options').element as HTMLElement;
      expect(filters.style.display).toBe('none');
      expect(wrapper.find('[data-test="new-row"]').exists()).toBe(false);
      expect(wrapper.find('button[aria-label="Next"]').exists()).toBe(false);
      await more.trigger('click');
      expect(filters.style.display).not.toBe('none');
      expect(wrapper.get('[data-test="new-row"]').isVisible()).toBe(true);
      expect(wrapper.get('button[aria-label="Next"]').isVisible()).toBe(true);
    } finally {
      wrapper.unmount();
      media.mockRestore();
    }
  });

  it('exposes a mobile toolbar action when its permission arrives after mount', async () => {
    const media = vi.spyOn(window, 'matchMedia').mockReturnValue({
      matches: true,
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    } as unknown as MediaQueryList);
    const wrapper = mount(
      defineComponent({
        components: { AppDataTable },
        props: { canCreate: Boolean },
        setup: () => ({ columns, rows }),
        template: `
        <AppDataTable :columns="columns" :rows="rows" label="People" local-search>
          <template v-if="canCreate" #toolbar-actions>
            <button type="button">Create</button>
          </template>
        </AppDataTable>
      `,
      }),
      { global: { plugins: [i18n] } },
    );
    try {
      const more = 'button[aria-label="More table controls"]';
      expect(wrapper.find(more).exists()).toBe(false);
      await wrapper.setProps({ canCreate: true });
      await wrapper.get(more).trigger('click');
      expect(wrapper.get('.app-table-toolbar__actions button').text()).toBe('Create');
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
