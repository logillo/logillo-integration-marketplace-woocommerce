import { execFileSync } from 'node:child_process';
import { expect, Page } from '@playwright/test';
import path from 'node:path';

/** The stand-in API, as the tests reach it. */
export const mock = `http://localhost:${process.env.E2E_MOCK_PORT || 9198}`;

/** Makes the stand-in answer the next calls of a kind as given, once each. */
export async function script(answers: Record<string, { status: number; body?: unknown }[]>) {
  const response = await fetch(`${mock}/__script`, { method: 'POST', body: JSON.stringify(answers) });
  expect(response.status).toBe(204);
}

/** Forgets what is left of a script. */
export async function unscript() {
  await fetch(`${mock}/__script`, { method: 'DELETE' });
}

/** The requests the plugin sent to the stand-in, oldest first. */
export async function requests(): Promise<{ method: string; uri: string; body: any }[]> {
  const text = await (await fetch(`${mock}/__requests`)).text();
  return text.split('\n').filter(Boolean).map((line) => JSON.parse(line));
}

/** WP-CLI in the test shop, for what a merchant does elsewhere. */
export function wp(...args: string[]): string {
  return execFileSync(
    'docker',
    ['compose', '-f', path.join(__dirname, '..', 'docker-compose.yml'), 'run', '--rm', '-T', 'cli', 'wp', ...args],
    { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] },
  ).trim();
}

/** Logs in as the shop's administrator. */
export async function login(page: Page) {
  await page.goto('/wp-login.php');
  // WordPress focuses and selects the username 200 ms after load; typing
  // before then can land the password in the username.
  await expect(page.getByLabel('Username or Email Address')).toBeFocused();
  await page.getByLabel('Username or Email Address').fill('admin');
  await page.getByLabel('Password', { exact: true }).fill('e2e-admin-password');
  await page.getByRole('button', { name: 'Log In' }).click();
  await expect(page).toHaveURL(/wp-admin/);
}

/** A guest's cart with the shop's one product, at the checkout. */
export async function checkout(page: Page) {
  const product = wp('post', 'list', '--post_type=product', '--field=ID', '--posts_per_page=1');
  await page.goto(`/?add-to-cart=${product}`);
  await page.goto(`/?page_id=${wp('option', 'get', 'woocommerce_checkout_page_id')}`);
  await expect(page.getByLabel('Email address')).toBeVisible();
}

/** Fills the shipping address of a customer in Tallinn. */
export async function address(page: Page, phone = '+372 5555 5556') {
  await page.getByLabel('Email address').fill('customer@example.com');
  await page.getByLabel('First name').fill('Example');
  await page.getByLabel('Last name').fill('Customer');
  await page.getByLabel('Address', { exact: true }).fill('Example street 5');
  await page.getByLabel('Postal code').fill('10111');
  await page.getByLabel('City').fill('Tallinn');
  if (phone) {
    await page.getByLabel('Phone (optional)').fill(phone);
  }
}

/**
 * Waits until the block checkout has saved what was entered: no address,
 * shipping choice or extension data still on its way to the shop, as the
 * checkout's own data store tells. A person reads the page meanwhile.
 */
export async function settled(page: Page) {
  await page.waitForTimeout(500); // the checkout sends an edit after a short pause
  await page.waitForFunction(() => {
    const data = (window as any).wp.data;
    const cart = data.select('wc/store/cart');
    const checkout = data.select('wc/store/checkout');
    return !cart.isCustomerDataUpdating() && !cart.isShippingRateBeingSelected() && !cart.isAddressFieldsForShippingRatesUpdating()
      && !cart.isShippingRatesStale() && !checkout.isCalculating() && checkout.isIdle();
  });
}

/** The newest order shipped by a method (logillo, logillo_terminal), as the shop has it. */
export function newestOrder(method: string): string {
  return wp('eval', `foreach (wc_get_orders(array('limit' => -1)) as $o) { foreach ($o->get_shipping_methods() as $l) { if ('${method}' === $l->get_method_id()) { echo $o->get_id(); exit; } } }`);
}

/** The order's edit page, in either order storage. */
export function orderPage(id: string): string {
  return 'yes' === wp('option', 'get', 'woocommerce_custom_orders_table_enabled')
    ? `/wp-admin/admin.php?page=wc-orders&action=edit&id=${id}`
    : `/wp-admin/post.php?post=${id}&action=edit`;
}

/** The notes on an order, newest first. */
export function notes(id: string): string {
  return wp('eval', `foreach (wc_get_order_notes(array('order_id' => ${id})) as $n) { echo wp_strip_all_tags($n->content), "\\n"; }`);
}
