import { expect, test } from '@playwright/test';
import { address, checkout, login, newestOrder, orderPage, settled } from '../tests/shop';

// Against Logillo's development API, as the test company "Plugin E2E OÜ (dev
// test)", whose contract has only the demo carrier. Prices and terminals are
// dev's own, so the tests check that they come, not what they are. Only the
// parcel terminal order is booked: a demo network's terminal is always the
// demo carrier, while a courier speed takes the cheapest carrier there is.
const key = process.env.LOGILLO_DEV_API_KEY || '';
const company = 'Plugin E2E OÜ (dev test)';
const region = 'Development (Logillo testing)';
const settings = '/wp-admin/admin.php?page=wc-settings&tab=shipping&section=logillo-settings';

test.beforeAll(() => {
  expect(key, 'LOGILLO_DEV_API_KEY: the test company\'s dev key').not.toBe('');
});

test('the shop connects to dev as the test company and syncs its networks', async ({ page }) => {
  await login(page);
  await page.goto(settings);
  await page.getByLabel('API key').fill(key);
  await page.getByLabel('Region').selectOption({ label: region });
  await page.getByRole('button', { name: 'Test connection' }).click();
  await expect(page.locator('#logillo-test-result')).toHaveText(`Connected to ${company} in ${region}. Press Save to connect the shop with it.`);
  await page.getByRole('button', { name: 'Save changes' }).click();
  await expect(page.getByText(`Connected to Logillo as ${company}.`)).toBeVisible();

  await page.getByLabel('Contact person').fill('Example Person');
  await page.getByLabel('Contact phone').fill('+372 5555 5555');
  // The plugin's own log of price searches and bookings, which the workflow
  // prints when a test fails.
  await page.getByLabel('Log price searches and bookings').check();
  await page.getByRole('button', { name: 'Save changes' }).click();
  await expect(page.locator('#logillo-sync-status')).toContainText('Last synced', { timeout: 120_000 });
  await page.reload();
  await expect(page.getByText(/added, none switched on yet/)).toBeVisible();
});

test('the merchant switches on the courier and a demo terminal network', async ({ page }) => {
  await login(page);
  await page.goto('/wp-admin/admin.php?page=wc-settings&tab=shipping&zone_id=1');
  const rows = page.locator('.wc-shipping-zone-method-rows tr');
  await expect(rows.filter({ hasText: 'Courier' })).toHaveCount(1);
  const terminal = rows.filter({ hasText: /Demo .* parcel terminal/ }).first();
  await expect(terminal).toBeVisible();
  const terminalTitle = (await terminal.locator('.wc-shipping-zone-method-title').innerText()).trim();
  for (const row of [rows.filter({ hasText: 'Courier' }), terminal]) {
    await row.locator('.woocommerce-input-toggle').click();
    await expect(row.locator('.woocommerce-input-toggle--enabled')).toBeVisible();
  }
  await page.getByRole('button', { name: 'Save changes' }).click();
  await page.waitForLoadState('networkidle');
  await page.reload();
  for (const title of ['Courier', terminalTitle]) {
    await expect(rows.filter({ hasText: title }).first().locator('.woocommerce-input-toggle--enabled')).toBeVisible();
  }
});

test('checkout shows dev\'s live courier prices, and a terminal order is placed', async ({ page }) => {
  await checkout(page);
  await address(page, '');
  await settled(page);
  // Live prices from dev: one or more courier options, each with a price.
  const courier = page.getByRole('radio', { name: /^(?!.*parcel terminal).*€\d/ });
  await expect(courier.first()).toBeVisible({ timeout: 60_000 }).catch(async (error) => {
    await page.screenshot({ path: test.info().outputPath('checkout-full.png'), fullPage: true });
    throw error;
  });

  await page.getByRole('radio', { name: /Demo .* parcel terminal/ }).first().check();
  await settled(page);
  const picker = page.getByRole('combobox', { name: 'Choose a parcel terminal' });
  await picker.click();
  // The terminal list's own options: the country dropdown has options too.
  await page.getByRole('listbox', { name: 'Choose a parcel terminal' }).getByRole('option').first().click();
  await settled(page);
  const phone = page.getByLabel('Phone (optional)');
  await phone.fill('+372 5555 5556');
  await phone.press('Tab');
  await settled(page);
  await page.getByRole('button', { name: 'Place Order' }).click();
  await expect(page.getByText('Thank you. Your order has been received.')).toBeVisible({ timeout: 60_000 });
});

test('the terminal order books on dev\'s demo carrier, with a label and a status', async ({ page }) => {
  const id = newestOrder('logillo_terminal');
  expect(id, 'the terminal order').not.toBe('');
  await login(page);
  await page.goto(orderPage(id));
  await page.getByRole('link', { name: 'Book with Logillo' }).click();
  await expect(page.locator('.notice').filter({ hasText: new RegExp(`Order ${id} booked with Logillo: BKG-`) })).toBeVisible({ timeout: 60_000 });

  const label = page.context().waitForEvent('response', (r) => r.url().includes('logillo_label'), { timeout: 60_000 });
  await page.getByRole('link', { name: 'Download label' }).click();
  expect((await label).headers()['content-type']).toMatch(/application\/pdf|image\/|zpl/);

  await page.goto(orderPage(id));
  await page.getByRole('link', { name: 'Refresh status' }).click();
  await expect(page.locator('.notice').filter({ hasText: /Logillo status: / })).toBeVisible({ timeout: 60_000 });
});
