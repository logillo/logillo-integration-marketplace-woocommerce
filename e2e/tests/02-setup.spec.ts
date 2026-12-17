import { expect, test } from '@playwright/test';
import { login } from './shop';

const settings = '/wp-admin/admin.php?page=wc-settings&tab=shipping&section=logillo-settings';

test('the collection address completes setup, and the sync adds the options switched off', async ({ page }) => {
  await login(page);
  await page.goto(settings);
  await expect(page.getByText('Fill in: Contact person, Contact phone')).toBeVisible();
  await page.getByLabel('Contact person').fill('Example Person');
  await page.getByLabel('Contact phone').fill('+372 5555 5555');
  await page.getByRole('button', { name: 'Save changes' }).click();
  await expect(page.getByText('Example street 1, 10111 Tallinn, EE')).toBeVisible();
  // The first sync runs by itself once setup is done, then the page shows
  // what it added: the courier and the network a service delivers to.
  await expect(page.locator('#logillo-sync-status')).toContainText('Last synced', { timeout: 60_000 });
  await page.reload();
  await expect(page.getByText('2 added, none switched on yet: set their prices and switch them on in Shipping zones.')).toBeVisible();
});
