import { mockContentWidth } from '@/test/contentWidth';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, nextTick } from 'vue';
import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import en from '@/shared/i18n/messages/en';
import AppDataTable from './AppDataTable.vue';
import type { AppDataTableColumn } from './AppDataTable.vue';

afterEach(() => {
  vi.unstubAllGlobals();
});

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

  it('replaces the hidden loading body with accessible rows and their actions', async () => {
    const wrapper = mountTable({
      loading: true,
      rowMenu: () => [{ id: 'open', icon: 'arrow-right', label: 'Open' }],
    });
    const placeholder = wrapper.get('tbody[aria-hidden="true"]').element;

    await wrapper.setProps({ loading: false });

    const content = wrapper.get('tbody[role="rowgroup"]');
    expect(content.element).not.toBe(placeholder);
    expect(content.attributes('aria-hidden')).toBeUndefined();
    expect(content.findAll('[data-context-trigger]')).toHaveLength(rows.length);
    wrapper.unmount();
  });

  it('emits selected keys and supports select-all', async () => {
    const wrapper = mountTable({ selectable: true });
    const checks = wrapper.findAll('input[type="checkbox"]');
    await checks[1]!.setValue(true);
    expect(wrapper.emitted('update:selected')).toEqual([[['a']]]);
    await checks[0]!.setValue(true);
    expect(wrapper.emitted('update:selected')?.at(-1)).toEqual([['a', 'b']]);
  });

  it('groups rows in one table and uses display order for select-all', async () => {
    const wrapper = mountTable({
      selectable: true,
      rows: [...rows, { ...rows[0], id: 'c', name: 'Gamma' }],
      rowGroup: (row: (typeof rows)[number]) => ({ key: row.status, label: row.status }),
    });
    try {
      expect(wrapper.findAll('table')).toHaveLength(1);
      expect(
        wrapper
          .findAll('tbody th[scope="rowgroup"]')
          .map((header) => header.text().replace(/\s/g, '')),
      ).toEqual(['active2', 'blocked1']);
      const keys = () =>
        wrapper.findAll('tbody [data-row-key]').map((row) => row.attributes('data-row-key'));
      expect(keys()).toEqual(['a', 'c', 'b']);
      await wrapper.get('thead input[type="checkbox"]').setValue(true);
      expect(wrapper.emitted('update:selected')).toEqual([[['a', 'c', 'b']]]);
      await wrapper.setProps({ rowGroup: undefined, selected: ['c'] });
      expect(keys()).toEqual(['a', 'b', 'c']);
      expect(wrapper.get<HTMLInputElement>('[data-row-key="c"] input').element.checked).toBe(true);
    } finally {
      wrapper.unmount();
    }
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

  it('enters selection with Ctrl+A and toggles only eligible rows on the displayed page', async () => {
    const wrapper = mountTable({
      animatedSelection: true,
      toolbarSelection: { active: false, count: 0, options: [] },
      selected: ['another-page'],
      rowSelectable: (row: { id: string }) => row.id !== 'b',
      pagination: { offset: 50, limit: 25, total: 52 },
      localSearch: true,
    });
    const shortcut = { code: 'KeyA', key: 'a', ctrlKey: true };
    await wrapper.get('input[type="search"]').trigger('keydown', shortcut);
    expect(wrapper.emitted('update:selection')).toBeUndefined();
    const cell = () => wrapper.get('tr[data-row-key="a"] td:nth-last-child(2)');
    await cell().trigger('keydown', shortcut);
    expect(wrapper.emitted('update:selection')).toEqual([[true]]);
    expect(wrapper.emitted('update:selected')).toEqual([[['a']]]);
    await wrapper.setProps({ selectable: true, selected: ['a'] });
    await cell().trigger('keydown', { ...shortcut, repeat: true });
    expect(wrapper.emitted('update:selected')).toHaveLength(1);
    await cell().trigger('keydown', shortcut);
    expect(wrapper.emitted('update:selected')?.at(-1)).toEqual([[]]);
    await cell().trigger('keydown', { key: 'Escape' });
    expect(wrapper.emitted('exit-selection')).toHaveLength(1);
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

  it.each(['table', 'list', 'accordion'])(
    'keeps %s checkboxes inert until the shared column transition finishes',
    async (mobileLayout) => {
      const media = vi.spyOn(window, 'matchMedia').mockReturnValue({
        matches: mobileLayout !== 'table',
        addEventListener: vi.fn(),
        removeEventListener: vi.fn(),
      } as unknown as MediaQueryList);
      mockContentWidth('.app-data-table', mobileLayout === 'table' ? 990 : 420);
      const wrapper = mountTable({ selectable: true, animatedSelection: true, mobileLayout });
      await nextTick();
      const checks = () => wrapper.findAll('.app-data-table__selection-cell input');
      let cancelFirst!: (reason: Error) => void;
      let finishSecond!: () => void;
      const first = new Promise<void>((_, reject) => {
        cancelFirst = reject;
      });
      const second = new Promise<void>((resolve) => {
        finishSecond = resolve;
      });
      const collapse = (finished: Promise<void>) => [
        { transitionProperty: '--app-table-selection-reveal', finished },
      ];
      Object.defineProperty(wrapper.element, 'getAnimations', {
        value: vi.fn().mockReturnValueOnce(collapse(first)).mockReturnValueOnce(collapse(second)),
      });
      try {
        const count = mobileLayout === 'table' ? 3 : 2;
        expect(checks()).toHaveLength(count);
        await wrapper.setProps({ selectable: false });
        expect(checks()).toHaveLength(count);
        expect(
          checks().every((input) => input.element.closest('[inert][aria-hidden="true"]')),
        ).toBe(true);
        await wrapper.setProps({ selectable: true });
        expect(checks()).toHaveLength(count);
        expect(checks().some((input) => input.element.closest('[inert]'))).toBe(false);
        await wrapper.setProps({ selectable: false });
        cancelFirst(new Error('Transition reversed'));
        await first.catch(() => undefined);
        await nextTick();
        expect(checks()).toHaveLength(count);
        finishSecond();
        await second;
        await nextTick();
        expect(checks()).toHaveLength(0);
      } finally {
        wrapper.unmount();
        media.mockRestore();
      }
    },
  );

  it('unmounts immediately when selection motion is disabled despite other transitions', async () => {
    const wrapper = mountTable({ selectable: true, animatedSelection: true });
    Object.defineProperty(wrapper.element, 'getAnimations', {
      value: () => [{ transitionProperty: 'color', finished: Promise.resolve() }],
    });
    await wrapper.setProps({ selectable: false });
    expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false);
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

  it('does not hijack Shift+Space on checkboxes rendered by a cell slot', async () => {
    const wrapper = mountTable(
      { selectable: true, animatedSelection: true },
      { 'cell-status': '<input type="checkbox" aria-label="Enabled" />' },
    );
    const control = wrapper.get('tbody input[aria-label="Enabled"]');
    await control.trigger('keydown', { key: ' ', code: 'Space', shiftKey: true });
    expect(wrapper.emitted('update:selected')).toBeUndefined();
  });

  it('does not build a row menu for every column', () => {
    const rowMenu = vi.fn(() => [{ id: 'info', label: 'Details' }]);
    const wrapper = mountTable({ rowMenu });
    expect(wrapper.findAll('tbody [data-context-trigger]')).toHaveLength(rows.length);
    expect(rowMenu).toHaveBeenCalledTimes(rows.length);
  });

  it('emits sorting changes from sortable headers', async () => {
    const wrapper = mountTable();
    const sortButton = wrapper.findAll('thead button').at(-1)!;
    await sortButton.trigger('click');
    expect(wrapper.emitted('update:sort')).toEqual([[{ key: 'status', direction: 'asc' }]]);
  });

  it('keeps the same search field and releases the navigation slot on short result sets', async () => {
    const wrapper = mountTable({ localSearch: true, localPagination: true });
    const search = wrapper.get('.app-table-toolbar__search input');
    expect(wrapper.find('.app-toolbar__navigation').exists()).toBe(false);
    await wrapper.setProps({
      rows: Array.from({ length: 26 }, (_, id) => ({ ...rows[0], name: `Person ${id}`, id })),
    });
    expect(wrapper.get('.app-toolbar__navigation').text()).toContain('1 / 2');
    await search.setValue('Person 24');
    expect(wrapper.find('.app-toolbar__navigation').exists()).toBe(false);
    expect(wrapper.get('.app-table-toolbar__search input').element).toBe(search.element);
    await search.setValue('');
    expect(wrapper.get('.app-toolbar__navigation').text()).toContain('1 / 2');
    wrapper.unmount();
  });

  it('shows mobile pagination only with a continuation or a return path', async () => {
    mockContentWidth('.app-data-table', 420);
    const media = vi.spyOn(window, 'matchMedia').mockReturnValue({
      matches: true,
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    } as unknown as MediaQueryList);
    const page = { offset: 0, limit: 20, total: null, nextOffset: null };
    const wrapper = mountTable({ columns: columns.slice(0, 1), pagination: page });
    try {
      await nextTick();
      expect(wrapper.find('.app-toolbar').exists()).toBe(false);
      await wrapper.setProps({ pagination: { ...page, nextOffset: 20 } });
      const more = wrapper.get('button[aria-label="More table controls"]');
      await more.trigger('click');
      expect(more.attributes('aria-controls')).toBe(wrapper.get('nav').attributes('id'));
      await wrapper.get('button[aria-label="Next"]').trigger('click');
      await wrapper.setProps({ pagination: { ...page, offset: 20 } });
      await wrapper.get('button[aria-label="Previous"]').trigger('click');
      expect(wrapper.emitted('update:offset')).toEqual([[20], [0]]);
      await wrapper.setProps({ pagination: page });
      expect(wrapper.find('.app-toolbar').exists()).toBe(false);
    } finally {
      wrapper.unmount();
      media.mockRestore();
    }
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

  it('keeps the same framed columns while loading and renders no selectable placeholder rows', async () => {
    const columns = [
      { key: 'name', label: 'Name', width: '40%', sortable: true },
      { key: 'status', label: 'Status', align: 'end' as const, mobile: 'hidden' as const },
    ];
    const wrapper = mountTable({ columns, selectable: true, minWidth: '24rem', loading: true });
    const frame = wrapper.get('.app-table-frame').element;
    const table = wrapper.get('table');
    expect(table.attributes('style')).toContain('--app-table-min-width: 24rem');
    expect(table.get('thead th.app-data-table__column').attributes('style')).toContain('40%');
    expect(table.get('tbody').attributes('aria-hidden')).toBe('true');
    expect(table.get('tbody tr').findAll('td')).toHaveLength(3);
    expect(table.get('tbody tr').find('.app-data-table__cell--mobile-hidden').exists()).toBe(true);
    expect(table.find('tbody input').exists()).toBe(false);
    expect(wrapper.get('[role="status"]').text()).toBe(i18n.global.t('common.loading'));

    await wrapper.setProps({ loading: false });
    expect(wrapper.get('.app-table-frame').element).toBe(frame);
    expect(table.get('tbody tr').text()).toContain('Alpha');
    expect(table.find('.app-skeleton').exists()).toBe(false);
    wrapper.unmount();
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
    const frame = wrapper.get<HTMLElement>('.app-table-frame').element;
    const rail = wrapper.get('[role="scrollbar"][aria-orientation="vertical"]');
    expect(rail.attributes('aria-controls')).toBe(frame.id);
    expect(rail.element.previousElementSibling).toBe(frame);
    expect(frame.style.maxBlockSize).toBe('var(--table-max-block-size)');
    expect(wrapper.get('table').classes()).toContain('app-table--sticky');
    expect(wrapper.find('[data-app-scroll-panel]').exists()).toBe(false);
    await wrapper.setProps({ minWidth: '48em', routePanel: true });
    expect(wrapper.get('[aria-orientation="vertical"]').element).toBe(rail.element);
    expect(wrapper.get('[data-app-scroll-panel]').element).toBe(frame);
    expect(frame.style.maxBlockSize).toBe('');
    expect(wrapper.get('[data-app-scroll-panel]').get('table').classes()).toContain(
      'app-table--sticky',
    );
    expect(wrapper.get('thead').element).toBe(header);
    await wrapper.get('thead button').trigger('click');
    expect(wrapper.emitted('update:sort')).toEqual([[{ key: 'status', direction: 'asc' }]]);
  });

  it('reflows one set of rows, preserves row hooks, and only selects eligible records', async () => {
    const resize = mockContentWidth('.app-data-table', 440);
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
    await nextTick();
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
    await resize(1080);
    await nextTick();
    expect(wrapper.get('tbody tr').element).toBe(first.element);
    await wrapper.get('thead input[type="checkbox"]').setValue(true);
    expect(wrapper.emitted('update:selected')).toEqual([[['b']]]);
  });

  it('retains actions without idle filters in an empty collection and allows clearing a filter', async () => {
    const wrapper = mountTable(
      { rows: [], localSearch: true, localPagination: true },
      {
        filters: '<button data-test="filter">Filter</button>',
        'toolbar-actions': '<button data-test="create">Create</button>',
      },
    );
    expect(wrapper.get('.app-empty__title').text()).toBe(i18n.global.t('common.empty'));
    expect(wrapper.get('.app-empty__action [data-test="create"]').text()).toBe('Create');
    expect(
      wrapper
        .find('table, .app-data-table__toolbar, .app-pagination, [data-test="filter"]')
        .exists(),
    ).toBe(false);
    await wrapper.setProps({ loading: true });
    expect(wrapper.attributes('aria-busy')).toBe('true');
    expect(wrapper.find('.app-empty__action').exists()).toBe(false);
    await wrapper.setProps({ loading: false });

    await wrapper.setProps({ searchActive: true, searchEmpty: 'No matches' });
    expect(wrapper.get('.app-empty__title').text()).toBe('No matches');
    expect(wrapper.get('.app-data-table__toolbar [data-test="filter"]').text()).toBe('Filter');
    await wrapper.get('.app-empty__action button').trigger('click');
    expect(wrapper.emitted('clear-search')).toHaveLength(1);

    await wrapper.setProps({ rows, searchActive: false });
    expect(wrapper.find('table').exists()).toBe(true);
    expect(wrapper.findAll('[data-test="create"]')).toHaveLength(1);
    wrapper.unmount();
  });

  it('shares the same refresh handler between empty and populated collections', async () => {
    const wrapper = mountTable({ rows: [], refreshable: true });
    const refresh = () => wrapper.get('button[aria-label="Refresh"]');
    expect(refresh().text()).toBe('Refresh');
    await refresh().trigger('click');
    expect(wrapper.emitted('retry')).toHaveLength(1);
    await wrapper.setProps({ rows });
    expect(refresh().classes()).toContain('app-button--icon');
    await refresh().trigger('click');
    expect(wrapper.emitted('retry')).toHaveLength(2);
    await wrapper.setProps({ refreshable: { disabled: true } });
    expect(refresh().attributes('disabled')).toBeDefined();
    wrapper.unmount();
  });

  it('allows a dedicated empty action and keeps the way back from an empty remote page', async () => {
    const wrapper = mountTable(
      { rows: [], pagination: { offset: 0, limit: 25, total: 0 } },
      {
        'toolbar-actions': '<button>Export</button>',
        'empty-action': '<button>Refresh</button>',
      },
    );
    expect(wrapper.text()).toContain('Refresh');
    expect(wrapper.text()).not.toContain('Export');
    await wrapper.setProps({ pagination: { offset: 25, limit: 25, total: 25 } });
    await wrapper.get('.app-pagination button').trigger('click');
    expect(wrapper.emitted('update:offset')).toEqual([[0]]);
    wrapper.unmount();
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

  it('uses the compact identity layout only when one column stays visible next to the actions', async () => {
    mockContentWidth('.app-data-table', 400);
    const slots = { actions: '<button type="button">Open</button>' };
    const multiple = mountTable({ mobileLayout: 'list' }, slots);
    await nextTick();
    expect(multiple.classes()).not.toContain('app-data-table--mobile-identity');
    const singleIdentity = mountTable(
      {
        mobileLayout: 'list',
        columns: [columns[0], { ...columns[1], mobile: 'hidden' }],
      },
      slots,
    );
    await nextTick();
    expect(singleIdentity.classes()).toContain('app-data-table--mobile-identity');
  });

  it('changes table, toolbar and row actions together on host resize, without losing expanded details', async () => {
    const resize = mockContentWidth('.app-data-table', 784);
    const wrapper = mountTable(
      {
        mobileLayout: 'accordion',
        rowMenu: () => [{ id: 'edit', icon: 'pencil', label: 'Edit' }],
        columns: [...columns, { key: 'details', label: 'Details', value: () => ({}) }],
      },
      { filters: '<button>Filter</button>', 'row-description': '<p>Brief description</p>' },
    );
    await nextTick();
    expect(wrapper.find('table').exists()).toBe(true);
    expect(wrapper.get('thead button').text()).toBe('Status');
    expect(wrapper.text()).not.toContain('[object Object]');
    expect(wrapper.get('tbody tr td:last-child').text()).toBe('—');
    expect(wrapper.get('tbody tr td:first-child').text()).toContain('Brief description');
    await resize(628);
    await nextTick();
    const toggle = '[data-row-key="a"] button[aria-expanded]:not([data-context-trigger])';
    expect(wrapper.find('button[aria-label="More table controls"]').exists()).toBe(true);
    expect(wrapper.find('table').exists()).toBe(false);
    await wrapper.get(toggle).trigger('click');
    const detail = wrapper.get('[data-row-key="a"] [role="region"]');
    expect(detail.text()).toContain('Brief description');
    expect(detail.text()).not.toContain(wrapper.get(toggle).text());
    expect(wrapper.findAll('[data-context-trigger]')).toHaveLength(rows.length);
    expect(wrapper.text()).not.toContain('[object Object]');
    await resize(784);
    await nextTick();
    expect(wrapper.find('table').exists()).toBe(true);
    expect(wrapper.find('button[aria-label="More table controls"]').exists()).toBe(false);
    await resize(496);
    await nextTick();
    expect(wrapper.get(toggle).attributes('aria-expanded')).toBe('true');
    wrapper.unmount();
  });

  it('keeps the summary in the mobile trigger and the full row and actions on desktop', async () => {
    const resize = mockContentWidth('.app-data-table', 390);
    const wrapper = mountTable(
      {
        mobileLayout: 'accordion',
        embedded: true,
        columns: [columns[0], columns[1], { ...columns[2], mobile: 'summary' }],
      },
      {
        'cell-status': '<template #cell-status="{row}"><b>{{row.status}}</b></template>',
        'row-details':
          '<template #row-details="{row}"><a :href="row.id">{{row.amount}}</a></template>',
        actions: '<button type="button">Open</button>',
      },
    );
    await nextTick();
    const first = wrapper.get('.app-data-table__accordion--embedded [data-row-key="a"]');
    const toggle = first.get('button[aria-expanded]');
    expect(toggle.text()).toContain('Alpha');
    expect(toggle.get('b').text()).toBe('active');
    expect(first.findAll('button')).toHaveLength(1);
    expect(first.get('[role="region"]').attributes('inert')).toBeDefined();
    await toggle.trigger('click');
    const details = first.get('[role="region"]');
    expect(details.attributes('inert')).toBeUndefined();
    expect(details.get('a').text()).toBe('1200');
    expect(details.text()).not.toContain('active');
    expect(first.find('dl').exists()).toBe(false);
    await resize(1200);
    await nextTick();
    const desktop = wrapper.get('tbody [data-row-key="a"]');
    expect(desktop.get('b').text()).toBe('active');
    expect(desktop.get('button').text()).toBe('Open');
    expect(desktop.find('a').exists()).toBe(false);
    expect(wrapper.find('.app-disclosure').exists()).toBe(false);
  });

  it('renders one mobile accordion with exclusive rows, labeled details and working slots', async () => {
    mockContentWidth('.app-data-table', 420);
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
      await nextTick();
      expect(wrapper.find('table').exists()).toBe(false);
      const list = wrapper.get('.app-table-frame[role="list"]');
      await wrapper.setProps({ loading: true });
      expect(list.findAll('.app-disclosure__placeholder')).toHaveLength(5);
      expect(list.find('button').exists()).toBe(false);
      const placeholder = list.get('.app-data-table__accordion-rows').element;
      await wrapper.setProps({ loading: false });
      expect(wrapper.get('.app-table-frame[role="list"]').element).toBe(list.element);
      const rowsContent = list.get('.app-data-table__accordion-rows');
      expect(rowsContent.element).not.toBe(placeholder);
      expect(rowsContent.attributes('aria-hidden')).toBeUndefined();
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
    mockContentWidth('.app-data-table', 420);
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
      await nextTick();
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
    mockContentWidth('.app-data-table', 420);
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
      await nextTick();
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
