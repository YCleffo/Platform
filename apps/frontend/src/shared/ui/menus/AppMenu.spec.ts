import { describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { h, nextTick } from 'vue';
import { createMemoryHistory, createRouter } from 'vue-router';
import AppDropdown from '../fields/AppDropdown.vue';
import AppDialog from '../overlays/AppDialog.vue';
import AppContextMenu from './AppContextMenu.vue';
import AppMenu from './AppMenu.vue';
import { searchMenu, type ContextMenuTriggerAttrs, type MenuItem } from './types';
import { i18n } from '@/shared/i18n';
import { Pencil } from '@/shared/ui/icons';

const global = { plugins: [i18n] };
async function flush() {
  await nextTick();
  await new Promise((resolve) => setTimeout(resolve, 20));
}
const options = [
  { value: 'one', label: 'One' },
  { value: 'disabled', label: 'Disabled', disabled: true },
  { value: 'two', label: 'Two' },
];
function click(selector: string) {
  document.querySelector<HTMLButtonElement>(selector)!.click();
}
function key(key: string) {
  document.activeElement!.dispatchEvent(
    new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }),
  );
}
function getNativeContext(selector: string): MouseEvent {
  const event = new MouseEvent('contextmenu', { bubbles: true, cancelable: true });
  document.querySelector(selector)!.dispatchEvent(event);
  return event;
}

describe('shared menus', () => {
  it('keeps the selected value exact when the trigger has no leading slot', async () => {
    const wrapper = mount(AppDropdown, {
      props: { id: 'filter', label: 'Filter', modelValue: 'one', options },
      global,
    });
    try {
      const trigger = wrapper.get('[data-dropdown-trigger]');
      expect(trigger.attributes('aria-labelledby')).toBe('filter-label filter-value');
      expect(trigger.element.textContent).toBe('One');
      await wrapper.setProps({ modelValue: 'two' });
      expect(trigger.element.textContent).toBe('Two');
    } finally {
      wrapper.unmount();
    }
  });

  it('shows an explicit empty option as the default without a redundant clear button', async () => {
    const wrapper = mount(AppDropdown, {
      props: {
        label: 'Room',
        modelValue: '',
        clearable: true,
        options: [{ value: '', label: 'All rooms' }, ...options],
      },
      global,
    });
    try {
      expect(wrapper.get('[data-dropdown-trigger]').text()).toBe('All rooms');
      expect(wrapper.find('.app-dropdown__clear').exists()).toBe(false);
      await wrapper.setProps({ options, placeholder: 'Choose a room' });
      expect(wrapper.get('[data-dropdown-trigger]').text()).toBe('Choose a room');
    } finally {
      wrapper.unmount();
    }
  });

  it('pages remote options inside the menu and keeps the selected label after a new search', async () => {
    const wrapper = mount(AppDropdown, {
      attachTo: document.body,
      props: {
        id: 'lookup',
        label: 'Actor',
        modelValue: 'one',
        searchable: 'remote',
        options,
        more: { label: 'More' },
      },
      global,
    });
    try {
      click('#lookup');
      await flush();
      const marker = document.querySelector('#lookup-menu .app-nav-rail__marker');
      expect(marker?.classList.contains('app-nav-rail__marker--thin')).toBe(false);
      const more = document.querySelector<HTMLButtonElement>('#lookup-menu [role=menuitem]')!;
      more.focus();
      more.click();
      expect(wrapper.emitted('more')).toHaveLength(1);
      expect(wrapper.emitted('update:modelValue')).toBeUndefined();
      await wrapper.setProps({ more: { label: 'Loading', disabled: true } });
      await wrapper.setProps({ options: [...options, { value: 'new', label: 'Added' }] });
      await flush();
      expect(document.activeElement?.textContent).toContain('Added');
      const search = document.querySelector<HTMLInputElement>('.app-menu__search input')!;
      search.focus();
      search.value = 'server alias';
      search.dispatchEvent(new Event('input', { bubbles: true }));
      await flush();
      expect(wrapper.emitted('search')).toEqual([['server alias']]);
      await wrapper.setProps({ options: [{ value: 'other', label: 'Result' }], more: undefined });
      await flush();
      expect(document.querySelector('#lookup-menu')?.textContent).toContain('Result');
      expect(wrapper.get('#lookup').text()).toContain('One');
      expect(document.activeElement).toBe(search);
    } finally {
      wrapper.unmount();
    }
  });

  it('moves one rail marker across dropdown choices without changing the selected value', async () => {
    const wrapper = mount(AppDropdown, {
      attachTo: document.body,
      props: { id: 'marker-unit', label: 'Choice', modelValue: 'one', options, size: 's' },
      global,
    });
    try {
      click('#marker-unit');
      await flush();
      const menu = document.querySelector<HTMLElement>('#marker-unit-menu')!;
      const rows = Array.from(menu.querySelectorAll<HTMLElement>('[data-menu-id]'));
      rows.forEach((item, index) => {
        Object.defineProperties(item, {
          offsetTop: { value: index * 48 },
          offsetHeight: { value: 40 },
        });
      });
      const markers = menu.querySelectorAll<HTMLElement>('.app-nav-rail__marker');
      expect(markers).toHaveLength(1);
      expect(markers[0]!.classList.contains('app-nav-rail__marker--thin')).toBe(true);
      const y = () => parseFloat(markers[0]!.style.getPropertyValue('--nav-marker-y'));
      const hover = async (index: number) => {
        rows[index]!.dispatchEvent(
          new PointerEvent('pointerover', { bubbles: true, pointerType: 'mouse' }),
        );
        await flush();
      };
      await hover(2);
      expect(y()).toBeCloseTo(103.2);
      expect(markers[0]!.style.getPropertyValue('--nav-marker-bound')).toBe('136px');
      await hover(1);
      expect(y()).toBeCloseTo(7.2);
      await hover(2);
      menu.dispatchEvent(new PointerEvent('pointerleave', { pointerType: 'mouse' }));
      await nextTick();
      expect(y()).toBeCloseTo(7.2);
      key('End');
      await nextTick();
      expect(document.activeElement).toBe(rows[2]);
      expect(y()).toBeCloseTo(103.2);
      key('Home');
      await nextTick();
      expect(y()).toBeCloseTo(7.2);
      expect(rows[0]?.getAttribute('aria-checked')).toBe('true');
      expect(wrapper.emitted('update:modelValue')).toBeUndefined();
      key('Escape');
      await flush();
      expect(document.activeElement).toBe(wrapper.get('#marker-unit').element);
    } finally {
      wrapper.unmount();
    }
  });

  it('returns focus to the dropdown trigger after clearing the selection', async () => {
    const wrapper = mount(AppDropdown, {
      attachTo: document.body,
      props: { id: 'clear-unit', label: 'Choice', modelValue: 'one', options, clearable: true },
      global,
    });
    try {
      const clear = wrapper.get<HTMLButtonElement>('.app-dropdown__clear');
      clear.element.focus();
      await clear.trigger('click');
      expect(wrapper.emitted('update:modelValue')).toEqual([['']]);
      await wrapper.setProps({ modelValue: '' });
      expect(wrapper.find('.app-dropdown__clear').exists()).toBe(false);
      expect(document.activeElement).toBe(wrapper.get('#clear-unit').element);
    } finally {
      wrapper.unmount();
    }
  });

  it('emits a mobile selection after returning from the menu history entry', async () => {
    vi.stubGlobal('innerWidth', 393);
    const wrapper = mount(AppDropdown, {
      attachTo: document.body,
      props: { id: 'history-unit', label: 'Choice', modelValue: 'one', options },
      global,
    });
    try {
      const originalState = window.history.state;
      click('#history-unit');
      await flush();
      expect(window.history.state.appMenu).toBe('history-unit-menu');
      const selectionAtReturn = new Promise((resolve) => {
        window.addEventListener('popstate', () => resolve(wrapper.emitted('update:modelValue')), {
          once: true,
        });
      });

      click('#history-unit-menu [data-menu-id="two"]');

      expect(await selectionAtReturn).toBeUndefined();
      expect(window.history.state).toEqual(originalState);
      expect(wrapper.emitted('update:modelValue')).toEqual([['two']]);
    } finally {
      wrapper.unmount();
      vi.unstubAllGlobals();
    }
  });

  it('switches dropdowns and contextual actions in the same dialog but blocks a trigger behind it', async () => {
    const dropdown = (id: string) => h(AppDropdown, { id, label: id, modelValue: 'one', options });
    const wrapper = mount(
      {
        render: () =>
          h('div', [
            dropdown('page-field'),
            h(
              AppDialog,
              { modelValue: true, title: 'Dialog' },
              {
                default: () => [
                  dropdown('dialog-first'),
                  dropdown('dialog-second'),
                  h(AppContextMenu, {
                    id: 'dialog-context',
                    label: 'Actions',
                    showTrigger: true,
                    items: [{ id: 'context-edit', label: 'Edit', icon: Pencil }],
                  }),
                ],
              },
            ),
          ]),
      },
      { attachTo: document.body, global },
    );
    try {
      await flush();
      click('#dialog-first');
      await flush();
      expect(document.querySelector('#dialog-first-menu')).not.toBeNull();

      click('#dialog-second span');
      await flush();
      expect(document.querySelector('#dialog-first-menu')).toBeNull();
      expect(document.activeElement?.closest('[role="menu"]')?.id).toBe('dialog-second-menu');

      click('#dialog-context [data-context-trigger]');
      await flush();
      expect(document.querySelector('#dialog-second-menu')).toBeNull();
      expect(document.activeElement?.getAttribute('data-menu-id')).toBe('context-edit');

      click('#page-field');
      await flush();
      expect(document.querySelector('[data-menu-id="context-edit"]')).toBeNull();
      expect(document.querySelector('#page-field-menu')).toBeNull();
      expect(document.activeElement?.closest('#dialog-context')).not.toBeNull();
      expect(wrapper.findComponent(AppDialog).emitted('update:modelValue')).toBeUndefined();
    } finally {
      wrapper.unmount();
    }
  });

  it('returns focus to search after its clear button disappears', async () => {
    const wrapper = mount(AppDropdown, {
      attachTo: document.body,
      props: {
        id: 'clear-search-unit',
        label: 'Choice',
        modelValue: 'two',
        options,
        searchable: true,
      },
      global,
    });
    try {
      click('#clear-search-unit');
      await flush();
      const input = document.querySelector<HTMLInputElement>('.app-menu input')!;
      input.value = 'one';
      input.dispatchEvent(new Event('input', { bubbles: true }));
      await flush();
      const button = document.querySelector<HTMLButtonElement>('.app-menu__search button')!;
      button.focus();
      button.click();
      await flush();
      expect(document.activeElement).toBe(document.querySelector('.app-menu input'));
      expect(document.querySelectorAll('[data-menu-id]')).toHaveLength(3);
    } finally {
      wrapper.unmount();
    }
  });
  it('focuses the selected item when a non-searchable dropdown is reopened', async () => {
    const wrapper = mount(AppDropdown, {
      attachTo: document.body,
      props: { id: 'selected-unit', label: 'Choice', modelValue: 'two', options },
      global,
    });
    try {
      click('#selected-unit');
      await flush();
      expect(document.activeElement?.getAttribute('data-menu-id')).toBe('two');
    } finally {
      wrapper.unmount();
    }
  });
  it('searches nested labels and descriptions, carrying inherited restrictions', () => {
    const items: MenuItem[] = [
      {
        id: 'folder',
        label: 'Design',
        disabled: true,
        children: [{ id: 'leaf', label: 'Color', description: 'HEX' }],
      },
    ];
    expect(searchMenu(items, 'hex')[0]).toMatchObject({
      id: 'leaf',
      disabled: true,
      description: 'Design · HEX',
    });
    expect(searchMenu(items, 'design')).toHaveLength(1);
    expect(searchMenu(items, 'absent')).toEqual([]);
  });

  it('opens from the keyboard, skips structural entries, protects disabled choices and restores focus', async () => {
    const wrapper = mount(AppDropdown, {
      attachTo: document.body,
      props: { id: 'unit', label: 'Choice', modelValue: 'one', options },
      global,
    });
    try {
      const trigger = document.querySelector<HTMLButtonElement>('#unit')!;
      trigger.focus();
      key('ArrowDown');
      await flush();
      expect(document.activeElement?.getAttribute('data-menu-id')).toBe('one');
      key('ArrowDown');
      await flush();
      expect(document.activeElement?.getAttribute('aria-disabled')).toBe('true');
      click('[data-menu-id="disabled"]');
      await flush();
      expect(wrapper.emitted('update:modelValue')).toBeUndefined();
      key('End');
      await flush();
      expect(document.activeElement?.getAttribute('data-menu-id')).toBe('two');
      click('[data-menu-id="two"]');
      await flush();
      expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['two']);
      expect(document.activeElement).toBe(trigger);
      expect(trigger.getAttribute('aria-expanded')).toBe('false');
    } finally {
      wrapper.unmount();
    }
  });

  it('searches with an empty state and closes on Escape without leaking to a dialog', async () => {
    const wrapper = mount(AppDropdown, {
      attachTo: document.body,
      props: { id: 'search-unit', label: 'Choice', modelValue: 'one', options, searchable: true },
      global,
    });
    let escapes = 0;
    const listener = (event: KeyboardEvent) => {
      if (event.key === 'Escape') escapes++;
    };
    document.addEventListener('keydown', listener);
    try {
      click('#search-unit');
      await flush();
      const input = document.querySelector<HTMLInputElement>('.app-menu input')!;
      expect(document.activeElement).toBe(input);
      input.value = 'missing';
      input.dispatchEvent(new Event('input', { bubbles: true }));
      await flush();
      expect(document.querySelector('.app-menu__empty')).not.toBeNull();
      key('Escape');
      await flush();
      expect(escapes).toBe(0);
      expect(document.querySelector('.app-menu')).toBeNull();
    } finally {
      wrapper.unmount();
      document.removeEventListener('keydown', listener);
    }
  });

  it('keeps multiple selection open and clears without submitting a form', async () => {
    const wrapper = mount(AppDropdown, {
      attachTo: document.body,
      props: {
        id: 'multi-unit',
        label: 'Choice',
        modelValue: ['one'],
        options,
        multiple: true,
        clearable: true,
      },
      global,
    });
    try {
      click('#multi-unit');
      await flush();
      click('[data-menu-id="two"]');
      await flush();
      expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([['one', 'two']]);
      expect(document.querySelector('.app-menu')).not.toBeNull();
      key('Escape');
      await flush();
      expect(document.querySelector('.app-dropdown__clear')?.getAttribute('type')).toBe('button');
      click('.app-dropdown__clear');
      await flush();
      expect(wrapper.emitted('update:modelValue')?.[1]).toEqual([[]]);
      expect(document.querySelector('.app-dropdown__clear')).toBeNull();
    } finally {
      wrapper.unmount();
    }
  });

  it('opens a submenu with ArrowRight and returns to its parent with ArrowLeft', async () => {
    const wrapper = mount(AppMenu, {
      attachTo: document.body,
      props: {
        modelValue: true,
        label: 'Tree',
        items: [{ id: 'parent', label: 'Folder', children: [{ id: 'child', label: 'Child' }] }],
      },
      global,
    });
    try {
      await flush();
      key('ArrowRight');
      await flush();
      expect(document.activeElement?.getAttribute('data-menu-id')).toBe('child');
      expect(document.querySelector('[data-menu-depth="1"]')).not.toBeNull();
      key('ArrowLeft');
      await flush();
      expect(document.activeElement?.getAttribute('data-menu-id')).toBe('parent');
    } finally {
      wrapper.unmount();
    }
  });

  it('updates a visible nested selection and drops a branch when its permission changes', async () => {
    const tree = (label: string, checked = false, disabled = false): MenuItem[] => [
      {
        id: 'folder',
        label: 'Folder',
        disabled,
        children: [{ id: 'item', label, checkType: 'checkbox', checked }],
      },
    ];
    const wrapper = mount(AppMenu, {
      attachTo: document.body,
      props: { modelValue: true, label: 'Tree', items: tree('Old label'), closeOnSelect: false },
      global,
    });
    try {
      await flush();
      key('ArrowRight');
      await flush();
      const current = () => document.querySelector<HTMLElement>('[data-menu-id="item"]');
      expect(current()?.getAttribute('aria-checked')).toBe('false');
      await wrapper.setProps({ items: tree('Updated label', true) });
      await flush();
      expect(current()?.textContent).toContain('Updated label');
      expect(current()?.getAttribute('aria-checked')).toBe('true');
      await wrapper.setProps({ items: tree('Restricted label', true, true) });
      await flush();
      expect(current()).toBeNull();
      expect(document.activeElement?.getAttribute('data-menu-id')).toBe('folder');
      key('ArrowRight');
      await flush();
      expect(current()).toBeNull();
      await wrapper.setProps({ items: tree('Allowed again') });
      await flush();
      expect(current()).toBeNull();
      expect(wrapper.emitted('select')).toBeUndefined();
    } finally {
      wrapper.unmount();
    }
  });

  it('switches to a single panel when a deep cascade would overflow even at minimum width', async () => {
    vi.stubGlobal(
      'visualViewport',
      Object.assign(new EventTarget(), {
        width: 800,
        height: 640,
        offsetLeft: 0,
        offsetTop: 0,
      }),
    );
    let items: MenuItem[] = [{ id: 'leaf', label: 'Leaf' }];
    for (let i = 4; i > 0; i--)
      items = [{ id: 'folder-' + i, label: 'Folder ' + i, children: items }];
    const wrapper = mount(AppMenu, {
      attachTo: document.body,
      props: { modelValue: true, label: 'Tree', items },
      global,
    });
    try {
      await flush();
      for (let depth = 1; depth <= 4; depth++) {
        key('ArrowRight');
        await flush();
        const panels = document.querySelectorAll<HTMLElement>('[data-menu-depth]');
        expect(panels).toHaveLength(depth === 4 ? 1 : depth + 1);
        for (const panel of panels)
          expect(parseFloat(panel.style.left) + parseFloat(panel.style.width)).toBeLessThanOrEqual(
            788,
          );
      }
      expect(document.activeElement?.getAttribute('data-menu-id')).toBe('leaf');
      key('ArrowLeft');
      await flush();
      expect(document.activeElement?.getAttribute('data-menu-id')).toBe('folder-4');
      expect(document.querySelectorAll('[data-menu-depth]')).toHaveLength(4);
    } finally {
      wrapper.unmount();
      vi.unstubAllGlobals();
    }
  });

  it('keeps Back inside a mobile menu until the last level closes, even after a quick reopen', async () => {
    vi.stubGlobal('innerWidth', 393);
    const originalState = window.history.state;
    const wrapper = mount(AppDropdown, {
      attachTo: document.body,
      props: {
        id: 'history-tree',
        label: 'Tree',
        modelValue: '',
        options: [{ value: 'folder', label: 'Folder', children: options }],
      },
      global,
    });
    const navigateBack = async () => {
      const popped = new Promise<void>((resolve) =>
        window.addEventListener('popstate', () => resolve(), { once: true }),
      );
      window.history.back();
      await popped;
      await flush();
    };
    try {
      click('#history-tree');
      await flush();
      key('ArrowRight');
      await flush();
      expect(document.querySelector('[data-menu-depth="1"]')).not.toBeNull();
      await navigateBack();
      expect(document.activeElement?.getAttribute('data-menu-id')).toBe('folder');
      expect(window.history.state?.appMenu).toBe('history-tree-menu');
      await navigateBack();
      expect(document.querySelector('.app-menu')).toBeNull();
      expect(window.history.state).toEqual(originalState);
      click('#history-tree');
      await flush();
      key('Escape');
      await flush();
      click('#history-tree');
      await flush();
      await navigateBack();
      expect(document.querySelector('.app-menu')).toBeNull();
      expect(document.activeElement?.id).toBe('history-tree');
      expect(window.history.state).toEqual(originalState);
    } finally {
      wrapper.unmount();
      window.history.replaceState(originalState, '');
      vi.unstubAllGlobals();
    }
  });

  it('closes on outside click and disables an open dropdown', async () => {
    const wrapper = mount(AppDropdown, {
      attachTo: document.body,
      props: { id: 'outside-unit', label: 'Choice', modelValue: 'one', options },
      global,
    });
    try {
      click('#outside-unit');
      await flush();
      document.body.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
      await flush();
      expect(document.querySelector('.app-menu')).toBeNull();
      click('#outside-unit');
      await flush();
      await wrapper.setProps({ disabled: true });
      await flush();
      expect(document.querySelector('.app-menu')).toBeNull();
      expect(document.querySelector<HTMLButtonElement>('#outside-unit')?.disabled).toBe(true);
    } finally {
      wrapper.unmount();
    }
  });

  it('opens the shared menu on a link and preserves native text editing and Shift+right-click', async () => {
    const wrapper = mount(AppContextMenu, {
      attachTo: document.body,
      props: { items: [{ id: 'act', label: 'Action', icon: 'pencil' }], label: 'Context' },
      slots: {
        default:
          '<div id="area" tabindex="0">Area<input id="native" /><a id="link" href="/">Link</a></div>',
      },
      global,
    });
    try {
      expect(getNativeContext('#native').defaultPrevented).toBe(false);
      expect(getNativeContext('#link').defaultPrevented).toBe(true);
      await flush();
      expect(document.querySelector('[data-menu-id="act"]')).not.toBeNull();
      key('Escape');
      await flush();
      const escape = new MouseEvent('contextmenu', {
        bubbles: true,
        cancelable: true,
        shiftKey: true,
      });
      document.querySelector('#link')!.dispatchEvent(escape);
      expect(escape.defaultPrevented).toBe(false);
      expect(document.querySelector('[data-menu-id="act"]')).toBeNull();
      const event = new KeyboardEvent('keydown', {
        key: 'F10',
        shiftKey: true,
        bubbles: true,
        cancelable: true,
      });
      document.querySelector('#link')!.dispatchEvent(event);
      await flush();
      expect(event.defaultPrevented).toBe(true);
      expect(document.querySelector('[data-menu-id="act"]')).not.toBeNull();
    } finally {
      wrapper.unmount();
    }
  });

  it('shares items between the visible trigger and contextual open in a dialog', async () => {
    const dialog = document.createElement('section');
    dialog.setAttribute('role', 'dialog');
    document.body.appendChild(dialog);
    const wrapper = mount(AppContextMenu, {
      attachTo: dialog,
      props: {
        showTrigger: true,
        items: [
          { id: 'edit', label: 'Edit', icon: Pencil },
          {
            id: 'blocked',
            label: 'Transfer',
            icon: 'transfer-horizontal',
            disabled: true,
            description: 'No targets',
          },
          { id: 'line', kind: 'separator', label: '' },
          { id: 'delete', label: 'Delete', icon: 'trash', danger: true },
        ],
        label: 'Actions for Lynn',
      },
      slots: { default: '<div id="context-area">Area <input id="native-input"></div>' },
      global,
    });
    try {
      const trigger = wrapper.get<HTMLButtonElement>('button[aria-haspopup="menu"]').element;
      expect(trigger.getAttribute('aria-label')).toBe('Actions for Lynn');
      trigger.focus();
      key('ArrowDown');
      await flush();
      const menuId = trigger.getAttribute('aria-controls');
      expect(dialog.querySelector(`[id="${menuId}"]`)).not.toBeNull();
      expect(document.activeElement?.getAttribute('data-menu-id')).toBe('edit');
      expect(
        document.activeElement?.querySelector('svg[aria-hidden="true"] use')?.getAttribute('href'),
      ).toMatch(/#pencil$/);
      key('ArrowDown');
      expect(document.activeElement?.getAttribute('aria-disabled')).toBe('true');
      expect(document.activeElement?.textContent).toContain('No targets');
      expect(
        document.activeElement?.querySelector('svg[aria-hidden="true"] use')?.getAttribute('href'),
      ).toMatch(/#transfer-horizontal$/);
      key('Escape');
      await flush();
      expect(document.activeElement).toBe(trigger);
      expect(trigger.getAttribute('aria-expanded')).toBe('false');
      const input = getNativeContext('#native-input');
      expect(input.defaultPrevented).toBe(false);
      const area = getNativeContext('#context-area');
      expect(area.defaultPrevented).toBe(true);
      await flush();
      const choice = dialog.querySelector<HTMLButtonElement>('[data-menu-id="delete"]')!;
      choice.click();
      choice.click();
      await flush();
      expect(wrapper.emitted('select')).toHaveLength(1);
      expect(document.activeElement).toBe(trigger);
      await wrapper.setProps({ items: [{ kind: 'separator', id: 'none', label: '' }] });
      expect(wrapper.find('button[aria-haspopup="menu"]').exists()).toBe(false);
      expect(getNativeContext('#context-area').defaultPrevented).toBe(false);
    } finally {
      wrapper.unmount();
      dialog.remove();
    }
  });

  it('marks a single current link, preferring the exact page to its primary section', async () => {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/profile', name: 'profile', component: { template: '<div />' } },
        {
          path: '/profile/:tab',
          name: 'tab',
          meta: { primaryNavigation: 'profile' },
          component: { template: '<div />' },
        },
      ],
    });
    await router.push('/profile/security');
    const wrapper = mount(AppContextMenu, {
      attachTo: document.body,
      props: {
        label: 'Navigation',
        showTrigger: true,
        items: [
          { id: 'profile', label: 'Profile', icon: 'user', to: { name: 'profile' } },
          { id: 'account', label: 'Account', icon: 'settings', to: '/profile/account' },
        ],
      },
      global: { plugins: [router, i18n] },
    });
    try {
      for (const [tab, link] of [
        ['security', 'profile'],
        ['account', 'account'],
      ] as const) {
        if (tab === 'account') await router.push('/profile/account');
        await flush();
        await wrapper.get('button[aria-haspopup="menu"]').trigger('click');
        await flush();
        const active = document.querySelectorAll('[role="menu"] a[aria-current="page"]');
        expect(active).toHaveLength(1);
        expect(active[0]?.getAttribute('data-menu-id')).toBe(link);
        key('Escape');
        await flush();
      }
    } finally {
      wrapper.unmount();
    }
  });

  it('renders real hrefs for the allowed navigation and activates a focused link with Space', async () => {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/', name: 'start', component: { template: '<div />' } },
        { path: '/edit/:id', name: 'edit', component: { template: '<div />' } },
      ],
    });
    await router.push('/');
    await router.isReady();
    const resolve = vi.spyOn(router, 'resolve');
    const wrapper = mount(AppContextMenu, {
      attachTo: document.body,
      props: {
        label: 'Actions',
        showTrigger: true,
        items: [
          {
            id: 'allowed',
            label: 'Edit',
            icon: 'pencil',
            to: { name: 'edit', params: { id: 'l-42' } },
          },
          { id: 'blocked', label: 'Blocked', icon: 'lock', disabled: true, to: '/edit/l-43' },
        ],
      },
      global: { plugins: [router, i18n] },
    });
    try {
      expect(resolve).not.toHaveBeenCalled();
      await wrapper.get('button[aria-haspopup="menu"]').trigger('click');
      await flush();
      expect(document.querySelector('a[data-menu-id="allowed"]')?.getAttribute('href')).toBe(
        '/edit/l-42',
      );
      expect(document.querySelector('button[data-menu-id="blocked"]')?.hasAttribute('href')).toBe(
        false,
      );
      key(' ');
      await flush();
      expect(router.currentRoute.value.fullPath).toBe('/edit/l-42');
      expect(wrapper.emitted('select')).toHaveLength(1);
      expect(wrapper.get('button[aria-haspopup="menu"]').attributes('aria-expanded')).toBe('false');
    } finally {
      resolve.mockRestore();
      wrapper.unmount();
    }
  });

  it('renders a visible label and supports sizes s, m, l on dropdown', async () => {
    const wrapper = mount(AppDropdown, {
      props: {
        id: 'label-unit',
        label: 'Plan label',
        modelValue: 'one',
        options,
        showLabel: true,
        size: 'l',
      },
      global,
    });
    expect(wrapper.get('.app-dropdown__label').text()).toBe('Plan label');
    expect(wrapper.get('.app-dropdown').classes()).toContain('app-dropdown--l');
    expect(wrapper.get('.app-dropdown').classes()).toContain('app-dropdown--with-label');
  });

  it('matches dropdown menu panel width to anchor trigger width', async () => {
    const anchor = document.createElement('button');
    anchor.getBoundingClientRect = () => ({
      width: 550,
      height: 44,
      top: 100,
      bottom: 144,
      left: 50,
      right: 600,
      x: 50,
      y: 100,
      toJSON: () => {},
    });
    document.body.appendChild(anchor);
    const wrapper = mount(AppMenu, {
      attachTo: document.body,
      props: {
        modelValue: true,
        label: 'Wide menu',
        anchor,
        items: [{ id: 'opt1', label: 'Option 1' }],
      },
      global,
    });
    try {
      await flush();
      const panel = document.querySelector<HTMLElement>('.app-menu__panel')!;
      expect(panel).not.toBeNull();
      expect(panel.style.width).toBe('550px');
    } finally {
      wrapper.unmount();
      anchor.remove();
    }
  });

  it('closes an open menu when the route changes', async () => {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/', name: 'home', component: { template: '<div />' } },
        { path: '/next', name: 'next', component: { template: '<div />' } },
      ],
    });
    await router.push('/');
    await router.isReady();
    const wrapper = mount(AppMenu, {
      attachTo: document.body,
      props: {
        modelValue: true,
        id: 'route-unit',
        label: 'Route menu',
        items: [{ id: 'item', label: 'Item' }],
      },
      global: { plugins: [router, i18n] },
    });
    try {
      await flush();
      expect(document.querySelector('.app-menu')).not.toBeNull();
      await router.push('/next');
      await flush();
      expect(document.querySelector('.app-menu')).toBeNull();
      expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([false]);
    } finally {
      wrapper.unmount();
    }
  });

  it('removes its mobile history marker when unmounted while open', async () => {
    vi.stubGlobal('innerWidth', 393);
    window.history.replaceState({}, '');
    const wrapper = mount(AppMenu, {
      attachTo: document.body,
      props: {
        modelValue: true,
        id: 'unmount-unit',
        label: 'Unmount menu',
        items: [{ id: 'item', label: 'Item' }],
      },
      global,
    });
    try {
      await flush();
      expect(window.history.state.appMenu).toBe('unmount-unit');
    } finally {
      wrapper.unmount();
      expect(window.history.state.appMenu).toBeUndefined();
      vi.unstubAllGlobals();
    }
  });

  it('focuses the mobile action inside the dialog and restores its trigger on selection and Escape', async () => {
    const media = vi.spyOn(window, 'matchMedia').mockReturnValue({
      matches: true,
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    } as unknown as MediaQueryList);
    const wrapper = mount(AppContextMenu, {
      attachTo: document.body,
      props: {
        label: 'Row actions',
        showTrigger: true,
        items: [{ id: 'rename', label: 'Rename', icon: 'pencil' }],
      },
      global,
    });
    try {
      const trigger = wrapper.get('button[aria-haspopup="dialog"]');
      for (const close of ['select', 'escape']) {
        await trigger.trigger('click');
        await flush();
        const action = document.querySelector('[role="dialog"] [data-menu-id="rename"]');
        expect(action).not.toBeNull();
        expect(document.activeElement).toBe(action);
        if (close === 'select') click('[data-menu-id="rename"]');
        else key('Escape');
        await flush();
        expect(document.activeElement).toBe(trigger.element);
      }
      expect(wrapper.emitted('select')).toHaveLength(1);
    } finally {
      wrapper.unmount();
      media.mockRestore();
    }
  });

  it('delivers a delayed context action to the row where it was selected', async () => {
    vi.stubGlobal('innerWidth', 393);
    const previousState = window.history.state;
    const back = vi.spyOn(window.history, 'back').mockImplementation(() => {});
    const wrapper = mount(AppContextMenu, {
      attachTo: document.body,
      props: { label: 'Row actions', items: [{ id: 'rename', label: 'Rename', icon: 'pencil' }] },
      slots: {
        default: ({ triggerAttrs }: { triggerAttrs: (key: string) => ContextMenuTriggerAttrs }) =>
          ['first', 'second'].map((id) => h('button', { id, ...triggerAttrs(id) }, id)),
      },
      global,
    });

    try {
      await wrapper.get('#first').trigger('click');
      await flush();
      click('[data-menu-id="rename"]');
      await flush();
      expect(back).toHaveBeenCalledOnce();
      expect(wrapper.emitted('select')).toBeUndefined();

      await wrapper.get('#second').trigger('click');
      await flush();
      expect(wrapper.get('#second').attributes('aria-expanded')).toBe('true');
      window.dispatchEvent(new PopStateEvent('popstate', { state: previousState }));
      expect(wrapper.emitted('select')?.[0]?.[1]).toBe(wrapper.get('#first').element);
    } finally {
      wrapper.unmount();
      back.mockRestore();
      window.history.replaceState(previousState, '');
      vi.unstubAllGlobals();
    }
  });

  it('opens a context menu from a touch long press and suppresses the trailing click', async () => {
    vi.useFakeTimers();
    const wrapper = mount(AppContextMenu, {
      attachTo: document.body,
      props: { items: [{ id: 'act', label: 'Action', icon: 'pencil' }], label: 'Context' },
      slots: { default: '<button id="touch-area" data-context-long-press>Touch area</button>' },
      global,
    });
    try {
      const area = document.querySelector<HTMLElement>('#touch-area')!;
      area.dispatchEvent(
        new PointerEvent('pointerdown', {
          bubbles: true,
          cancelable: true,
          pointerType: 'touch',
          pointerId: 7,
          button: 0,
          clientX: 40,
          clientY: 30,
        }),
      );
      await vi.advanceTimersByTimeAsync(500);
      await nextTick();
      expect(document.querySelector('[data-menu-id="act"]')).not.toBeNull();
      const click = new MouseEvent('click', { bubbles: true, cancelable: true });
      area.dispatchEvent(click);
      expect(click.defaultPrevented).toBe(true);
      area.dispatchEvent(new FocusEvent('blur'));
      const item = document.querySelector<HTMLElement>('[data-menu-id="act"]')!;
      const retargeted = new PointerEvent('click', {
        bubbles: true,
        cancelable: true,
        pointerType: 'touch',
        pointerId: 7,
      });
      item.dispatchEvent(retargeted);
      expect(retargeted.defaultPrevented).toBe(true);
      expect(wrapper.emitted('select')).toBeUndefined();
      item.dispatchEvent(
        new PointerEvent('pointerdown', {
          bubbles: true,
          pointerType: 'touch',
          pointerId: 8,
        }),
      );
      item.click();
      await nextTick();
      expect(wrapper.emitted('select')).toHaveLength(1);
    } finally {
      wrapper.unmount();
      vi.useRealTimers();
    }
  });

  it('cancels a touch long press when the pointer moves', async () => {
    vi.useFakeTimers();
    const wrapper = mount(AppContextMenu, {
      attachTo: document.body,
      props: { items: [{ id: 'act', label: 'Action', icon: 'pencil' }], label: 'Context' },
      slots: { default: '<div id="move-area" tabindex="0">Move area</div>' },
      global,
    });
    try {
      const area = document.querySelector<HTMLElement>('#move-area')!;
      area.dispatchEvent(
        new PointerEvent('pointerdown', {
          bubbles: true,
          cancelable: true,
          pointerType: 'touch',
          pointerId: 8,
          button: 0,
          clientX: 20,
          clientY: 20,
        }),
      );
      area.dispatchEvent(
        new PointerEvent('pointermove', {
          bubbles: true,
          pointerType: 'touch',
          pointerId: 8,
          clientX: 60,
          clientY: 20,
        }),
      );
      await vi.advanceTimersByTimeAsync(500);
      await nextTick();
      expect(document.querySelector('[data-menu-id="act"]')).toBeNull();
    } finally {
      wrapper.unmount();
      vi.useRealTimers();
    }
  });

  it('gives a long press to the nearest context and leaves native scrolling enabled', async () => {
    vi.useFakeTimers();
    const wrapper = mount(
      {
        components: { AppContextMenu },
        template: `<AppContextMenu label="Global" :items="[{id:'global',label:'Global'}]">
        <AppContextMenu label="Local" :items="[{id:'local',label:'Local'}]"><div id="local-touch">row</div></AppContextMenu>
      </AppContextMenu>`,
      },
      { attachTo: document.body, global },
    );
    try {
      const event = new PointerEvent('pointerdown', {
        bubbles: true,
        cancelable: true,
        pointerType: 'touch',
        pointerId: 2,
        button: 0,
      });
      document.querySelector('#local-touch')?.dispatchEvent(event);
      expect(event.defaultPrevented).toBe(false);
      await vi.advanceTimersByTimeAsync(500);
      await nextTick();
      expect(document.querySelector('[data-menu-id="local"]')).not.toBeNull();
      expect(document.querySelector('[data-menu-id="global"]')).toBeNull();
    } finally {
      wrapper.unmount();
      vi.useRealTimers();
    }
  });

  it('opens above and to the left of the pointer near the lower right edge', async () => {
    const wrapper = mount(AppContextMenu, {
      attachTo: document.body,
      props: { label: 'Actions', items: [{ id: 'one', label: 'Open', icon: Pencil }] },
      slots: { default: '<button>Target</button>' },
      global,
    });
    const height = vi.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockReturnValue(160);
    try {
      const x = window.innerWidth - 24;
      const y = window.innerHeight - 24;
      await wrapper.get('button').trigger('contextmenu', { clientX: x, clientY: y });
      await flush();
      const panel = document.querySelector<HTMLElement>('.app-menu__panel')!;
      expect(parseFloat(panel.style.top) + 160).toBeLessThan(y);
      expect(parseFloat(panel.style.left) + parseFloat(panel.style.width)).toBe(x);
    } finally {
      wrapper.unmount();
      height.mockRestore();
    }
  });

  it('keeps a single menu across rapid close and reopen', async () => {
    const wrapper = mount(AppDropdown, {
      attachTo: document.body,
      props: { id: 'rapid-unit', label: 'Rapid', modelValue: 'one', options },
      global,
    });
    try {
      click('#rapid-unit');
      await flush();
      key('Escape');
      click('#rapid-unit');
      await flush();
      expect(document.querySelectorAll('.app-menu')).toHaveLength(1);
      expect(document.querySelector('#rapid-unit')?.getAttribute('aria-expanded')).toBe('true');
    } finally {
      wrapper.unmount();
    }
  });

  it('finishes a closing menu before another one becomes visible', async () => {
    const wrapper = mount(
      {
        components: { AppDropdown },
        template:
          '<div><AppDropdown id="first-unit" label="First" model-value="one" :options="options" /><AppDropdown id="second-unit" label="Second" model-value="one" :options="options" /></div>',
        setup: () => ({ options }),
      },
      { attachTo: document.body, global },
    );
    try {
      click('#first-unit');
      await flush();
      expect(document.querySelectorAll('.app-menu')).toHaveLength(1);
      click('#second-unit');
      await flush();
      expect(document.querySelector('#first-unit')?.getAttribute('aria-expanded')).toBe('false');
      expect(document.querySelectorAll('.app-menu')).toHaveLength(1);
      expect(document.querySelector('#second-unit')?.getAttribute('aria-expanded')).toBe('true');
    } finally {
      wrapper.unmount();
    }
  });
});
