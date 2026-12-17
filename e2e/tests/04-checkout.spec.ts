import { expect, test } from '@playwright/test';
import { address, checkout, settled } from './shop';

const option = (page, name: RegExp | string) => page.getByRole('radio', { name });

test('checkout offers the courier at live prices and the terminal at the shop\'s price', async ({ page }) => {
  await checkout(page);
  await address(page);
  await expect(option(page, /Example Parcel Economy \(2–4 business days\) €6\.49/)).toBeVisible();
  await expect(option(page, /Example Courier Standard \(1–2 business days\) €7\.89/)).toBeVisible();
  await expect(option(page, /Example Express \(1 business day\) €18\.90/)).toBeVisible();
  await expect(option(page, /Example Lockers parcel terminal €2\.99/)).toBeVisible();
});

test('a terminal order needs a phone, and the customer picks the terminal with the mouse', async ({ page }) => {
  await checkout(page);
  await address(page, '');
  await settled(page);
  await option(page, /Example Lockers parcel terminal/).check();
  await settled(page);

  // Search by town, then pick with the mouse: the town's terminals come first.
  const picker = page.getByRole('combobox', { name: 'Choose a parcel terminal' });
  await picker.click();
  await picker.fill('Tallinn');
  await page.getByRole('option', { name: /Harbour locker/ }).click();
  await settled(page);
  await expect(page.getByRole('listbox')).toBeHidden();

  await page.getByRole('button', { name: 'Place Order' }).click();
  await expect(page.getByText('A phone number is needed for delivery to a parcel terminal: the terminal sends its code to it.').first()).toBeVisible();

  const phone = page.getByLabel('Phone (optional)');
  await phone.fill('+372 5555 5556');
  await phone.press('Tab');
  await settled(page);
  await page.getByRole('button', { name: 'Place Order' }).click();
  await expect(page.getByText('Thank you. Your order has been received.')).toBeVisible({ timeout: 30_000 });
});

test('a courier order books at the speed the customer chose', async ({ page }) => {
  await checkout(page);
  await address(page);
  await settled(page);
  await option(page, /Example Courier Standard/).check();
  await settled(page);
  await page.getByRole('button', { name: 'Place Order' }).click();
  await expect(page.getByText('Thank you. Your order has been received.')).toBeVisible({ timeout: 30_000 });
});
