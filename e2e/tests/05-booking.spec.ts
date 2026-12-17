import { expect, test } from '@playwright/test';
import { login, newestOrder, notes, orderPage, requests, script } from './shop';

const notice = (page) => page.locator('.notice');

test('the merchant books a terminal order, downloads its label and reads its status', async ({ page }) => {
  const id = newestOrder('logillo_terminal');
  await login(page);
  await page.goto(orderPage(id));
  await page.getByRole('link', { name: 'Book with Logillo' }).click();
  await expect(notice(page).filter({ hasText: `Order ${id} booked with Logillo: BKG-TEST-0001.` })).toBeVisible();

  // The quote booked is the one priced to the terminal the customer picked,
  // and the booking carries the phone the customer gave at checkout.
  const sent = await requests();
  expect(sent.some((r) => r.uri.endsWith('/shipment-pricings') && r.body.deliveryPickupPointPlaceId === 'place-tln-1')).toBe(true);
  const booking = sent.filter((r) => r.uri.endsWith('/shipment-bookings')).pop()!.body;
  expect(booking.deliveryContactPhone).toBe('+372 5555 5556');

  const label = page.context().waitForEvent('response', (r) => r.url().includes('logillo_label'));
  await page.getByRole('link', { name: 'Download label' }).click();
  expect((await label).headers()['content-type']).toContain('application/pdf');

  await page.getByRole('link', { name: 'Refresh status' }).click();
  await expect(notice(page).filter({ hasText: 'Logillo status: In transit.' })).toBeVisible();
});

test('a refused booking tells the merchant what to do, on the page and in the order notes', async ({ page }) => {
  const id = newestOrder('logillo');
  await script({ book: [{ status: 422, body: { error: { code: 'PICKUP_POINT_CONTACT_PHONE_REQUIRED', message: 'A delivery to a pickup point needs the phone of the person who collects it (deliveryContactPhone).' } } }] });
  await login(page);
  await page.goto(orderPage(id));
  await page.getByRole('link', { name: 'Book with Logillo' }).click();
  const text = "The order has no phone number, and the parcel terminal sends its pickup code to it. Add the customer's phone to the order, then book again.";
  await expect(notice(page).filter({ hasText: `Logillo did not book the order: ${text}` })).toBeVisible();
  await expect(page.getByText('deliveryContactPhone')).toHaveCount(0);
  expect(notes(id)).toContain(`Logillo booking failed: ${text}`);
});

test('a price Logillo no longer takes is priced again and booked', async ({ page }) => {
  const id = newestOrder('logillo');
  await script({ book: [{ status: 409, body: { error: { code: 'SERVICE_NOT_ACTIVE', message: 'The carrier service is not active.' } } }] });
  await login(page);
  await page.goto(orderPage(id));
  await page.getByRole('link', { name: 'Book with Logillo' }).click();
  await expect(notice(page).filter({ hasText: `Order ${id} booked with Logillo: BKG-TEST-0001.` })).toBeVisible();
  expect(notes(id)).toContain('Logillo priced the order again');
});
