import assert from 'node:assert/strict';

export async function openRowMenu(page, rowId) {
  // Refreshes briefly remove the rows. Wait for the intended row, then its menu.
  await page
    .locator(`[data-row-key="${rowId}"]`)
    .getByRole('button', { name: /^Actions for / })
    .click();
  const menu = page.getByRole('menu');
  await menu.waitFor();
  return menu;
}

export async function selectRowAction(page, label, rowId) {
  if (rowId) {
    const menu = await openRowMenu(page, rowId);
    await menu.getByRole('menuitem', { name: label, exact: true }).click();
    return;
  }
  const buttons = page.getByRole('button', { name: /^Actions for / });
  await buttons.first().waitFor();
  for (let i = 0; i < (await buttons.count()); i++) {
    await buttons.nth(i).click();
    const menu = page.getByRole('menu');
    await menu.waitFor();
    const item = menu.getByRole('menuitem', { name: label, exact: true });
    if (await item.count()) {
      await item.click();
      return;
    }
    await page.keyboard.press('Escape');
  }
  throw new Error('Expected an authorized row action: ' + label);
}

export async function tab(page, name) {
  const navigation = page.locator('.operator-console__tabs');
  const button = navigation.getByRole('tab', { name, exact: true });
  await button.click();
  await button.and(navigation.locator('[aria-selected="true"]')).waitFor();
  assert.equal(await navigation.locator('[aria-selected="true"]').count(), 1);
}
export async function fill(page, values) {
  for (const [name, value] of Object.entries(values))
    await page.getByRole('dialog').locator(`[data-field="${name}"] input`).fill(value);
}
async function confirm(page) {
  const d = page.getByRole('dialog');
  const check = d.getByRole('checkbox', {
    name: 'I checked the target and confirm this action.',
    exact: true,
  });
  if (await check.count()) await check.check();
}
export async function save(page, expected = [200, 201]) {
  await confirm(page);
  const response = page.waitForResponse(
    (r) =>
      r.request().method() === 'POST' &&
      /\/api\/control\/(finance|privacy\/operator)\//.test(new URL(r.url()).pathname),
  );
  await page.getByRole('dialog').getByRole('button', { name: 'Save', exact: true }).click();
  const result = await response;
  assert.ok(expected.includes(result.status()), 'Operator write HTTP ' + result.status());
  return result;
}
export async function dismiss(page) {
  await page.locator('.app-dialog--full').waitFor();
  await page.keyboard.press('Escape');
  await page.getByRole('dialog').waitFor({ state: 'hidden' });
}
