import { expect, test } from '@playwright/test';
import { login, script, wp } from './shop';

/** An order that chose no Logillo option: booking prices it and takes the cheapest. */
function order(): string {
  const product = wp('post', 'list', '--post_type=product', '--field=ID', '--posts_per_page=1');
  const shipping = JSON.stringify({ first_name: 'Bulk', last_name: 'Customer', address_1: 'Example street 7', city: 'Tallinn', postcode: '10111', country: 'EE', phone: '+372 5555 5557' });
  return wp('wc', 'shop_order', 'create', '--user=admin', '--status=processing', `--shipping=${shipping}`, `--billing=${JSON.stringify({ ...JSON.parse(shipping), email: 'bulk@example.com' })}`, `--line_items=[{"product_id":${product},"quantity":1}]`, '--porcelain');
}

test('booking many orders at once says per order what happened, with the carrier\'s own reason', async ({ page }) => {
  const first = order();
  const second = order();
  await script({
    book: [{ status: 422, body: { error: { code: 'CARRIER_REJECTED', message: 'The carrier refused the booking.', requestId: 'req-e2e-1', details: [{ field: 'carrier', reason: 'Postcode 00000 is not served.' }] } } }],
  });
  await login(page);
  await page.goto('yes' === wp('option', 'get', 'woocommerce_custom_orders_table_enabled') ? '/wp-admin/admin.php?page=wc-orders' : '/wp-admin/edit.php?post_type=shop_order');
  for (const id of [first, second]) {
    await page.locator(`input[type=checkbox][value="${id}"]`).check();
  }
  await page.locator('#bulk-action-selector-top').selectOption({ label: 'Book with Logillo' });
  await page.locator('#doaction').click();

  await expect(page.locator('.notice').filter({ hasText: '1 order booked with Logillo.' })).toBeVisible();
  const refused = page.locator('.notice').filter({ hasText: 'Not booked:' });
  await expect(refused).toContainText(
    'The carrier refused the booking. The carrier says: Postcode 00000 is not served. If this repeats, contact Logillo and quote: CARRIER_REJECTED, request req-e2e-1',
  );
});
