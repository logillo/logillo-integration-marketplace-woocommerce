import { expect, test } from '@playwright/test';
import { login } from './shop';

const settings = '/wp-admin/admin.php?page=wc-settings&tab=shipping&section=logillo-settings';

test('the shop connects its key, saving it before the sync can use it', async ({ page }) => {
  await login(page);
  await page.goto(settings);
  await page.getByLabel('API key').fill('test-key');
  await page.getByRole('button', { name: 'Test connection' }).click();
  await expect(page.locator('#logillo-test-result')).toHaveText(
    'Connected to Example Shop OÜ in Europe (EU North). Press Save to connect the shop with it.',
  );
  await page.getByRole('button', { name: 'Save changes' }).click();
  await expect(page.getByText('Connected to Logillo as Example Shop OÜ.')).toBeVisible();
  await page.screenshot({ path: 'test-results/after-connect.png', fullPage: true });
});
