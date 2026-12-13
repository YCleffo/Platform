import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import { createMemoryHistory, createRouter } from 'vue-router';
import { i18n } from '@/shared/i18n';
import SiteContextMenu from './SiteContextMenu.vue';

const router = createRouter({
  history: createMemoryHistory(),
  routes: [
    { path: '/', name: 'catalog', component: { template: '<div>Catalog</div>' } },
    { path: '/settings', name: 'settings', component: { template: '<div>Settings</div>' } },
  ],
});

async function flush() {
  await flushPromises();
  await nextTick();
}

function openMouseContext(target: HTMLElement, shiftKey = false): MouseEvent {
  const event = new MouseEvent('contextmenu', {
    bubbles: true,
    cancelable: true,
    button: 2,
    shiftKey,
  });
  target.dispatchEvent(event);
  return event;
}

describe('SiteContextMenu', () => {
  const clipboard = Object.getOwnPropertyDescriptor(navigator, 'clipboard');

  beforeEach(() => {
    vi.restoreAllMocks();
  });

  afterEach(() => {
    if (clipboard) Object.defineProperty(navigator, 'clipboard', clipboard);
    else Reflect.deleteProperty(navigator, 'clipboard');
    document.body.innerHTML = '';
  });

  it('opens one resource copy action outside the page area and leaves Shift with the browser', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined);
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });
    const header = document.createElement('header');
    header.innerHTML = '<button type="button"><img alt="Profile"></button>';
    const image = header.querySelector('img')!;
    image.src =
      'data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%2F%3E';
    document.body.append(header);
    const wrapper = mount(SiteContextMenu, {
      attachTo: document.body,
      global: { plugins: [router, i18n] },
    });
    try {
      expect(openMouseContext(image, true).defaultPrevented).toBe(false);
      expect(document.querySelector('[data-menu-id="share"]')).toBeNull();

      expect(openMouseContext(image).defaultPrevented).toBe(true);
      await flush();
      expect(document.querySelector('[data-menu-id="share"]')).not.toBeNull();
      expect(document.querySelector('[data-menu-id="copy"]')).toBeNull();
      const links = document.querySelectorAll<HTMLButtonElement>('[data-menu-id="copy-link"]');
      expect(links).toHaveLength(1);
      links[0]?.click();
      expect(writeText).toHaveBeenCalledExactlyOnceWith(image.src);
    } finally {
      wrapper.unmount();
      header.remove();
    }
  });

  it('opens the same page actions from a focused header button and consumes a repeated request', async () => {
    const headerButton = document.createElement('button');
    headerButton.textContent = 'Header action';
    document.body.append(headerButton);
    const wrapper = mount(SiteContextMenu, {
      attachTo: document.body,
      global: { plugins: [router, i18n] },
    });

    try {
      const request = (target: Element) => {
        const event = new KeyboardEvent('keydown', {
          key: 'F10',
          shiftKey: true,
          bubbles: true,
          cancelable: true,
        });
        target.dispatchEvent(event);
        return event;
      };
      headerButton.focus();
      expect(request(headerButton).defaultPrevented).toBe(true);
      await flush();
      const share = document.querySelector('[data-menu-id="share"]');
      expect(share).not.toBeNull();
      expect(request(share!).defaultPrevented).toBe(true);
      await flush();
      expect(document.querySelectorAll('[role="menu"]')).toHaveLength(1);
      expect(document.querySelector('[data-menu-id="share"]')).toBe(share);
    } finally {
      wrapper.unmount();
      headerButton.remove();
    }
  });

  it('renders slot content and prepares context items with clipboard and share actions', async () => {
    const wrapper = mount(SiteContextMenu, {
      attachTo: document.body,
      slots: {
        default: '<div id="content-area">Right-click here</div>',
      },
      global: {
        plugins: [router, i18n],
      },
    });

    try {
      const area = document.querySelector<HTMLElement>('#content-area')!;
      const event = new KeyboardEvent('keydown', {
        key: 'F10',
        shiftKey: true,
        bubbles: true,
        cancelable: true,
      });
      area.dispatchEvent(event);
      await flush();

      // Check context menu is open
      const copyBtn = document.querySelector<HTMLButtonElement>('[data-menu-id="copy"]');
      const pasteBtn = document.querySelector<HTMLButtonElement>('[data-menu-id="paste"]');
      const shareBtn = document.querySelector<HTMLButtonElement>('[data-menu-id="share"]');
      const reloadBtn = document.querySelector<HTMLButtonElement>('[data-menu-action="reload"]');

      expect(copyBtn).not.toBeNull();
      expect(pasteBtn).not.toBeNull();
      expect(shareBtn).not.toBeNull();
      expect(document.querySelector('[data-menu-id="catalog"]')).not.toBeNull();
      expect(
        document.querySelector(
          '[data-menu-id="settings"], [data-menu-id="theme"], [data-menu-id="density"]',
        ),
      ).toBeNull();
      expect(reloadBtn?.closest('[role="group"]')?.querySelectorAll('button')).toHaveLength(3);
      expect(reloadBtn?.closest('[role="menu"]')).toBeNull();
      expect(reloadBtn?.getAttribute('aria-label')).toBe(i18n.global.t('menus.reload'));

      // Paste should be disabled when clipboard is empty
      expect(pasteBtn?.getAttribute('aria-disabled')).toBe('true');
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps the same mobile page menu open without cloning the target', async () => {
    const media = vi.spyOn(window, 'matchMedia').mockImplementation(
      (query) =>
        ({
          matches: query === '(max-width: 767px)',
          addEventListener: vi.fn(),
          removeEventListener: vi.fn(),
        }) as unknown as MediaQueryList,
    );
    const wrapper = mount(SiteContextMenu, {
      attachTo: document.body,
      slots: { default: '<h1 id="plain-target">Page heading</h1>' },
      global: { plugins: [router, i18n] },
    });

    try {
      const dispatch = (selector: string, pointerType: string) => {
        const event = new PointerEvent('contextmenu', {
          bubbles: true,
          cancelable: true,
          pointerType,
        });
        document.querySelector(selector)!.dispatchEvent(event);
        expect(event.defaultPrevented).toBe(true);
      };
      dispatch('#plain-target', 'mouse');
      await flush();
      const dialog = document.querySelector('[role="dialog"]');
      expect(dialog).not.toBeNull();
      expect(document.querySelector('.app-dialog__preview')).toBeNull();
      dispatch('[data-menu-id="share"]', 'mouse');
      dispatch('[data-menu-id="share"]', 'touch');
      dispatch('.app-dialog__shade', 'mouse');
      await flush();
      expect([...document.querySelectorAll('[role="dialog"]')]).toEqual([dialog]);
      expect(document.querySelector('[data-menu-id="share"]')).not.toBeNull();
    } finally {
      wrapper.unmount();
      media.mockRestore();
    }
  });

  it('reads and applies the clipboard only to the search field that opened the menu', async () => {
    const readText = vi.fn().mockResolvedValue(' replacement');
    Object.defineProperty(navigator, 'clipboard', {
      value: {
        readText,
        writeText: vi.fn().mockResolvedValue(undefined),
      },
      configurable: true,
    });

    const wrapper = mount(SiteContextMenu, {
      attachTo: document.body,
      slots: {
        default: `<div id="content-area">Right-click here</div>
          <input id="search" type="search" data-app-search-context maxlength="12">
          <input id="ordinary-input">`,
      },
      global: {
        plugins: [router, i18n],
      },
    });

    try {
      const search = document.querySelector<HTMLInputElement>('#search')!;
      const ordinary = document.querySelector<HTMLInputElement>('#ordinary-input')!;
      search.value = 'some text';
      ordinary.value = 'untouched';
      ordinary.focus();
      expect(openMouseContext(ordinary).defaultPrevented).toBe(false);
      expect(
        openMouseContext(document.querySelector<HTMLElement>('#content-area')!).defaultPrevented,
      ).toBe(true);
      await flush();
      expect(document.querySelector('[data-menu-id="paste"]')?.getAttribute('aria-disabled')).toBe(
        'true',
      );
      expect(readText).not.toHaveBeenCalled();

      search.focus();
      search.setSelectionRange(4, 9);
      expect(openMouseContext(search).defaultPrevented).toBe(true);
      await flush();

      const pasteBtn = document.querySelector<HTMLButtonElement>('[data-menu-id="paste"]');
      expect(pasteBtn?.getAttribute('aria-disabled')).toBeNull();
      expect(readText).toHaveBeenCalledOnce();
      ordinary.focus();
      pasteBtn!.click();
      await flush();
      expect(search.value).toBe('some replace');
      expect(ordinary.value).toBe('untouched');
    } finally {
      wrapper.unmount();
    }
  });

  it('discards a delayed cut after opening a new search context', async () => {
    let finishWrite!: () => void;
    const writeText = vi.fn(
      () =>
        new Promise<void>((resolve) => {
          finishWrite = resolve;
        }),
    );
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });
    const wrapper = mount(SiteContextMenu, {
      attachTo: document.body,
      slots: {
        default: '<input id="search" type="search" data-app-search-context value="old text">',
      },
      global: { plugins: [router, i18n] },
    });
    try {
      const search = document.querySelector<HTMLInputElement>('#search')!;
      search.focus();
      search.setSelectionRange(0, 3);
      expect(openMouseContext(search).defaultPrevented).toBe(true);
      await flush();
      document.querySelector<HTMLButtonElement>('[data-menu-id="cut"]')!.click();
      expect(writeText).toHaveBeenCalledExactlyOnceWith('old');

      search.setSelectionRange(4, 8);
      expect(openMouseContext(search).defaultPrevented).toBe(true);
      await flush();
      finishWrite();
      await flush();
      expect(search.value).toBe('old text');
      expect(document.querySelector('[data-menu-id="cut"]')).not.toBeNull();
    } finally {
      wrapper.unmount();
    }
  });

  it('opens the QR code share dialog when share is selected', async () => {
    const wrapper = mount(SiteContextMenu, {
      attachTo: document.body,
      slots: {
        default:
          '<div id="content-area"><a id="resource-link" href="https://example.com/test-resource">Link to resource</a></div>',
      },
      global: {
        plugins: [router, i18n],
      },
    });

    try {
      const area = document.querySelector<HTMLElement>('#content-area')!;
      const event = new KeyboardEvent('keydown', {
        key: 'F10',
        shiftKey: true,
        bubbles: true,
        cancelable: true,
      });
      area.dispatchEvent(event);
      await flush();

      const shareBtn = document.querySelector<HTMLButtonElement>('[data-menu-id="share"]');
      expect(shareBtn).not.toBeNull();
      shareBtn?.click();
      await nextTick();
      const dialog = document.querySelector('[role="dialog"]');
      expect(dialog).not.toBeNull();

      // The dialog opens before Vue finishes loading the QR encoder and its component.
      await vi.dynamicImportSettled();
      await flush();
      const qrSvg = dialog?.querySelector('.share-dialog__qr-container svg[role="img"]');
      expect(qrSvg).not.toBeNull();
      expect(qrSvg?.getAttribute('aria-label')).toBe(i18n.global.t('menus.qrLabel'));
      expect(qrSvg?.querySelector('path')?.getAttribute('d')).toBeTruthy();
      const download = dialog?.querySelector<HTMLButtonElement>(
        `button[aria-label="${i18n.global.t('menus.downloadQr')}"]`,
      );
      expect(download?.disabled).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });
});
