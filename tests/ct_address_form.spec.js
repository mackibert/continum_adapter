const { test, expect } = require('@playwright/test');

const shopUrl = process.env.CT_SHOP_URL || 'https://herzstiftung.de/shop/address?mode=guest';
const postalCode = process.env.CT_POSTAL_CODE || '';

async function selectSelectric(page, fieldName, optionLabel) {
  const wrapper = page.locator('.selectric-wrapper').filter({
    has: page.locator(`select[name="${fieldName}"]`),
  });
  await wrapper.locator('.selectric').click();
  const option = wrapper.locator('.selectric-items li').filter({ hasText: optionLabel }).first();
  await expect(option).toBeVisible({ timeout: 8000 });
  await option.click();
}

test('Gastadresse fuellt Orts- und Strassenliste nach PLZ-Eingabe', async ({ page }) => {
  expect(postalCode, 'CT_POSTAL_CODE muss gesetzt sein').toMatch(/^\d{5}$/);

  await page.goto(shopUrl, { waitUntil: 'domcontentloaded' });
  const consent = page.locator('#CybotCookiebotDialogBodyLevelButtonLevelOptinAllowAll');
  if (await consent.isVisible({ timeout: 5000 }).catch(() => false)) {
    await consent.click();
    await consent.waitFor({ state: 'hidden', timeout: 5000 }).catch(() => {});
  }

  await selectSelectric(page, 'country', 'Deutschland');
  await page.waitForLoadState('networkidle', { timeout: 10000 }).catch(() => {});
  await page.waitForTimeout(800);
  const zipcode = page.locator('input[name="zipcode"]');
  await expect(zipcode).toBeVisible({ timeout: 15000 });
  await zipcode.fill(postalCode);
  await zipcode.press('Tab');
  await zipcode.dispatchEvent('change');
  await page.waitForLoadState('networkidle', { timeout: 10000 }).catch(() => {});

  const city = page.locator('select[name="city"]');
  const street = page.locator('select[name="street"]');
  await expect(city).toBeVisible({ timeout: 20000 });
  await expect(street).toBeVisible({ timeout: 20000 });
  await expect.poll(
    () => city.locator('option').evaluateAll(options => options.some(option => option.textContent.trim() !== '')),
    { timeout: 20000 }
  ).toBeTruthy();
  await expect.poll(
    () => street.locator('option').evaluateAll(options => options.some(option => option.textContent.trim() !== '')),
    { timeout: 20000 }
  ).toBeTruthy();
});