import { mkdirSync, writeFileSync } from 'node:fs';
import { launchBrowser, mockSignedInCommercialUi, stableScreenshot } from './e2e-support.mjs';

const base = process.env.BASE_URL ?? 'http://127.0.0.1:5173';
const artifacts = process.env.PLATFORM_VERIFY_OUTPUT ?? 'screenshots';
const browser = await launchBrowser();
const errors = [];
const checks = [];
const check = (value, message) => { if (!value) throw new Error(message); checks.push(message); };
mkdirSync(artifacts, { recursive: true });
function observe(page) {
  page.on('pageerror', error => errors.push(error.message));
  page.on('console', message => { if (message.type() === 'error') errors.push(message.text()); });
}
try {
  const context = await browser.newContext({ viewport: { width: 1440, height: 1100 } });
  await mockSignedInCommercialUi(context);
  await context.addInitScript(() => { localStorage.setItem('platform.locale', 'en'); localStorage.setItem('platform.theme', 'light'); });
  const page = await context.newPage(); observe(page);
  await page.goto(`${base}/__dev/components`, { waitUntil: 'networkidle' });
  const dialogOpener = page.locator('#demo-dialog-open');
  const dialogLayer = page.locator('.app-dialog');
  const traceBackdrop = () => page.evaluate(() => {
    const frames = [];
    const capture = (layer, shade) => {
      frames.push({
        layer: Number(getComputedStyle(layer).opacity),
        blur: parseFloat(getComputedStyle(layer, '::before').backdropFilter.slice(5)),
        shade: Number(getComputedStyle(shade).opacity),
      });
    };
    const captureMidpoint = (layer) => {
      const shade = layer.querySelector('.app-dialog__shade');
      const animations = layer.getAnimations({ subtree: true });
      const blur = animations.find(animation =>
        animation.transitionProperty === 'backdrop-filter' && animation.effect.pseudoElement === '::before');
      const tint = animations.find(animation =>
        animation.transitionProperty === 'opacity' && animation.effect.target === shade);
      if (!blur || !tint) return;

      // Chromium can skip the intermediate rendered frames under load. Also
      // sample the real CSS transitions at a shared document timeline instant.
      const rootOpacity = animations.find(animation =>
        animation.transitionProperty === 'opacity' && animation.effect.target === layer);
      const sampled = [blur, tint, rootOpacity].filter(Boolean);
      const elapsed = sampled.map(animation => animation.currentTime);
      const now = document.timeline.currentTime;
      const { delay, duration } = tint.effect.getTiming();
      const midpoint = (tint.startTime ?? now) + delay + duration / 2;
      try {
        for (const animation of sampled) {
          animation.currentTime = midpoint - (animation.startTime ?? now);
        }
        capture(layer, shade);
      } finally {
        sampled.forEach((animation, index) => { animation.currentTime = elapsed[index]; });
      }
    };
    // Read the transitions in the microtask that applies Vue's target class.
    // Under load, transitionrun can arrive after the last rendered frame.
    const observer = new MutationObserver(records => {
      const layer = records.find(({ target }) =>
        target.matches('.app-dialog:is(.dialog-enter-to, .dialog-leave-to)'))?.target;
      if (layer) captureMidpoint(layer);
    });
    observer.observe(document.body, { subtree: true, attributeFilter: ['class'] });
    window.__readDialogBackdrop = () => {
      cancelAnimationFrame(frame);
      observer.disconnect();
      return frames;
    };
    const sample = () => {
      const layer = document.querySelector('.app-dialog');
      if (layer) capture(layer, layer.querySelector('.app-dialog__shade'));
      frame = requestAnimationFrame(sample);
    };
    let frame = requestAnimationFrame(sample);
  });
  const checkBackdrop = async phase => {
    const frames = await page.evaluate(() => window.__readDialogBackdrop());
    check(frames.length > 0 && frames.every(frame => frame.layer === 1),
      `Dialog ${phase} keeps the blur outside any fading ancestor`);
    check(frames.some(({ blur, shade }) => shade > .02 && shade < .98 && Math.abs(blur / 6 - shade) < .02),
      `Dialog ${phase} transitions blur and shade together through intermediate values`);
  };
  await dialogOpener.scrollIntoViewIfNeeded();
  await traceBackdrop();
  await dialogOpener.click();
  await dialogLayer.waitFor();
  await dialogLayer.and(page.locator('.dialog-enter-active')).waitFor({ state: 'detached' });
  await checkBackdrop('entry');
  check(await dialogLayer.locator('.app-dialog__panel').evaluate(el => getComputedStyle(el).boxShadow === 'none'), 'Dialog panels have no shadow');
  await traceBackdrop();
  await dialogLayer.getByRole('button', { name: 'Close', exact: true }).click();
  await dialogLayer.waitFor({ state: 'detached' });
  await checkBackdrop('exit');
  check(await dialogOpener.evaluate(button => button === document.activeElement), 'Dialog animation preserves focus restoration');
  const demoGrid = page.locator('.components-view__grid');
  const desktopTable = page.locator('#demo-adaptive-list');
  check(await desktopTable.getByRole('table').count() === 1 && await desktopTable.getByRole('list').count() === 0,
    'The desktop layout mounts a table without duplicating the mobile rows');
  check(await desktopTable.locator('.app-table-frame').evaluate(frame => {
    const style = getComputedStyle(frame);
    return parseFloat(style.borderTopWidth) > 0 && parseFloat(style.borderTopLeftRadius) > 0 &&
      ['auto', 'hidden'].includes(style.overflowX) && style.overflowY === 'auto';
  }), 'The table scroll container clips cell backgrounds inside its rounded frame');
  check(await desktopTable.locator('.app-data-table__toolbar').evaluate(toolbar => {
    const search = toolbar.querySelector('.app-input__control').getBoundingClientRect();
    const filter = toolbar.querySelector('#demo-table-filter').getBoundingClientRect();
    const create = toolbar.querySelector('.app-toolbar__actions button:last-child').getBoundingClientRect();
    const width = toolbar.getBoundingClientRect();
    return search.width > 0 && Math.abs(search.left - width.left) < 1
      && !toolbar.querySelector('.app-pagination, .app-toolbar__navigation')
      && [filter, create].every(control => Math.abs(search.top - control.top) < 1 &&
        Math.abs(search.height - control.height) < 1 && control.right <= width.right + 1)
      && search.right <= filter.left && filter.right <= create.left;
  }), 'Search, filters and creation align in one row without redundant single-page controls');
  await desktopTable.getByRole('button', { name: 'Select', exact: true }).click();
  const selection = desktopTable.getByRole('checkbox', { name: 'Select “English”', exact: true });
  await selection.check();
  await desktopTable.getByRole('button', { name: /^Bulk actions/ }).waitFor();
  check(await desktopTable.getByRole('columnheader').count() === 3,
    'Selection opens the checkbox column and shows bulk actions in the shared toolbar');
  await selection.press('Escape');
  await selection.waitFor({ state: 'detached' });
  check(await desktopTable.getByRole('button', { name: 'Select', exact: true })
    .evaluate(button => document.activeElement === button), 'Leaving table selection restores keyboard focus');
  const englishRow = desktopTable.locator('[data-row-key="en"]');
  const desktopActions = englishRow.getByRole('button', { name: 'Actions for English' });
  check(await desktopActions.count() === 1 && await desktopActions.evaluate(
    button => button.getBoundingClientRect().width < 36) &&
    await desktopTable.getByRole('columnheader').count() === 2,
  'Desktop shows one compact menu button without an actions column');
  const rowMenu = page.getByRole('menu', { name: 'Actions', exact: true });
  await englishRow.getByRole('cell').first().click({ button: 'right' });
  check(await rowMenu.evaluate(menu => !menu.closest('[role="dialog"]')),
    'Desktop row actions remain an anchored menu');
  await rowMenu.getByRole('menuitem', { name: 'Edit', exact: true }).click();
  const desktopEditor = page.getByRole('dialog', { name: 'Edit language' });
  await desktopEditor.getByRole('textbox', { name: 'Language' }).fill('English UK');
  await desktopEditor.getByRole('button', { name: 'Save', exact: true }).click();
  await desktopEditor.waitFor({ state: 'hidden' });
  check((await desktopTable.locator('[data-row-key="en"]').innerText()).includes('English UK'),
    'The desktop action updates the demo row without changing its identity');
  await englishRow.getByRole('button', { name: 'Actions for English UK' }).click();
  await rowMenu.getByRole('menuitem', { name: 'Delete', exact: true }).click();
  const desktopDelete = page.getByRole('dialog', { name: 'Delete “English UK”' });
  await desktopDelete.getByRole('button', { name: 'Cancel', exact: true }).click();
  await desktopDelete.waitFor({ state: 'hidden' });
  check(await desktopTable.locator('[data-row-key="en"]').isVisible(), 'Cancelling deletion keeps the record');
  const tableSearch = desktopTable.getByRole('searchbox', { name: 'Search table' });
  await tableSearch.fill('english en');
  check(await desktopTable.locator('tbody tr').count() === 1 && await englishRow.isVisible(), 'Local search matches names and codes together');
  await tableSearch.fill('missing match');
  check(await desktopTable.getByText('Nothing found', { exact: true }).isVisible(), 'An unmatched search has an empty state');
  await desktopTable.getByRole('button', { name: 'Clear', exact: true }).last().click();
  check(await desktopTable.locator('tbody tr').count() === 3, 'Clearing restores all rows');
  await englishRow.getByRole('button', { name: 'Actions for English UK' }).press('Control+c');
  await desktopTable.locator('[data-row-key="de"] button').press('Control+v');
  check(await desktopTable.locator('tbody tr').count() === 4 &&
    await desktopTable.locator('[data-row-key="new-language-1"]').isVisible(), 'Copy/paste adds a row with a new identity');
  await desktopTable.locator('[data-row-key="ru"] button').press('Control+x');
  await desktopTable.locator('[data-row-key="de"] button').press('Control+v');
  check(await desktopTable.locator('tbody tr').count() === 4 &&
    await desktopTable.locator('[data-row-key="de"] + [data-row-key="ru"]').count() === 1,
  'Cut/paste moves the original identity without adding a row');
  await englishRow.getByRole('button', { name: 'Actions for English UK' }).click();
  const duplicateAction = rowMenu.getByRole('menuitem', { name: 'Duplicate row', exact: true });
  const shortcutTip = page.getByRole('tooltip').filter({ hasText: /^(?:Ctrl\+Shift\+D|Shift\+⌘\+D)$/ });
  await duplicateAction.evaluate(item => item.addEventListener('pointerenter', () => {
    item.dataset.shortcutHover = String(performance.now());
  }, { once: true }));
  await duplicateAction.hover();
  check(!await shortcutTip.isVisible(), 'Row shortcut does not appear immediately on hover');
  await shortcutTip.waitFor();
  check(await duplicateAction.evaluate(item => performance.now() - Number(item.dataset.shortcutHover) >= 490),
    'The shortcut tooltip is delayed by half a second');
  await duplicateAction.click();
  await shortcutTip.waitFor({ state: 'detached' });
  check(await desktopTable.locator('[data-row-key="en"] + [data-row-key="new-language-2"]').count() === 1,
    'Duplicating inserts a new record directly below the source');
  await desktopTable.getByRole('button', { name: 'Create', exact: true }).click();
  const createLanguage = page.getByRole('dialog', { name: 'Create', exact: true });
  await createLanguage.getByRole('textbox', { name: 'Language' }).fill('Italiano');
  await createLanguage.getByRole('textbox', { name: 'Code' }).fill('it');
  await createLanguage.getByRole('button', { name: 'Save', exact: true }).click();
  await createLanguage.waitFor({ state: 'hidden' });
  check(await desktopTable.getByRole('row').filter({ hasText: 'Italiano' }).count() === 1,
    'The desktop toolbar creates a record through the same editor as the row action');
  check(await demoGrid.evaluate(grid => {
    const table = document.getElementById('demo-adaptive-list');
    return Boolean(table?.compareDocumentPosition(grid) & Node.DOCUMENT_POSITION_FOLLOWING)
      && grid.querySelector('#demo-context')?.parentElement === grid
      && Boolean(grid.querySelector('#demo-dialog-open'));
  }), 'The table precedes the grid, and the context and dialog demos are packed inside it');
  await page.locator('#demo-form-name').focus();
  const coveredColumns = new Set();
  for (const width of [1920, 1500, 1260, 975, 760, 320, 1920]) {
    await page.setViewportSize({ width, height: 1100 });
    const layout = await demoGrid.evaluate(async (grid) => {
      // Allow the browser one rendering cycle to deliver ResizeObserver entries.
      await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
      const rects = [...grid.children].map(child => child.getBoundingClientRect());
      const firstRow = rects.filter(rect => Math.abs(rect.top - rects[0].top) < 1);
      const colGap = parseFloat(getComputedStyle(grid).columnGap);
      // Cards occupy the available workspace width after the shared sidebar.
      const expectedColumns = Math.max(1, Math.min(5, Math.floor((grid.clientWidth + colGap) / (272 + colGap))));
      const overlap = rects.some((a, i) => rects.slice(i + 1).some(b =>
        a.left < b.right - 1 && b.left < a.right - 1 && a.top < b.bottom - 1 && b.top < a.bottom - 1
      ));
      const earliestFree = Math.min(...firstRow.map(rect => rect.bottom)) + colGap;
      return {
        columns: firstRow.length,
        expectedColumns,
        overlap,
        fillsGap: Math.abs(rects[expectedColumns].top - earliestFree) < 4.1,
        ordered: rects.every((rect, index) => index === 0 || rect.top > rects[index - 1].top
          || (rect.top === rects[index - 1].top && rect.left > rects[index - 1].left)),
        focus: document.activeElement.id,
        overflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
      };
    });
    coveredColumns.add(layout.columns);
    check(layout.columns === layout.expectedColumns && layout.fillsGap && !layout.overlap && layout.ordered && !layout.overflow
      && layout.focus === 'demo-form-name', `Packed cards settle on resize at ${width}px without overlap or losing focus: ${JSON.stringify(layout)}`);
  }
  check([1, 2, 3, 4, 5].every(columns => coveredColumns.has(columns)), 'Packed cards exercise every supported column count');
  await page.setViewportSize({ width: 1440, height: 1100 });
  const all = page.locator('#demo-check-all');
  check(await all.evaluate(input => input.indeterminate), 'Native mixed checkbox state');
  await page.getByText('Select all', { exact: true }).click();
  check(await page.locator('#demo-check-first').isChecked() && await page.locator('#demo-check-second').isChecked(), 'Whole label selects both children');
  await all.focus(); await page.keyboard.press('Space');
  check(!await page.locator('#demo-check-first').isChecked() && !await page.locator('#demo-check-second').isChecked(), 'Keyboard Space clears the group');
  await page.getByText('First option', { exact: true }).click();
  check(await all.evaluate(input => input.indeterminate), 'Partial selection restores native mixed state');
  check(await page.locator('#demo-check-disabled').isDisabled() && await page.locator('#demo-switch-disabled').isDisabled(), 'Disabled controls remain native and unfocusable');
  const toggle = page.locator('#demo-switch');
  await toggle.focus(); await page.keyboard.press('Space');
  check(!await toggle.isChecked(), 'Switch works with keyboard Space');
  await page.getByText('Example switch', { exact: true }).click();
  check(await toggle.isChecked(), 'Switch works from its full label');
  const numbers = page.locator('#demo-number-controls');
  const count = numbers.getByRole('spinbutton', { name: 'Quantity' });
  const minus = numbers.getByRole('button', { name: 'Decrease Quantity' });
  const plus = numbers.getByRole('button', { name: 'Increase Quantity' });
  await minus.click();
  check(await count.inputValue() === '0' && await minus.isDisabled(), 'The counter stops at its lower bound');
  await count.press('ArrowUp');
  check(await count.inputValue() === '1', 'Native numeric arrow keys still work');
  await count.fill('9');
  await plus.press('Enter');
  check(await count.inputValue() === '10' && await plus.isDisabled(), 'Keyboard buttons step to the upper bound');
  const decimal = numbers.getByRole('spinbutton', { name: 'Decimal value' });
  await numbers.getByRole('button', { name: 'Increase Decimal value' }).click();
  check(await decimal.inputValue() === '0.75', 'Fractional steps preserve numeric precision');
  await numbers.getByRole('button', { name: 'Increase Stepped slider' }).click();
  check(await numbers.getByRole('slider').inputValue() === '60', 'The slider uses the same step buttons');
  const nativeForm = page.locator('#demo-native-form');
  const formName = page.locator('#demo-form-name');
  check(await formName.evaluate(el => el.maxLength === 120), 'Name entry has a contextual character limit');
  await formName.fill('Ж'.repeat(160));
  check(await formName.inputValue() === 'Ж'.repeat(120), 'Long edits respect maxlength');
  check(await nativeForm.evaluate(form => {
    const box = form.getBoundingClientRect();
    return Array.from(form.children).every(child => child.getBoundingClientRect().right <= box.right + 1)
      && form.querySelector('output').scrollWidth <= form.querySelector('output').clientWidth;
  }), 'An unbroken value neither widens the form nor overflows its live summary');
  await formName.fill('Audit');
  const formData = await nativeForm.evaluate(form => Object.fromEntries(new FormData(form).entries()));
  check(formData.username === 'Audit' && formData.updates === 'on', 'Native form attributes and values stay on the real controls');
  await page.locator('#demo-form-reset').click();
  await page.waitForFunction(() => document.querySelector('#demo-form-model')?.textContent?.includes('—'));
  check(await formName.inputValue() === '' && !await page.locator('#demo-form-updates').isChecked(), 'Native reset restores the control state');
  const restored = (await page.locator('#demo-form-model').textContent())?.replace(/\s+/g, ' ').trim() ?? '';
  check(restored.includes('—') && restored.endsWith('Disabled'), `Native reset restores the Vue state: ${restored}`);
  await formName.fill('Audit');
  await page.locator('#demo-form-updates').check();
  await page.evaluate(() => {
    const form = document.querySelector('#demo-native-form');
    form?.addEventListener('reset', event => event.preventDefault(), { once: true });
  });
  await page.locator('#demo-form-reset').click();
  await page.waitForTimeout(100);
  check(await formName.inputValue() === 'Audit' && await page.locator('#demo-form-updates').isChecked(), 'Canceled native reset leaves the control state unchanged');
  const canceled = (await page.locator('#demo-form-model').textContent())?.replace(/\s+/g, ' ').trim() ?? '';
  check(canceled.includes('Audit') && canceled.endsWith('Enabled'), `Canceled native reset leaves the Vue state unchanged: ${canceled}`);
  await page.locator('#demo-form-reset').click();
  await page.waitForFunction(() => document.querySelector('#demo-form-name')?.value === '');
  check(await formName.inputValue() === '' && !await page.locator('#demo-form-updates').isChecked(), 'A later native reset still works');
  const sortable = page.locator('#demo-sortable');
  await sortable.waitFor();
  const sortableBefore = await sortable.locator('.sortable__label').allTextContents();
  await sortable.locator('.sortable__handle').first().focus();
  await page.keyboard.press('Alt+ArrowDown');
  await page.waitForTimeout(100);
  const sortableAfter = await sortable.locator('.sortable__label').allTextContents();
  check(sortableAfter[0] === sortableBefore[1] && sortableAfter[1] === sortableBefore[0], 'Sortable list reorders with Alt+ArrowDown');
  check(await page.evaluate(() => getComputedStyle(document.querySelector('label')).userSelect) === 'none', 'Labels are protected from text selection');

  // Keep the pointer stationary near the edge while off-screen rows scroll into view.
  await sortable.evaluate((element) => {
    element.style.maxHeight = '126px';
    element.style.overflowY = 'auto';
  });
  await sortable.scrollIntoViewIfNeeded();
  const firstHandle = await sortable.locator('.sortable__handle').first().boundingBox();
  const listBox = await sortable.boundingBox();
  await page.mouse.move(firstHandle.x + firstHandle.width / 2, firstHandle.y + firstHandle.height / 2);
  await page.mouse.down();
  await page.mouse.move(firstHandle.x + firstHandle.width / 2, listBox.y + listBox.height - 5);
  await page.waitForFunction(() => document.querySelector('#demo-sortable').scrollTop > 65);
  await page.mouse.up();
  const dragged = await sortable.locator('.sortable__label').allTextContents();
  check(dragged.indexOf(sortableAfter[0]) > 2, 'Dragging to a hidden row scrolls the list and uses the new position');
  await sortable.evaluate((element) => { element.style.maxHeight = ''; element.style.overflowY = ''; });

  const oldViewport = page.viewportSize();
  await page.setViewportSize({ width: oldViewport.width, height: 460 });
  await sortable.evaluate(async (element) => {
    const card = element.closest('.app-card');
    card.style.paddingBlockStart = '320px';
    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    const first = element.querySelector('.sortable__handle').getBoundingClientRect();
    element.closest('[data-app-scroll]').scrollBy({ top: first.top - (innerHeight - 96), behavior: 'instant' });
  });
  const pageDragHandle = sortable.locator('.sortable__handle').first();
  await pageDragHandle.hover();
  const pageHandle = await pageDragHandle.boundingBox();
  const scrollBefore = await page.locator('[data-app-scroll]').evaluate(scroll => scroll.scrollTop);
  const heightBefore = await page.locator('[data-app-scroll]').evaluate(scroll => scroll.scrollHeight);
  await page.mouse.down();
  await page.locator('.sortable__ghost').waitFor();
  await page.mouse.move(pageHandle.x + pageHandle.width / 2, 452);
  await page.waitForFunction(start => document.querySelector('[data-app-scroll]').scrollTop > start + 100, scrollBefore);
  await page.waitForFunction(() => {
    const scroll = document.querySelector('[data-app-scroll]');
    return scroll.scrollHeight - scroll.clientHeight - scroll.scrollTop < 2;
  });
  check(await page.locator('[data-app-scroll]').evaluate(scroll => scroll.scrollHeight) === heightBefore,
    'Dragging below the viewport never adds scrollable page height');
  const dragGeometry = await sortable.evaluate(el => ({
    ghost: Boolean(document.querySelector('.sortable__ghost')),
    over: [...el.children].findIndex(row => row.classList.contains('sortable__item--over')),
    handle: Math.round(el.querySelector('.sortable__handle').getBoundingClientRect().top),
    bottom: Math.round(el.getBoundingClientRect().bottom),
  }));
  await page.mouse.up();
  const afterPageDrag = await sortable.locator('.sortable__label').allTextContents();
  check(afterPageDrag.indexOf(dragged[0]) > 2,
    `Dragging also scrolls the page when the list has no scroll container (${JSON.stringify({ dragGeometry, dragged, afterPageDrag })})`);
  await sortable.evaluate(element => { element.closest('.app-card').style.paddingBlockStart = ''; });
  await page.setViewportSize(oldViewport);
  const handle = sortable.locator('.sortable__handle').first();
  await handle.scrollIntoViewIfNeeded();
  const handleBox = await handle.boundingBox();
  await handle.evaluate(el => el.addEventListener('pointerdown', ev => { el.dataset.testPointerId = ev.pointerId; }, { once: true }));
  await page.mouse.move(handleBox.x + handleBox.width / 2, handleBox.y + handleBox.height / 2);
  await page.mouse.down();
  const ghost = page.locator('.sortable__ghost');
  await ghost.waitFor();
  const orderBeforeCancel = await sortable.locator('.sortable__label').allTextContents();
  await page.evaluate(() => window.dispatchEvent(new Event('blur')));
  await ghost.waitFor({ state: 'detached' });
  await page.mouse.up();
  check(JSON.stringify(await sortable.locator('.sortable__label').allTextContents()) === JSON.stringify(orderBeforeCancel),
    'Losing focus releases capture without reordering');
  await handle.evaluate(el => el.addEventListener('pointerdown', ev => { el.dataset.testPointerId = ev.pointerId; }, { once: true }));
  await page.mouse.down();
  await ghost.waitFor();
  await handle.evaluate(el => window.dispatchEvent(new PointerEvent('pointermove', {
    pointerId: Number(el.dataset.testPointerId), pointerType: 'mouse', buttons: 0,
  })));
  await ghost.waitFor({ state: 'detached' });
  await page.mouse.up();
  check(JSON.stringify(await sortable.locator('.sortable__label').allTextContents()) === JSON.stringify(orderBeforeCancel),
    'An unpressed pointer returning after a missed mouseup releases capture');

  const softButton = page.locator('#demo-soft-button');
  check(await softButton.evaluate(el => el.classList.contains('app-button--soft')), 'Soft button variant is owned by AppButton');
  check(await page.locator('#demo-xs-button').evaluate(el => el.classList.contains('app-button--xs')), 'Compact button size is a typed AppButton variant');
  const linkedButton = page.locator('#demo-link-button');
  check(await linkedButton.evaluate(el => el.tagName === 'A' && el.getAttribute('href') === '/settings' && !el.hasAttribute('type')), 'Linked action renders a real anchor with its href');
  await page.locator('#demo-xs-button').focus();
  await page.keyboard.press('Tab');
  check(await page.evaluate(() => document.activeElement?.id === 'demo-link-button'), 'Keyboard Tab reaches the linked action');
  check(await linkedButton.evaluate(el => getComputedStyle(el).outlineStyle !== 'none'), 'Linked action keeps a visible keyboard focus ring');
  const linkedIcon = page.locator('#demo-icon-link');
  check(await linkedIcon.evaluate(el => el.tagName === 'A' && el.getAttribute('href') === '/settings' && el.getAttribute('aria-label') === 'Open settings'), 'Icon action supports links and keeps its accessible label');
  check(await page.locator('#demo-article-card').evaluate(el => el.tagName === 'ARTICLE' && el.classList.contains('app-card')), 'AppCard keeps semantic article markup');
  check(await page.locator('#demo-multiline').evaluate(el => el.tagName === 'TEXTAREA'), 'Multiline field renders a native textarea');
  const note = page.locator('#demo-multiline');
  check(await note.evaluate(el => el.maxLength === 4000), 'Notes use their own character limit');
  await note.fill(Array.from({ length: 20 }, (_, index) => `Line ${index + 1}`).join('\n'));
  await note.evaluate(el => { el.scrollTop = 7; });
  await page.waitForFunction(() => {
    const note = document.getElementById('demo-multiline');
    const grid = note?.parentElement?.querySelector('.app-input__rules-grid');
    return grid?.children.length > 1 && grid.style.getPropertyValue('--app-input-rule-offset') === '-7px';
  });
  check(true, 'Faint rules follow the actual textarea line height and scroll position');
  check(await page.locator('label[for="demo-multiline"]').count() === 1, 'Multiline field keeps its label association');
  check(await page.locator('#demo-article-card .app-badge').count() === 6, 'Badge variants are rendered by the shared AppBadge owner');
  const control = page.locator('label[for="demo-switch"] .app-switch__control');
  await control.evaluate(el => el.scrollIntoView({ block: 'center', behavior: 'instant' }));
  const thumb = page.locator('#demo-switch + .app-switch__track .app-switch__thumb');
  const restingWidth = await thumb.evaluate(el => parseFloat(getComputedStyle(el).width));
  const point = await control.boundingBox();
  await page.mouse.move(point.x + point.width / 2, point.y + point.height / 2); await page.mouse.down();
  await page.waitForFunction(resting => parseFloat(getComputedStyle(document.querySelector('#demo-switch + .app-switch__track .app-switch__thumb')).width) > resting, restingWidth);
  check(true, 'Switch thumb expands during a real press');
  await page.mouse.up();
  await stableScreenshot(page, `${artifacts}/controls-desktop-light.png`);
  await page.goto(`${base}/settings/appearance`, { waitUntil: 'networkidle' });
  const appearance = page.locator('.appearance-view');
  await appearance.waitFor();
  check(await page.getByRole('heading', { name: 'Appearance', level: 1 }).evaluate(
    heading => Boolean(heading.closest('.visually-hidden')),
  ), 'Appearance keeps its accessible heading without a visible duplicate title');
  check(
    await appearance.locator('button[aria-expanded="false"][aria-controls^="disclosure-"]').count() === 4 &&
    await appearance.getByRole('slider').count() === 0,
    'All appearance slider groups start collapsed and outside the accessibility tree',
  );
  check(await page.getByRole('complementary', { name: 'Live preview' }).count() === 0,
    'Appearance has no preview panel');
  const sizingTrigger = page.locator('#appearance-sizing-controls > button');
  await sizingTrigger.focus();
  await page.keyboard.press('Enter');
  const density = page.locator('fieldset').filter({ has: page.locator('input[name="appearance-density"]') });
  const indicator = density.locator('.app-radio-group__indicator');
  check(await indicator.evaluate(element => {
    const properties = getComputedStyle(element).transitionProperty.split(',').map(property => property.trim());
    return properties.includes('transform') && !properties.some(property => /^(all|left|right|inset|width|inline-size)/.test(property));
  }), 'The sliding indicator does not animate layout properties');
  const start = await indicator.evaluate(element => {
    window.__segmentFrames = [];
    const read = () => element.getBoundingClientRect().left - element.parentElement.getBoundingClientRect().left;
    const initial = read();
    const until = performance.now() + 650;
    const sample = () => {
      window.__segmentFrames.push(read());
      if (performance.now() < until) requestAnimationFrame(sample);
    };
    requestAnimationFrame(sample);
    return initial;
  });
  await density.locator('input[value="comfortable"]').press('ArrowRight');
  const spacious = density.locator('input[value="spacious"]');
  check(await spacious.isChecked(), 'The segmented switch keeps native keyboard radio behavior');
  await page.waitForFunction(() => {
    const option = document.querySelector('input[name="appearance-density"]:checked').closest('label');
    const indicator = option.parentElement.querySelector('.app-radio-group__indicator');
    return Math.abs(indicator.getBoundingClientRect().left - option.getBoundingClientRect().left) < .5;
  });
  const end = await indicator.evaluate(element => element.getBoundingClientRect().left - element.parentElement.getBoundingClientRect().left);
  check((await page.evaluate(() => window.__segmentFrames)).some(x => x > start + 1 && x < end - 1),
    'The selected segment slides through intermediate positions');
  await spacious.press('ArrowLeft');
  const rounding = page.locator('#appearance-radius-scale');
  await rounding.waitFor();
  await rounding.press('Home');
  await page.waitForFunction(() => [...document.querySelectorAll('.app-radio-group__indicator, #appearance-accent-picker')]
    .every(node => getComputedStyle(node).borderTopLeftRadius === '0px'));
  check(await rounding.inputValue() === '0', 'The visible rounding slider controls both the segment and the color-button corners');
  await page.locator('.app-range:has(#appearance-radius-scale) .app-range__heading button').click();
  check(await page.locator('input[name="appearance-color-mode"][value="default"]').count() === 0, 'Standard palette is not repeated as a mode');
  const rawColor = page.locator('#appearance-accent-hex');
  await rawColor.fill('hsl(210 50% 40%)');
  await rawColor.press('Enter');
  check(await rawColor.inputValue() === '#336699', 'Color field accepts HSL without a format switch');
  const paletteMode = page.locator('.appearance-color-mode');
  const unifiedMode = paletteMode.locator('input[value="monochrome"]');
  await unifiedMode.focus();
  await page.waitForFunction(() => !document.getAnimations().some(animation =>
    animation instanceof CSSTransition && /^(color|background-color|border-.*-color|box-shadow)$/.test(animation.transitionProperty),
  ));
  await page.evaluate(() => {
    window.__paletteModeColors = new Set();
    document.addEventListener('transitionrun', event => {
      if (/^(color|background-color|border-.*-color|box-shadow)$/.test(event.propertyName)) {
        window.__paletteModeColors.add(event.propertyName);
      }
    }, { capture: true });
  });
  await unifiedMode.press('ArrowRight');
  const modeBackdropField = page.locator('#appearance-bg-hex');
  await modeBackdropField.waitFor();
  await page.waitForFunction(() => {
    const selected = document.querySelector('.appearance-color-mode input:checked').closest('label');
    const indicator = selected.parentElement.querySelector('.app-radio-group__indicator');
    return Math.abs(indicator.getBoundingClientRect().left - selected.getBoundingClientRect().left) < .5;
  });
  check(await page.evaluate(() => window.__paletteModeColors.size === 0),
    'Selecting a color mode applies the palette atomically while the indicator slides');
  await paletteMode.locator('input[value="custom"]').press('ArrowLeft');
  await modeBackdropField.waitFor({ state: 'detached' });
  await page.locator('#appearance-accent-picker').click();
  const picker = page.getByRole('dialog', { name: 'Accent color', exact: true });
  await picker.waitFor();
  const editorHex = picker.getByRole('textbox', { name: 'HEX', exact: true });
  check(await editorHex.inputValue() === '#336699', 'The opened color editor displays the current HEX in an editable field');
  check(await picker.getByRole('slider').count() === 3, 'Color editor exposes hue, saturation and brightness');
  await picker.locator('#appearance-accent-r').fill('17');
  await picker.locator('#appearance-accent-r').press('Tab');
  check(await rawColor.inputValue() === '#116699' && await editorHex.inputValue() === '#116699', 'RGB edits update both HEX fields');
  const plane = picker.locator('.app-color-editor__plane');
  check(await plane.locator('.app-color-editor__swatch').count() > 100
    && await picker.locator('.app-color-editor__wheel-swatch').count() === 12,
  'Picker paints flat color samples for the plane and hue positions');
  const planeBox = await plane.boundingBox();
  await page.mouse.click(planeBox.x + planeBox.width * .25, planeBox.y + planeBox.height * .7);
  check(await rawColor.inputValue() !== '#116699', 'Saturation and brightness plane updates the palette');
  const wheel = await picker.locator('.app-color-editor__wheel').boundingBox();
  const fromPlane = await rawColor.inputValue();
  await page.mouse.click(wheel.x + wheel.width * .5, wheel.y + wheel.height * .12);
  check(await rawColor.inputValue() !== fromPlane, 'The circular hue wheel updates the same palette');
  check(await editorHex.inputValue() === await rawColor.inputValue(), 'The hue wheel also refreshes the editable HEX');
  await editorHex.fill('#8fb4ff');
  await editorHex.press('Enter');
  check(await editorHex.inputValue() === '#8FB4FF' && await rawColor.inputValue() === '#8FB4FF', 'HEX entered inside the dialog updates the palette');
  check(await picker.locator('#appearance-accent-r').inputValue() === '143' && await picker.locator('#appearance-accent-g').inputValue() === '180', 'Dialog HEX updates the RGB channels');
  await page.keyboard.press('Escape');
  await picker.waitFor({ state: 'hidden' });
  await page.locator('#appearance-contrast-controls > button').click();
  const contrast = page.locator('#appearance-surface-contrast');
  const paletteLayers = () => page.evaluate(() => {
    const style = getComputedStyle(document.documentElement);
    return [style.getPropertyValue('--bg'), style.getPropertyValue('--card')];
  });
  await contrast.focus();
  await contrast.press('Home');
  const softLayers = await paletteLayers();
  await contrast.press('End');
  const strongLayers = await paletteLayers();
  check(softLayers.every((color, i) => color !== strongLayers[i]), 'Contrast changes both background and card surfaces');
  // The clipped settings stack deliberately has no shadows. Inspect a regular card
  // in another tab to verify that the persisted preference changes its actual elevation.
  const shadowPage = await context.newPage();
  try {
    await shadowPage.goto(`${base}/__dev/components`);
    const regularCard = shadowPage.locator('.components-view__grid .app-card').first();
    await regularCard.waitFor();
    const shadow = await regularCard.evaluate(el => getComputedStyle(el).boxShadow);
    await page.locator('#appearance-shadows').click();
    await page.locator('[data-menu-id="strong"]').click();
    await shadowPage.waitForFunction(original => {
      const card = document.querySelector('.components-view__grid .app-card');
      return getComputedStyle(card).boxShadow !== original;
    }, shadow);
    check(await shadowPage.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--ui-shadow-depth') === '1.4'), 'Shadow level adjusts regular card elevation, not just opacity');
  } finally {
    await shadowPage.close();
  }
  const slider = page.locator('#appearance-font-scale');
  const rangeGroup = page.locator('.app-range:has(#appearance-font-scale)');
  const movingValue = rangeGroup.locator('.app-range__value');
  const movingThumb = rangeGroup.locator('.app-range__thumb');
  const rangeValuePosition = () => movingValue.evaluate(value => {
    const box = value.getBoundingClientRect();
    const input = value.closest('.app-range').querySelector('input[type="range"]');
    const rail = input.getBoundingClientRect();
    // The density token can be a calc() expression. Measure the unscaled layout box.
    const thumbElement = value.parentElement.querySelector('.app-range__thumb');
    const thumb = parseFloat(getComputedStyle(thumbElement).inlineSize);
    const fraction = (input.valueAsNumber - Number(input.min)) / (Number(input.max) - Number(input.min));
    const handle = thumbElement.getBoundingClientRect();
    return {
      x: (box.left + box.right) / 2,
      handleX: (handle.left + handle.right) / 2,
      thumbX: rail.left + thumb / 2 + (rail.width - thumb) * fraction,
    };
  });
  await slider.scrollIntoViewIfNeeded();
  const box = await slider.boundingBox();
  await movingValue.waitFor({ state: 'hidden' });
  await page.mouse.move(box.x + 12 + (box.width - 24) * .2, box.y + box.height / 2);
  await movingValue.waitFor();
  const idleValue = await rangeValuePosition();
  await page.waitForFunction(() => Number(getComputedStyle(document.querySelector('.app-range:has(#appearance-font-scale) .app-range__thumb')).scale) > 1.1);
  check(Math.abs(idleValue.x - idleValue.thumbX) < 1 && Math.abs(idleValue.handleX - idleValue.thumbX) < 1,
    'Hover grows the thumb and shows the value directly above it without shifting its center');
  await page.mouse.down();
  await page.mouse.move(box.x + 12 + (box.width - 24) * .7, box.y + box.height / 2, { steps: 12 });
  check(await slider.evaluate(input => Number(input.value) >= 1.2), 'Native slider follows real pointer dragging');
  check(await slider.evaluate(input => input.closest('.app-range').classList.contains('app-range--pressed')), 'Native slider enters its editing state during press');
  check(await movingThumb.evaluate(thumb => {
    const style = getComputedStyle(thumb);
    return style.inlineSize === '16px' && style.blockSize === '16px';
  }), 'Pressed slider keeps its compact geometry');
  const draggedValue = await rangeValuePosition();
  await page.waitForFunction(() => Number(getComputedStyle(document.querySelector('.app-range:has(#appearance-font-scale) .app-range__thumb')).scale) > 1.2);
  check(await movingThumb.evaluate(el => getComputedStyle(el).transitionProperty
    .split(', ').filter(property => !['background-color', 'color', 'border-color', 'box-shadow'].includes(property))
    .join(', ') === 'scale'), 'Thumb geometry animates only scale');
  check(draggedValue.x > idleValue.x && Math.abs(draggedValue.x - draggedValue.thumbX) < 1
    && Math.abs(draggedValue.handleX - draggedValue.thumbX) < 1
    && await movingValue.textContent() === await slider.getAttribute('aria-valuetext'),
    'The displayed value follows the thumb during dragging and matches its accessible value');
  await rangeGroup.scrollIntoViewIfNeeded();
  await rangeGroup.screenshot({ path: `${artifacts}/controls-slider-pressed.png`, animations: 'disabled' });
  // Releasing outside the range must still finish the edit through native pointer capture.
  await page.mouse.move(box.x + box.width + 50, box.y - 40); await page.mouse.up();
  check(!await page.locator('.app-range--pressed').count(), 'Release outside slider clears pressed state');
  await movingValue.waitFor({ state: 'hidden' });
  await page.locator('#appearance-preset-default').click();
  check(await slider.inputValue() === '1', 'Default preset restores a completed drag');
  await slider.focus(); await page.keyboard.press('End');
  check(await slider.inputValue() === '1.4', 'Keyboard End reaches the range maximum');
  await movingValue.waitFor();
  check(await movingValue.textContent() === '140%', 'Keyboard focus shows the current value at the end of the track');
  await page.keyboard.press('Home');
  check(await slider.inputValue() === '0.9', 'Keyboard Home reaches the range minimum');
  await page.locator('#appearance-preset-default').click();
  await page.locator('#appearance-motion-controls > button').click();
  await page.locator('#appearance-animations').uncheck();
  check(await page.locator('#appearance-speed').isDisabled(), 'Animation switch disables dependent settings');
  await page.reload({ waitUntil: 'networkidle' });
  check(!await page.locator('#appearance-animations').isChecked(), 'Switch setting survives a reload');
  check(await appearance.getByRole('slider').count() === 0, 'Slider groups are collapsed again after reloading');
  await page.locator('#appearance-animations').check();
  await page.emulateMedia({ reducedMotion: 'reduce' });
  check(await page.locator('.app-switch__thumb').first().evaluate(element => getComputedStyle(element).transitionDuration.split(',').every(value => parseFloat(value) === 0)), 'Reduced motion removes switch transitions');
  await page.locator('#appearance-motion-controls > button').click();
  check(await page.locator('#appearance-speed').isDisabled(), 'OS reduced motion keeps dependent settings disabled');
  await page.locator('#appearance-motion-controls > button').click();
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  await page.screenshot({ path: `${artifacts}/controls-settings-light.png`, fullPage: true, animations: 'disabled' });
  await page.getByLabel('Dark', { exact: true }).check();
  await page.waitForFunction(() => !document.documentElement.hasAttribute('data-theme-changing'));
  await page.screenshot({ path: `${artifacts}/controls-settings-dark.png`, fullPage: true, animations: 'disabled' });
  await page.goto(`${base}/__dev/components`, { waitUntil: 'networkidle' });
  await stableScreenshot(page, `${artifacts}/controls-desktop-dark.png`);
  await context.close();

  const mobile = await browser.newContext({ viewport: { width: 393, height: 852 }, isMobile: true, hasTouch: true, deviceScaleFactor: 1 });
  await mockSignedInCommercialUi(mobile);
  await mobile.addInitScript(() => { localStorage.setItem('platform.locale', 'ru'); localStorage.setItem('platform.theme', 'dark'); });
  const touch = await mobile.newPage(); observe(touch);
  await touch.goto(`${base}/__dev/components`, { waitUntil: 'networkidle' });
  await touch.setViewportSize({ width: 320, height: 852 });
  const mobileNumbers = touch.locator('#demo-number-controls');
  const mobilePlus = mobileNumbers.getByRole('button', { name: 'Увеличить: Количество' });
  await mobilePlus.tap();
  check(await mobileNumbers.getByRole('spinbutton', { name: 'Количество' }).inputValue() === '2', 'Number steps work on touch with a localized accessible name');
  check(await mobilePlus.evaluate(button => button.offsetWidth >= 44 && button.offsetHeight >= 44), 'Step buttons keep their touch hit area');
  await touch.setViewportSize({ width: 393, height: 852 });
  const mobileRows = touch.locator('#demo-adaptive-list');
  const row = (key) => mobileRows.locator(`[data-row-key="${key}"]`);
  const mobileMore = mobileRows.getByRole('button', { name: 'Ещё действия таблицы' });
  await touch.setViewportSize({ width: 500, height: 852 });
  check(await mobileRows.locator('.app-data-table__toolbar').evaluate(toolbar => {
    const primary = toolbar.querySelector('.app-table-toolbar__primary');
    const [sort, more] = [...primary.children].slice(-2).map(control => control.getBoundingClientRect());
    return !primary.querySelector('[type="search"]') &&
      !toolbar.querySelector('#demo-table-filter').getClientRects().length &&
      Math.abs(sort.top - more.top) < 1
      && sort.right < more.left && [sort, more].every(box => Math.abs(box.width - box.height) < 1)
      && more.right <= toolbar.getBoundingClientRect().right && !toolbar.querySelector('nav');
  }), 'The compact table toolbar shows square sort and more buttons and hides the filters and pagination');
  await mobileMore.tap();
  await mobileRows.locator('#demo-table-filter').waitFor();
  await mobileRows.getByRole('button', { name: 'Создать', exact: true }).waitFor();
  await mobileMore.tap();
  await touch.getByTestId('header-search-trigger').tap();
  const mobileSearch = touch.getByRole('banner').getByRole('searchbox', { name: 'Поиск по таблице' });
  await mobileSearch.fill('english');
  check(await mobileRows.getByRole('listitem').count() === 1 && await row('en').isVisible(),
    'The single mobile search in the header filters the demo table');
  await mobileSearch.press('Escape');
  await mobileRows.getByRole('listitem').nth(2).waitFor();
  await touch.setViewportSize({ width: 393, height: 852 });
  check(await mobileRows.getByRole('table').count() === 0 && await mobileRows.getByRole('listitem').count() === 3,
    'The mobile layout renders one navigable list instead of a second table');
  check(await mobileRows.getByRole('list').evaluate(list => {
    const style = getComputedStyle(list);
    return parseFloat(style.borderStartStartRadius) > 0 && parseFloat(style.borderEndEndRadius) > 0
      && ['clip', 'auto'].includes(style.overflowY);
  }), 'The mobile table clips its rows to the same rounded scroll surface as desktop');
  const ruRow = row('ru');
  const enRow = row('en');
  await ruRow.getByRole('button', { name: 'Русский', exact: true }).tap();
  await ruRow.getByRole('region').waitFor();
  check((await ruRow.locator('dt').textContent()).trim() === 'Код'
    && (await ruRow.locator('dd').textContent()).trim() === 'ru', 'An expanded row presents the column label and value together');
  check(await ruRow.locator('.app-data-table__field').evaluate(field => {
    const label = field.querySelector('dt').getBoundingClientRect();
    const value = field.querySelector('dd').getBoundingClientRect();
    return value.top >= label.bottom - 1 && Math.abs(value.left - label.left) < 1;
  }), 'The mobile value sits below its label, not in a second column');
  await enRow.getByRole('button', { name: 'English', exact: true }).tap();
  await enRow.getByRole('region').waitFor();
  check(await ruRow.getByRole('button', { name: 'Русский', exact: true }).getAttribute('aria-expanded') === 'false',
    'Opening a second row collapses the first');
  const mobileActions = enRow.getByRole('button', { name: 'Действия для «English»' });
  check(await mobileActions.count() === 1 && !await enRow.locator('.app-data-table__row-actions').count(),
    'The mobile row has a single menu trigger and no redundant action bar');
  await mobileActions.evaluate(async (trigger) => {
    await document.fonts.ready;
    trigger.scrollIntoView({ block: 'center', behavior: 'instant' });
    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
  });
  const scrollport = touch.locator('[data-app-scroll]');
  const scrollLayout = () => scrollport.evaluate(el => [
    el.clientWidth, el.scrollTop, el.scrollHeight, el.clientHeight, getComputedStyle(el).overflowY,
    el.querySelector('#demo-adaptive-list').getBoundingClientRect().width,
  ]);
  const tapPoint = await mobileActions.evaluate(el => {
    const box = el.getBoundingClientRect();
    const point = { x: box.x + box.width / 2, y: box.y + box.height / 2 };
    if (!el.contains(document.elementFromPoint(point.x, point.y)))
      throw new Error('The mobile row actions button is not hit-testable');
    return point;
  });
  const beforeMenu = await scrollLayout();
  // Locator.tap can scroll the page on its own. Use a touch at the visible
  // control so that any movement under test comes from the app or the browser.
  await touch.touchscreen.tap(tapPoint.x, tapPoint.y);
  const actionDialog = touch.getByRole('dialog', { name: 'Действия', exact: true });
  const mobileMenu = actionDialog.getByRole('menu', { name: 'Действия', exact: true });
  await actionDialog.waitFor();
  await touch.locator('.app-dialog--centered.dialog-enter-active').waitFor({ state: 'detached' });
  const afterOpen = await scrollLayout();
  check(await mobileActions.getAttribute('aria-haspopup') === 'dialog'
    && await mobileActions.getAttribute('aria-controls') === await actionDialog.getAttribute('id')
    && await actionDialog.getAttribute('aria-describedby') === null
    && await actionDialog.getByText('English', { exact: true }).count() === 0,
    'Mobile row actions expose a labelled modal without a repeated record name');
  check(await actionDialog.evaluate(dialog => {
    const stack = dialog.parentElement.getBoundingClientRect();
    const viewport = window.visualViewport;
    return Math.abs(stack.x + stack.width / 2 - (viewport.offsetLeft + viewport.width / 2)) <= 1
      && Math.abs(stack.y + stack.height / 2 - (viewport.offsetTop + viewport.height / 2)) <= 1;
  }), 'The preview and action modal are centered together in the visual viewport');
  check(await enRow.evaluate(row => {
    const layer = document.querySelector('.app-dialog--centered');
    const preview = layer.querySelector('.app-dialog__preview');
    return preview?.inert && preview.firstElementChild !== row && row.isConnected
      && preview.textContent.trim() === row.textContent.trim()
      && preview.getBoundingClientRect().bottom < layer.querySelector('[role="dialog"]').getBoundingClientRect().top
      && !preview.querySelector('[id], [data-row-key]')
      && getComputedStyle(layer, '::before').maskImage === 'none';
  }), 'The original row stays behind the blur and its inert copy sits above the menu');
  await touch.mouse.move(5, 120);
  await touch.mouse.wheel(0, 360);
  await touch.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
  const duringMenu = await scrollLayout();
  check(beforeMenu[2] > beforeMenu[3] && beforeMenu[4] === 'auto'
    && JSON.stringify(duringMenu) === JSON.stringify(beforeMenu),
    `Opening the modal keeps the scrollbar, content width and scroll position unchanged (${JSON.stringify(beforeMenu)} → ${JSON.stringify(afterOpen)} → ${JSON.stringify(duringMenu)})`);
  for (const key of ['Tab', 'Tab', 'Shift+Tab']) {
    await touch.keyboard.press(key);
    check(await actionDialog.evaluate(dialog => dialog.contains(document.activeElement)),
      'Keyboard focus stays in the mobile action modal');
  }
  await touch.keyboard.press('Escape');
  await actionDialog.waitFor({ state: 'detached' });
  check(await mobileActions.evaluate(trigger => document.activeElement === trigger),
    'Closing mobile row actions restores focus to the row trigger');
  check(JSON.stringify(await scrollLayout()) === JSON.stringify(beforeMenu),
    'Dismissing the modal preserves the scrollport geometry');
  const touchInput = await mobile.newCDPSession(touch);
  async function longPress(control, whileHeld) {
    const point = await control.evaluate(async (element) => {
      element.scrollIntoView({ block: 'center', behavior: 'instant' });
      await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
      const { x, y, width, height } = element.getBoundingClientRect();
      const point = { x: x + width / 2, y: y + height / 2 };
      if (!element.contains(document.elementFromPoint(point.x, point.y)))
        throw new Error('The long-press control is not hit-testable');
      return point;
    });
    await touchInput.send('Input.dispatchTouchEvent', {
      type: 'touchStart', touchPoints: [point],
    });
    try {
      await new Promise(resolve => setTimeout(resolve, 650));
      await whileHeld?.();
    } finally {
      await touchInput.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    }
  }
  await longPress(enRow.getByRole('button', { name: 'English', exact: true }), () => actionDialog.waitFor());
  await actionDialog.waitFor();
  check(await enRow.getByRole('button', { name: 'English', exact: true }).getAttribute('aria-expanded') === 'true',
    'Holding a mobile disclosure opens its row menu without toggling the row');
  const editItem = mobileMenu.getByRole('menuitem', { name: 'Редактировать', exact: true });
  await longPress(editItem);
  await touchInput.detach();
  check(await actionDialog.isVisible() && await touch.getByRole('dialog').count() === 1,
    'Holding a mobile menu item leaves the same dialog open without activating the item');
  const duplicate = mobileMenu.locator('[data-menu-id="duplicate"]');
  check(await duplicate.evaluate(item => {
    const label = item.querySelector('.app-menu__label');
    const list = item.closest('ul');
    const panel = item.closest('.app-menu__panel').getBoundingClientRect();
    return !item.querySelector('kbd') && list.scrollWidth <= list.clientWidth
      && label.offsetHeight < parseFloat(getComputedStyle(label).lineHeight) * 2.5
      && panel.left >= 0 && panel.right <= innerWidth + 1;
  }), 'The Russian row menu fits its complete action labels without inline shortcuts or horizontal scrolling');
  await touch.getByRole('menu', { name: 'Действия', exact: true }).getByRole('menuitem', { name: 'Редактировать', exact: true }).tap();
  const mobileEditor = touch.getByRole('dialog', { name: 'Редактирование языка' });
  await mobileEditor.getByRole('textbox', { name: 'Код' }).fill('en-GB');
  await mobileEditor.getByRole('button', { name: 'Сохранить', exact: true }).tap();
  await mobileEditor.waitFor({ state: 'hidden' });
  check((await enRow.locator('dd').textContent()).trim() === 'en-GB', 'The mobile action updates the expanded record');
  await mobileMore.tap();
  await mobileRows.locator('#demo-table-filter').tap();
  await touch.locator('[data-menu-id="de"]').tap();
  check(await mobileRows.getByRole('listitem').count() === 1 && await row('de').isVisible(),
    'The filter dropdown selects the displayed language');
  await mobileRows.locator('#demo-table-filter').tap();
  await touch.locator('[data-menu-id="all"]').tap();
  await mobileRows.getByRole('button', { name: 'Сортировка' }).tap();
  await touch.locator('[data-menu-id="label:asc"]').tap();
  await touch.getByRole('dialog', { name: 'Сортировка', exact: true }).waitFor({ state: 'detached' });
  check(await mobileRows.getByRole('listitem').evaluateAll(items => {
    const order = items.map(item => item.dataset.rowKey);
    return order.indexOf('de') < order.indexOf('en');
  }),
    'The mobile sorting dropdown uses the same table sort');
  await mobileRows.getByRole('button', { name: 'Сортировка' }).tap();
  await touch.locator('[data-menu-id="default"]').tap();
  await touch.getByRole('dialog', { name: 'Сортировка', exact: true }).waitFor({ state: 'detached' });
  check((await mobileRows.getByRole('listitem').first().getAttribute('data-row-key')) === 'ru',
    'The default sorting option restores the original order');
  await mobileRows.locator('#demo-table-filter').tap();
  await touch.locator('[data-menu-id="de"]').tap();
  await row('de').getByRole('button', { name: 'Deutsch', exact: true }).tap();
  await row('de').getByRole('button', { name: 'Действия для «Deutsch»' }).tap();
  await touch.getByRole('menu', { name: 'Действия', exact: true }).getByRole('menuitem', { name: 'Удалить', exact: true }).tap();
  const mobileDelete = touch.getByRole('dialog', { name: 'Удалить «Deutsch»' });
  await mobileDelete.getByRole('button', { name: 'Удалить', exact: true }).tap();
  await mobileDelete.waitFor({ state: 'hidden' });
  check(await row('de').count() === 0 && await mobileRows.getByRole('listitem').count() === 2
    && await mobileRows.locator('#demo-table-filter').evaluate(filter => document.activeElement === filter),
  'Confirming deletion removes only that row and resets its filter');
  const buttonRowsFill = await touch.locator('.components-view__action').evaluateAll(buttons =>
    buttons.every(button => {
      const row = button.getBoundingClientRect();
      const siblings = buttons
        .map(sibling => sibling.getBoundingClientRect())
        .filter(sibling => sibling.top + 1 < row.bottom && row.top + 1 < sibling.bottom);
      const group = button.parentElement.getBoundingClientRect();
      return Math.abs(Math.min(...siblings.map(sibling => sibling.left)) - group.left) < 1
        && Math.abs(Math.max(...siblings.map(sibling => sibling.right)) - group.right) < 1;
    }),
  );
  check(buttonRowsFill, 'Button rows fill the card on narrow screens, including the last row');
  await touch.setViewportSize({ width: 320, height: 852 });
  await touch.emulateMedia({ reducedMotion: 'reduce' });
  await touch.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1.4'));
  check(await touch.locator('.components-view__grid').evaluate(async grid => {
    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    const cards = [...grid.children].map(el => el.getBoundingClientRect());
    return document.documentElement.scrollWidth <= 321
      && cards.every((card, index) => index === 0 || card.top >= cards[index - 1].bottom);
  }), 'At 320px with 140% text and no animation the cards form one non-overlapping column');
  await touch.evaluate(() => document.documentElement.style.removeProperty('--ui-font-scale'));
  await touch.emulateMedia({ reducedMotion: 'no-preference' });
  await touch.setViewportSize({ width: 393, height: 852 });
  const touchTargets = await touch.locator('.app-button, .app-icon-button').evaluateAll(elements =>
    elements
      .filter(element => element.getClientRects().length)
      .map(element => {
        const rect = element.getBoundingClientRect();
        return { width: rect.width, height: rect.height, label: element.getAttribute('aria-label') ?? element.textContent?.trim() };
      }),
  );
  check(touchTargets.every(target => target.width >= 43.5 && target.height >= 43.5), `Coarse-pointer controls keep 44px targets: ${JSON.stringify(touchTargets.filter(target => target.width < 43.5 || target.height < 43.5))}`);
  await touch.locator('label[for="demo-switch"]').tap();
  check(!await touch.locator('#demo-switch').isChecked(), 'Switch responds to touch across the whole label');
  await touch.locator('label[for="demo-check-all"]').tap();
  check(await touch.locator('#demo-check-first').isChecked() && await touch.locator('#demo-check-second').isChecked(), 'Checkbox group responds to touch');
  for (const [index, name] of [[0, 'controls-mobile-ru'], [1, 'controls-mobile-switch']]) {
    const card = touch.locator('.components-view__grid').first().locator('.app-card').nth(index);
    await card.evaluate(element => {
      const scroll = element.closest('[data-app-scroll]');
      scroll.scrollBy(0, element.getBoundingClientRect().top - scroll.getBoundingClientRect().top);
    });
    await card.screenshot({ path: `${artifacts}/${name}.png`, animations: 'disabled' });
  }
  await touch.goto(`${base}/settings/appearance`, { waitUntil: 'networkidle' });
  check(await touch.locator('.appearance-view').getByRole('slider').count() === 0, 'Mobile settings start with all sliders collapsed');
  await touch.locator('#appearance-sizing-controls > button').tap();
  const range = touch.locator('#appearance-font-scale'); await range.scrollIntoViewIfNeeded();
  const touchBox = await range.evaluate((el) => {
    const r = el.getBoundingClientRect();
    return { x: r.left, y: r.top, width: r.width, height: r.height };
  });
  const cdp = await mobile.newCDPSession(touch);
  const y = touchBox.y + touchBox.height / 2;
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: touchBox.x + 12 + (touchBox.width - 24) * .2, y }] });
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: touchBox.x + 12 + (touchBox.width - 24) * .8, y }] });
  const touchValue = touch.locator('.app-range:has(#appearance-font-scale) .app-range__value');
  await touchValue.waitFor();
  check(await touchValue.textContent() === await range.getAttribute('aria-valuetext'), 'Touch dragging reveals the same live value without hovering');
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
  await cdp.detach().catch(() => {});
  check(Number(await range.inputValue()) >= 1.25, 'Native range follows real touch dragging');
  check(!await touch.locator('.app-range--pressed').count(), 'Touch release clears pressed state');
  await touch.evaluate(() => document.getElementById('appearance-preset-default')?.click());
  await range.evaluate(el => el.scrollIntoView({ block: 'nearest' }));
  await stableScreenshot(touch, `${artifacts}/controls-mobile-slider.png`);
  await touch.setViewportSize({ width: 320, height: 740 });
  await range.evaluate(el => el.scrollIntoView({ block: 'nearest' }));
  await range.focus(); await touch.keyboard.press('End');
  check(await touch.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), '320px with 140% text has no horizontal overflow');
  await stableScreenshot(touch, `${artifacts}/controls-320-large-text.png`);
  await mobile.close();
  const resetContext = await browser.newContext({
    viewport: { width: 800, height: 900 },
    locale: 'ru-RU',
    colorScheme: 'dark',
    reducedMotion: 'reduce',
  });
  await mockSignedInCommercialUi(resetContext);
  const resetPage = await resetContext.newPage();
  observe(resetPage);
  await resetPage.goto(`${base}/settings/appearance`, { waitUntil: 'networkidle' });
  const colorsReset = resetPage.locator('#appearance-reset-colors');
  const allReset = resetPage.locator('#appearance-reset-all');
  const fontScale = resetPage.locator('#appearance-font-scale');
  await resetPage.locator('#appearance-sizing-controls > button').click();
  await fontScale.waitFor();
  const localPalette = () => resetPage.evaluate(() => JSON.parse(localStorage.getItem('platform.appearance.v1')));
  check(!await colorsReset.isVisible() && !await allReset.isVisible(), 'Default appearance has no reset buttons');
  check(await fontScale.locator('..').locator('..').locator('..').getByRole('button').count() === 2, 'An unchanged slider has no reset button');

  const separateMode = resetPage.locator('input[name="appearance-color-mode"][value="custom"]');
  await separateMode.check();
  const background = resetPage.locator('#appearance-bg-hex');
  await background.fill('#8FB4FF');
  await background.press('Enter');
  const palette = resetPage.locator('#appearance-palette');
  const paletteMenu = resetPage.locator('#appearance-palette-menu');
  const chosenBefore = await localPalette();
  const appliedColors = () => resetPage.evaluate(() => {
    const style = document.documentElement.style;
    return [style.getPropertyValue('--bg'), style.getPropertyValue('--accent')];
  });
  const initialColors = await appliedColors();
  await palette.click();
  const violet = paletteMenu.locator('[data-menu-id="violet_studio"]');
  await violet.hover();
  check(JSON.stringify(await appliedColors()) !== JSON.stringify(initialColors), 'Palette hover previews the site colors');
  check(JSON.stringify(await localPalette()) === JSON.stringify(chosenBefore), 'Hover does not persist palette changes');
  check(await paletteMenu.evaluate(list => list.scrollHeight > list.clientHeight), 'The palette has its own scrollable list');
  const previewBeforeScroll = await appliedColors();
  const stableWhileScrolling = await paletteMenu.evaluate(async (list, expected) => {
    const root = document.documentElement.style;
    for (let frame = 0; frame < 7; frame++) {
      list.scrollTop += 26;
      await new Promise(requestAnimationFrame);
      if (root.getPropertyValue('--bg') !== expected[0] || root.getPropertyValue('--accent') !== expected[1]) return false;
    }
    return true;
  }, previewBeforeScroll);
  check(stableWhileScrolling, 'Palette holds the preview unchanged while its list is scrolling');
  await resetPage.waitForFunction(expected => {
    const style = document.documentElement.style;
    return style.getPropertyValue('--bg') !== expected[0] || style.getPropertyValue('--accent') !== expected[1];
  }, previewBeforeScroll);
  check(JSON.stringify(await localPalette()) === JSON.stringify(chosenBefore), 'Scroll-idle preview never saves a palette');
  await resetPage.mouse.move(0, 0);
  check(JSON.stringify(await appliedColors()) === JSON.stringify(initialColors), 'Leaving the palette list restores the saved colors');
  await violet.hover();
  await resetPage.keyboard.press('Escape');
  await paletteMenu.waitFor({ state: 'hidden' });
  check(JSON.stringify(await appliedColors()) === JSON.stringify(initialColors), 'Escape discards a palette preview');
  await palette.click();
  await violet.click();
  check(await background.count() === 0 && (await localPalette()).backgroundColor === '#F6F8FC', 'A new palette clears the previous independent background');
  await separateMode.check();
  check(await background.inputValue() === '#F6F8FC', 'Returning to separate colors does not restore an old background');
  await palette.click();
  const paletteSearch = resetPage.getByRole('searchbox');
  await paletteSearch.fill('Лил');
  await paletteSearch.press('ArrowDown');
  await resetPage.keyboard.press('Enter');
  check(await background.inputValue() === '#EBE1EF' && !await colorsReset.isVisible(), 'An unchanged Lil Dragon palette has its own background and no color reset');

  const layout = () => palette.evaluate(button => {
    const section = button.closest('.app-settings-section');
    const header = section.querySelector('header');
    const range = section.querySelector('.app-range');
    const label = range.querySelector('label');
    const y = el => el.getBoundingClientRect().top;
    return {
      height: header.getBoundingClientRect().height,
      help: header.querySelector('.app-settings-section__help').getBoundingClientRect().left,
      helpEnd: header.getBoundingClientRect().right - header.querySelector('.app-settings-section__help').getBoundingClientRect().right,
      controlsTop: y(range) - y(section),
      labelHeight: label.getBoundingClientRect().height,
    };
  });
  await resetPage.setViewportSize({ width: 320, height: 800 });
  await resetPage.locator('#appearance-contrast-controls > button').click();
  const cleanLayout = await layout();
  check(Math.abs(cleanLayout.helpEnd) < 1, 'Section help stays at the outer top corner');
  await background.fill('#8FB4FF');
  await background.press('Enter');
  const customAccent = resetPage.locator('#appearance-accent-hex');
  await customAccent.fill('#007C6B');
  await customAccent.press('Enter');
  const contrastReset = resetPage.locator('.app-range:has(#appearance-surface-contrast) .app-range__heading button');
  await resetPage.locator('#appearance-surface-contrast').press('End');
  check(await contrastReset.isVisible() && await colorsReset.isVisible(), 'Color and contrast edits reveal their own reset controls');
  check(JSON.stringify(await layout()) === JSON.stringify(cleanLayout), 'Showing both reset controls does not move the title, help, or fields on mobile');
  await fontScale.press('End');
  await colorsReset.click();
  await colorsReset.waitFor({ state: 'hidden' });
  check((await localPalette()).palettePresetId === 'mt_lil_dragon' && (await palette.textContent()).includes('Лил Драгон'), 'Reset colors keeps the chosen preset');
  check(await background.inputValue() === '#EBE1EF' && await customAccent.inputValue() === '#8A5BD6', 'Reset colors restores the two colors of the chosen preset');
  check(await fontScale.inputValue() === '1.4' && await resetPage.locator('#appearance-surface-contrast').inputValue() === '100', 'Reset colors leaves font and contrast settings alone');
  await resetPage.setViewportSize({ width: 800, height: 900 });

  const lightTheme = resetPage.locator('input[name="appearance-theme"][value="light"]');
  const systemTheme = resetPage.locator('input[name="appearance-theme"][value="system"]');
  const localeTrigger = resetPage.locator('#appearance-language');
  await lightTheme.check();
  await localeTrigger.click();
  await resetPage.locator('.app-menu__item[data-menu-id="en"]').click();
  await resetPage.waitForFunction(() => document.documentElement.lang === 'en' && document.documentElement.dataset.theme === 'light');
  await allReset.click();
  const resetDialog = resetPage.getByRole('dialog', { name: 'Reset appearance settings?' });
  await resetDialog.waitFor();
  check(await lightTheme.isChecked() && await fontScale.inputValue() === '1.4', 'Opening confirmation does not reset settings');
  await resetPage.keyboard.press('Escape');
  await resetDialog.waitFor({ state: 'hidden' });
  check(await allReset.isVisible() && await fontScale.inputValue() === '1.4', 'Cancelling reset preserves settings');
  await allReset.click();
  await resetDialog.getByRole('button', { name: 'Reset settings', exact: true }).click();
  await allReset.waitFor({ state: 'hidden' });
  await resetPage.waitForFunction(() => document.documentElement.lang === 'ru' && document.documentElement.dataset.theme === 'dark');
  check(await systemTheme.isChecked() && await fontScale.inputValue() === '1', 'Reset all follows device language and theme and restores the other defaults');
  await resetPage.reload({ waitUntil: 'networkidle' });
  await resetPage.locator('.appearance-view').waitFor();
  check(!await allReset.isVisible() && !await colorsReset.isVisible(), 'Reset buttons stay hidden after reloading the defaults');
  await resetPage.emulateMedia({ colorScheme: 'light' });
  await resetPage.waitForFunction(() => document.documentElement.dataset.theme === 'light');
  check(await systemTheme.isChecked() && !await allReset.isVisible(), 'System theme continues to follow device changes after reset');
  await localeTrigger.click();
  await resetPage.locator('.app-menu__item[data-menu-id="en"]').click();
  await allReset.waitFor({ state: 'visible' });
  await localeTrigger.click();
  await resetPage.locator('.app-menu__item[data-menu-id="ru"]').click();
  await allReset.waitFor({ state: 'hidden' });
  check(await resetPage.evaluate(() => localStorage.getItem('platform.locale')) === 'system', 'Returning to the device language hides the reset without leaving a fixed language override');
  await resetContext.close();

  check(errors.length === 0, `No browser errors: ${errors.join('; ')}`);
  writeFileSync(`${artifacts}/controls-results.json`, JSON.stringify({ passed: true, checks }, null, 2));
  console.log(`CONTROL CHECKS PASSED: ${checks.length} assertions; keyboard, mouse, touch, persistence and reduced motion.`);
} finally { await browser.close(); }
