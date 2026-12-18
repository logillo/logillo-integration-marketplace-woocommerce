import { expect, test } from '@playwright/test';
import { login } from './shop';

test('the merchant switches the options on in the zone and prices the terminal', async ({ page }) => {
  await login(page);
  await page.goto('/wp-admin/admin.php?page=wc-settings&tab=shipping&zone_id=1');
  const row = (title: string) => page.locator('.wc-shipping-zone-method-rows tr').filter({ hasText: title });
  for (const title of ['Courier', 'Example Lockers parcel terminal']) {
    await row(title).locator('.woocommerce-input-toggle').click();
    await expect(row(title).locator('.woocommerce-input-toggle--enabled')).toBeVisible();
  }
  // The switches are the zone's until saved, as for the merchant.
  await page.getByRole('button', { name: 'Save changes' }).click();
  await page.waitForLoadState('networkidle');
  await page.reload();
  await row('Example Lockers parcel terminal').getByRole('link', { name: 'Edit' }).click();
  const modal = page.locator('.wc-backbone-modal');
  await modal.getByLabel('Price').fill('2.99');
  await modal.locator('#btn-ok').click();
  await expect(modal).toBeHidden();

  // What the merchant set stays after a reload.
  await page.reload();
  for (const title of ['Courier', 'Example Lockers parcel terminal']) {
    await expect(row(title).locator('.woocommerce-input-toggle--enabled')).toBeVisible();
  }
});
