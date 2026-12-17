import { expect, test } from '@playwright/test';
import { login } from './shop';

test('a key typed in but not saved holds Sync networks until it is saved', async ({ page }) => {
  await login(page);
  await page.goto('/wp-admin/admin.php?page=wc-settings&tab=shipping&section=logillo-settings');
  const sync = page.getByRole('button', { name: 'Sync networks' });
  await expect(sync).toBeEnabled();

  const key = page.getByLabel('API key');
  const saved = await key.inputValue();
  await key.fill('another-key');
  await expect(sync).toBeDisabled();
  await expect(page.locator('#logillo-sync-unsaved')).toHaveText('Save the new key first: Sync networks uses the saved one.');

  // A key Logillo does not take is told as such.
  await page.getByRole('button', { name: 'Test connection' }).click();
  await expect(page.locator('#logillo-test-result')).toHaveText("This key isn't accepted in Europe (EU North). Check the region and the key.");

  await key.fill(saved);
  await expect(sync).toBeEnabled();
  await expect(page.locator('#logillo-sync-unsaved')).toHaveText('');
});
